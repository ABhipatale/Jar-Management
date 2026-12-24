<?php

namespace Tests\Feature;

use App\Models\BillingPayment;
use App\Models\Plan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Where plan money went: the super admin's list of payment places, the required place on offline payments, and the dashboard split. */
class PaymentPlacesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private int $company;

    private int $plan;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->superAdmin()->create(['email' => 'boss@platform.in', 'password' => 'boss12345']);
        Sanctum::actingAs($this->admin);
        $this->plan = (int) Plan::where('interval', 'month')->value('id');
        $this->company = $this->postJson('/api/admin/companies', [
            'name' => 'Raj Water', 'plan_id' => $this->plan, 'expires_at' => now()->addMonth()->toDateString(),
            'owner_name' => 'Raj', 'owner_email' => 'raj@water.in', 'owner_mobile' => '9822001122', 'owner_password' => 'raj12345',
        ])->assertCreated()->json('data.id');
    }

    private function place(string $name): int
    {
        return $this->postJson('/api/admin/payment-places', ['name' => $name])->assertCreated()->json('data.id');
    }

    private function receive(int $placeId, float $amount = 250)
    {
        return $this->putJson("/api/admin/companies/{$this->company}", [
            'plan_id' => $this->plan,
            'offline_payment' => ['amount' => $amount, 'method' => 'cash', 'place_id' => $placeId],
        ]);
    }

    public function test_the_super_admin_keeps_a_list_of_places(): void
    {
        $cash = $this->place('Cash in office');
        $this->postJson('/api/admin/payment-places', ['name' => 'Cash in office'])->assertUnprocessable(); // already there
        $this->postJson('/api/admin/payment-places', ['name' => ''])->assertUnprocessable();

        $this->putJson("/api/admin/payment-places/{$cash}", ['name' => 'Office cash'])->assertOk()->assertJsonPath('data.name', 'Office cash');
        $this->putJson("/api/admin/payment-places/{$cash}", ['is_active' => false])->assertOk()->assertJsonPath('data.is_active', false);

        $list = $this->getJson('/api/admin/payment-places')->assertOk()->json('data');
        $this->assertSame(['Office cash'], array_column($list, 'name'));

        // Only the super admin: a shop owner is refused.
        $owner = User::where('email', 'raj@water.in')->first();
        Sanctum::actingAs($owner);
        $this->getJson('/api/admin/payment-places')->assertForbidden();
        $this->postJson('/api/admin/payment-places', ['name' => 'Mine'])->assertForbidden();
    }

    public function test_an_offline_payment_must_say_where_the_money_went(): void
    {
        $body = ['plan_id' => $this->plan, 'offline_payment' => ['amount' => 250, 'method' => 'cash']];
        $this->putJson("/api/admin/companies/{$this->company}", $body)->assertUnprocessable();   // no place
        $this->putJson("/api/admin/companies/{$this->company}", ['offline_payment' => ['place_id' => 999] + $body['offline_payment']] + $body)->assertUnprocessable(); // not a place

        $off = $this->place('PhonePe');
        $this->putJson("/api/admin/payment-places/{$off}", ['is_active' => false])->assertOk();
        $this->receive($off)->assertUnprocessable();                                              // switched-off place

        $on = $this->place('HDFC Bank');
        $this->receive($on)->assertOk()->assertJsonPath('data.payments.0.place', 'HDFC Bank');
        $this->assertSame($on, BillingPayment::withoutGlobalScope('company')->latest('id')->value('place_id'));
    }

    public function test_the_dashboard_splits_the_money_by_razorpay_and_place(): void
    {
        $cash = $this->place('Cash in office');
        $bank = $this->place('HDFC Bank');
        $this->receive($cash, 250)->assertOk();
        $this->receive($cash, 250)->assertOk();
        $this->receive($bank, 1999)->assertOk();
        // Razorpay money, and an old offline payment from before places existed.
        BillingPayment::create(['company_id' => $this->company, 'plan_id' => $this->plan, 'razorpay_payment_id' => 'pay_X1', 'amount' => 500, 'mode' => 'online']);
        BillingPayment::create(['company_id' => $this->company, 'plan_id' => $this->plan, 'amount' => 100, 'mode' => 'offline', 'method' => 'upi']);

        $split = collect($this->getJson('/api/admin/overview')->assertOk()->json('split.all_time'))->keyBy('key');
        $this->assertEquals(500, $split['razorpay']['amount']);
        $this->assertEquals(500, $split["place:{$cash}"]['amount']);
        $this->assertSame(2, $split["place:{$cash}"]['count']);
        $this->assertEquals(1999, $split["place:{$bank}"]['amount']);
        $this->assertEquals(100, $split['none']['amount']);
        $this->assertNull($split['razorpay']['name']);
        $this->assertSame('HDFC Bank', $split["place:{$bank}"]['name']);

        // The split adds up to the dashboard's total.
        $overview = $this->getJson('/api/admin/overview')->json();
        $this->assertEquals($overview['revenue']['total'], collect($overview['split']['all_time'])->sum('amount'));
        $this->assertEquals(collect($overview['split']['this_month'])->sum('amount'), $overview['revenue']['this_month']);

        // Places list shows how much each received.
        $row = collect($this->getJson('/api/admin/payment-places')->json('data'))->firstWhere('id', $bank);
        $this->assertEquals(1999, $row['total']);
    }

    public function test_an_offline_payment_entered_by_mistake_can_be_deleted_but_a_razorpay_one_cannot(): void
    {
        $cash = $this->place('Cash in office');
        $this->receive($cash, 250)->assertOk();
        $offline = BillingPayment::withoutGlobalScope('company')->where('mode', 'offline')->latest('id')->first();
        $online = BillingPayment::create(['company_id' => $this->company, 'plan_id' => $this->plan, 'razorpay_payment_id' => 'pay_Z9', 'amount' => 1999, 'mode' => 'online']);
        $endsOn = $this->getJson("/api/admin/companies/{$this->company}")->json('data.expires_at');

        // Razorpay money is never deleted from here.
        $this->deleteJson("/api/admin/companies/{$this->company}/payments/{$online->id}")->assertUnprocessable();
        $this->assertDatabaseHas('billing_payments', ['id' => $online->id]);

        // Another company's payment id is simply not found.
        $other = $this->postJson('/api/admin/companies', [
            'name' => 'Om Water', 'owner_name' => 'Om', 'owner_email' => 'om@water.in', 'owner_mobile' => '9822003344', 'owner_password' => 'om123456',
        ])->assertCreated()->json('data.id');
        $this->deleteJson("/api/admin/companies/{$other}/payments/{$offline->id}")->assertNotFound();

        // The offline one goes; the plan's end date is left alone; the dashboard split drops it; the audit log remembers it.
        $this->deleteJson("/api/admin/companies/{$this->company}/payments/{$offline->id}")->assertOk()->assertJsonPath('data.expires_at', $endsOn);
        $this->assertDatabaseMissing('billing_payments', ['id' => $offline->id]);
        $split = collect($this->getJson('/api/admin/overview')->json('split.all_time'))->keyBy('key');
        $this->assertFalse($split->has("place:{$cash}"));
        $log = \App\Models\AdminAuditLog::where('action', 'company.payment_deleted')->where('company_id', $this->company)->first();
        $this->assertNotNull($log);
        $this->assertEquals(250, $log->meta['amount']);
        $this->assertSame('Cash in office', $log->meta['place']);

        // Only the super admin.
        Sanctum::actingAs(User::where('email', 'raj@water.in')->first());
        $this->deleteJson("/api/admin/companies/{$this->company}/payments/{$online->id}")->assertForbidden();
    }

    public function test_payments_with_no_place_are_listed_with_their_company_and_can_be_given_one(): void
    {
        $bank = $this->place('HDFC Bank');
        // An older offline payment (from before places existed), a Razorpay one, and a new offline one with a place.
        $old = BillingPayment::create(['company_id' => $this->company, 'plan_id' => $this->plan, 'amount' => 250, 'mode' => 'offline', 'method' => 'upi', 'note' => 'first month']);
        $online = BillingPayment::create(['company_id' => $this->company, 'plan_id' => $this->plan, 'razorpay_payment_id' => 'pay_Q1', 'amount' => 1999, 'mode' => 'online']);
        $this->receive($bank, 500)->assertOk();

        $list = $this->getJson('/api/admin/payments/unplaced')->assertOk()->json('data');
        $this->assertSame([$old->id], array_column($list, 'id'));           // not the Razorpay one, not the one with a place
        $this->assertSame('Raj Water', $list[0]['company']['name']);
        $this->assertEquals(250, $list[0]['amount']);
        $this->assertSame('upi', $list[0]['method']);

        // The dashboard shows it as "no place" until it is given one.
        $none = fn () => collect($this->getJson('/api/admin/overview')->json('split.all_time'))->firstWhere('key', 'none');
        $this->assertEquals(250, $none()['amount']);

        $this->putJson("/api/admin/payments/{$old->id}/place", ['place_id' => $bank])->assertOk();
        $this->assertSame($bank, $old->fresh()->place_id);
        $this->assertSame([], $this->getJson('/api/admin/payments/unplaced')->json('data'));
        $this->assertNull($none());
        $split = collect($this->getJson('/api/admin/overview')->json('split.all_time'))->keyBy('key');
        $this->assertEquals(750, $split["place:{$bank}"]['amount']);
        $this->assertSame(1, \App\Models\AdminAuditLog::where('action', 'company.payment_place_set')->where('company_id', $this->company)->count());

        // Razorpay money has no place; a switched-off place cannot be used; an owner cannot do any of this.
        $this->putJson("/api/admin/payments/{$online->id}/place", ['place_id' => $bank])->assertUnprocessable();
        $off = $this->place('Old wallet');
        $this->putJson("/api/admin/payment-places/{$off}", ['is_active' => false])->assertOk();
        $other = BillingPayment::create(['company_id' => $this->company, 'plan_id' => $this->plan, 'amount' => 100, 'mode' => 'offline', 'method' => 'cash']);
        $this->putJson("/api/admin/payments/{$other->id}/place", ['place_id' => $off])->assertUnprocessable();
        Sanctum::actingAs(User::where('email', 'raj@water.in')->first());
        $this->getJson('/api/admin/payments/unplaced')->assertForbidden();
        $this->putJson("/api/admin/payments/{$other->id}/place", ['place_id' => $bank])->assertForbidden();
    }
}

