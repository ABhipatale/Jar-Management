<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Finding bookings on the Advance booking screen: by customer name / mobile, delivery date and status. */
class BookingFilterTest extends TestCase
{
    use RefreshDatabase;

    private array $ids = [];

    protected function setUp(): void
    {
        parent::setUp();
        Sanctum::actingAs(User::factory()->create());
        $rahul = $this->postJson('/api/customers', ['name' => 'Rahul Patil', 'mobile' => '9876543210'])->json('data.id');
        $sunil = $this->postJson('/api/customers', ['name' => 'Sunil More', 'mobile' => '9823456789'])->json('data.id');
        $d = fn ($n) => now()->addDays($n)->toDateString();
        $book = fn ($c, $n) => $this->postJson('/api/bookings', ['customer_id' => $c, 'delivery_date' => $d($n), 'jar_quantity' => 5])->assertCreated()->json('data.id');
        $this->ids = ['r1' => $book($rahul, 1), 'r5' => $book($rahul, 5), 's2' => $book($sunil, 2), 's3' => $book($sunil, 3)];
        $this->postJson("/api/bookings/{$this->ids['s3']}/cancel")->assertOk();
    }

    private function ids(string $query): array
    {
        $r = $this->getJson('/api/bookings'.($query ? "?{$query}" : ''))->assertOk()->json();

        return [array_column($r['open'], 'id'), array_column($r['closed'], 'id')];
    }

    public function test_no_filter_shows_everything_as_before(): void
    {
        [$open, $closed] = $this->ids('');
        $this->assertEqualsCanonicalizing([$this->ids['r1'], $this->ids['r5'], $this->ids['s2']], $open);
        $this->assertSame([$this->ids['s3']], $closed);
    }

    public function test_search_by_name_or_mobile(): void
    {
        [$open] = $this->ids('search=rahul');
        $this->assertEqualsCanonicalizing([$this->ids['r1'], $this->ids['r5']], $open);

        [$open, $closed] = $this->ids('search=98234');
        $this->assertSame([$this->ids['s2']], $open);
        $this->assertSame([$this->ids['s3']], $closed);
    }

    public function test_by_delivery_date_and_status(): void
    {
        $from = now()->addDays(2)->toDateString();
        $to = now()->addDays(3)->toDateString();
        [$open, $closed] = $this->ids("from={$from}&to={$to}");
        $this->assertSame([$this->ids['s2']], $open);
        $this->assertSame([$this->ids['s3']], $closed);

        [$open, $closed] = $this->ids('status=cancelled');
        $this->assertSame([], $open);
        $this->assertSame([$this->ids['s3']], $closed);

        [$open, $closed] = $this->ids('status=booked&search=sunil');
        $this->assertSame([$this->ids['s2']], $open);
        $this->assertSame([], $closed);

        $this->getJson("/api/bookings?from={$to}&to={$from}")->assertUnprocessable(); // ends before it starts
        $this->getJson('/api/bookings?status=bogus')->assertUnprocessable();
    }

    public function test_a_delivered_booking_carries_what_its_entry_gave(): void
    {
        $this->postJson('/api/jars', ['quantity' => 20])->assertCreated();
        $customer = $this->getJson('/api/bookings')->json('open.0.customer_id');
        $booking = $this->getJson('/api/bookings')->json('open.0.id');

        $tx = $this->postJson('/api/jar-transactions', [
            'customer_id' => $customer, 'transaction_date' => now()->toDateString(), 'transaction_type' => 'given',
            'jar_quantity' => 5, 'rate' => 30, 'payment_type' => 'udhari', 'paid_amount' => 100, 'booking_id' => $booking,
        ])->assertCreated()->json('data.id');

        $closed = collect($this->getJson('/api/bookings')->assertOk()->json('closed'));
        $done = $closed->firstWhere('id', $booking);
        $this->assertSame('delivered', $done['status']);
        $this->assertSame(now()->toDateString(), $done['delivery']['date']);
        $this->assertSame(5, $done['delivery']['jars']);
        $this->assertEquals(150, $done['delivery']['amount']);
        $this->assertEquals(100, $done['delivery']['paid']);
        $this->assertEquals(50, $done['delivery']['udhari']);
        // A cancelled booking has no entry to open.
        $this->assertNull($closed->firstWhere('id', $this->ids['s3'])['delivery']);

        // Deleting the entry opens the booking again, with nothing delivered.
        $this->deleteJson("/api/jar-transactions/{$tx}")->assertOk();
        $this->assertContains($booking, array_column($this->getJson('/api/bookings')->json('open'), 'id'));
    }

    public function test_the_dashboard_lists_the_advance_deliveries_due_now(): void
    {
        // Nothing is due yet: every booking is in the future.
        $this->assertSame([], $this->getJson('/api/dashboard')->assertOk()->json('attention.bookings_due'));

        \Illuminate\Support\Carbon::setTestNow(now()->addDays(2)); // r1 is now a day late, s2 is today
        $due = $this->getJson('/api/dashboard')->assertOk()->json('attention.bookings_due');
        $this->assertSame([$this->ids['r1'], $this->ids['s2']], array_column($due, 'id'));
        $this->assertTrue($due[0]['overdue']);
        $this->assertFalse($due[1]['overdue']);
        $this->assertSame('Sunil More', $due[1]['customer_name']);
    }
}

