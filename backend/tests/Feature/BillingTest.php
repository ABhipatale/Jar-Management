<?php

namespace Tests\Feature;

use App\Models\BillingEvent;
use App\Models\BillingOrder;
use App\Models\BillingPayment;
use App\Models\Company;
use App\Models\Plan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BillingTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-10-08 10:00:00');
        $this->owner = User::factory()->create();
        Sanctum::actingAs($this->owner);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Fake Razorpay: payments by id; the API can be switched "down". */
    private array $rzp = [];

    private int $orders = 0;

    private bool $apiDown = false;

    private bool $captureFails = false;

    private function keys(): void
    {
        config(['services.razorpay' => ['key_id' => 'rzp_test_key', 'key_secret' => 'secret123', 'webhook_secret' => 'whsec']]);
        Http::fake(function (HttpRequest $r) {
            $path = Str::after($r->url(), '/v1');
            if ($r->method() === 'POST' && $path === '/orders') {
                return Http::response(['id' => 'order_RZP'.(++$this->orders), 'status' => 'created']);
            }
            if ($this->apiDown) {
                return Http::response('down', 503);
            }
            if ($r->method() === 'GET' && preg_match('#^/orders/([^/]+)/payments$#', $path, $m)) {
                return Http::response(['items' => array_values(array_filter($this->rzp, fn ($p) => $p['order_id'] === $m[1]))]);
            }
            if ($r->method() === 'POST' && preg_match('#^/payments/([^/]+)/capture$#', $path, $m)) {
                $p = $this->rzp[$m[1]] ?? null;
                if (! $p || $p['status'] !== 'authorized' || $this->captureFails || $r['amount'] !== $p['amount']) {
                    return Http::response(['error' => ['description' => 'cannot capture']], 400);
                }

                return Http::response($this->rzp[$m[1]] = ['status' => 'captured'] + $p);
            }
            if ($r->method() === 'GET' && preg_match('#^/payments/([^/]+)$#', $path, $m)) {
                return isset($this->rzp[$m[1]]) ? Http::response($this->rzp[$m[1]]) : Http::response(['error' => []], 400);
            }

            return Http::response(['error' => 'unexpected '.$r->method().' '.$path], 404);
        });
    }

    /** A payment that exists at Razorpay (amount defaults to the order's amount). */
    private function rzpPayment(string $orderId, string $paymentId, string $status = 'captured', ?int $paise = null): array
    {
        $paise ??= (int) round(BillingOrder::withoutGlobalScope('company')->where('razorpay_order_id', $orderId)->value('amount') * 100);

        return $this->rzp[$paymentId] = ['id' => $paymentId, 'order_id' => $orderId, 'amount' => $paise,
            'currency' => 'INR', 'status' => $status, 'amount_refunded' => 0];
    }

    private function pay(string $orderId, string $paymentId)
    {
        if (! isset($this->rzp[$paymentId]) && BillingOrder::withoutGlobalScope('company')->where('razorpay_order_id', $orderId)->exists()) {
            $this->rzpPayment($orderId, $paymentId);
        }

        return $this->postJson('/api/billing/verify', ['razorpay_payment_id' => $paymentId, 'razorpay_order_id' => $orderId,
            'razorpay_signature' => hash_hmac('sha256', $orderId.'|'.$paymentId, 'secret123')]);
    }

    private function monthly(): Plan
    {
        return Plan::where('interval', 'month')->firstOrFail();
    }

    private function webhook(array $event, ?string $secret = 'whsec', ?string $eventId = null)
    {
        $body = json_encode($event);

        return $this->call('POST', '/api/billing/webhook', [], [], [], array_filter([
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_RAZORPAY_SIGNATURE' => hash_hmac('sha256', $body, $secret),
            'HTTP_X_RAZORPAY_EVENT_ID' => $eventId,
        ]), $body);
    }

    private function event(string $name, array $payment, ?array $refund = null): array
    {
        return ['event' => $name, 'payload' => array_filter([
            'payment' => ['entity' => $payment],
            'refund' => $refund ? ['entity' => $refund] : null,
        ])];
    }

    private function company(): Company
    {
        return Company::withTrashed()->find($this->owner->company_id);
    }

    private function newOrder(?Plan $plan = null): string
    {
        return $this->postJson('/api/billing/order', ['plan_id' => ($plan ?? $this->monthly())->id])->assertOk()->json('order_id');
    }

    public function test_starts_with_monthly_250_and_yearly_1999(): void
    {
        $plans = $this->getJson('/api/billing')->assertOk()->assertJsonPath('enabled', false)->json('plans');
        $this->assertSame([['Monthly', 250, 'month'], ['Yearly', 1999, 'year']], array_map(fn ($p) => [$p['name'], (int) $p['price'], $p['interval']], $plans));
    }

    public function test_without_razorpay_keys_payment_is_politely_refused(): void
    {
        $this->postJson('/api/billing/order', ['plan_id' => $this->monthly()->id])
            ->assertStatus(422)->assertJsonValidationErrors('payment');
    }

    public function test_one_time_payment_extends_the_plan_by_one_month(): void
    {
        $this->keys();
        $this->owner->company->update(['expires_at' => '2026-10-10']); // still 2 days left

        $this->postJson('/api/billing/order', ['plan_id' => $this->monthly()->id])->assertOk()
            ->assertJsonPath('order_id', 'order_RZP1')
            ->assertJsonPath('amount', 25000)
            ->assertJsonPath('key_id', 'rzp_test_key');
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/orders') && $r['amount'] === 25000 && $r['currency'] === 'INR');

        $this->pay('order_RZP1', 'pay_1')->assertOk()->assertJsonPath('expires_at', '2026-11-10'); // added on top of the days left
        $this->assertSame('Monthly', $this->owner->company->fresh()->plan);

        // Paying again (next month, or early) adds another month; nothing renews by itself.
        $this->postJson('/api/billing/order', ['plan_id' => $this->monthly()->id])->assertJsonPath('order_id', 'order_RZP2');
        $this->pay('order_RZP2', 'pay_2')->assertOk()->assertJsonPath('expires_at', '2026-12-10');
        $this->assertSame(2, BillingPayment::count());
    }

    public function test_price_changed_by_super_admin_is_charged_on_the_next_payment(): void
    {
        $this->keys();
        $plan = $this->monthly();
        Sanctum::actingAs(User::factory()->superAdmin()->create());
        $this->putJson("/api/admin/plans/{$plan->id}", ['price' => 299])->assertOk();

        Sanctum::actingAs($this->owner);
        $this->assertSame(299, (int) collect($this->getJson('/api/billing')->json('plans'))->firstWhere('id', $plan->id)['price']);
        $this->postJson('/api/billing/order', ['plan_id' => $plan->id])->assertOk()->assertJsonPath('amount', 29900);
        $this->pay('order_RZP1', 'pay_1')->assertOk();
        $this->assertSame(299.0, BillingPayment::first()->amount);
    }

    public function test_bad_signature_does_not_extend(): void
    {
        $this->keys();
        $this->postJson('/api/billing/order', ['plan_id' => $this->monthly()->id])->assertOk();
        $this->postJson('/api/billing/verify', ['razorpay_payment_id' => 'pay_1', 'razorpay_order_id' => 'order_RZP1', 'razorpay_signature' => 'forged'])
            ->assertStatus(422);
        $this->assertNull($this->owner->company->fresh()->expires_at);
    }

    public function test_order_paid_webhook_extends_once_and_rejects_forgeries(): void
    {
        $this->keys();
        $this->owner->company->update(['expires_at' => '2026-10-05']); // already expired
        $this->postJson('/api/billing/order', ['plan_id' => Plan::where('interval', 'year')->value('id')])->assertOk();

        $paid = ['event' => 'order.paid', 'payload' => [
            'order' => ['entity' => ['id' => 'order_RZP1', 'status' => 'paid']],
            'payment' => ['entity' => ['id' => 'pay_9', 'order_id' => 'order_RZP1', 'amount' => 199900, 'currency' => 'INR', 'status' => 'captured']],
        ]];
        $this->app['auth']->forgetGuards();
        $this->webhook($paid, 'wrong-secret')->assertStatus(400);
        $this->webhook($paid)->assertOk();
        $this->webhook($paid)->assertOk(); // Razorpay retry: counted once

        $company = Company::find($this->owner->company_id);
        $this->assertSame('2027-10-08', $company->expires_at->toDateString()); // from today, since it had expired
        $this->assertSame(1, BillingPayment::withoutGlobalScope('company')->count());

        // The app's own verify() for the same payment does not add a second year.
        Sanctum::actingAs($this->owner);
        $this->pay('order_RZP1', 'pay_9')->assertOk()->assertJsonPath('expires_at', '2027-10-08');
    }

    public function test_expired_company_sees_plans_but_nothing_else(): void
    {
        $this->owner->company->update(['expires_at' => now()->subDay()]);
        $this->getJson('/api/billing')->assertOk()->assertJsonCount(2, 'plans');
        $this->getJson('/api/customers')->assertForbidden()->assertJsonPath('code', 'company_expired');
    }

    public function test_super_admin_manages_plans(): void
    {
        Sanctum::actingAs(User::factory()->superAdmin()->create());
        $id = $this->postJson('/api/admin/plans', ['name' => 'Quarterly', 'price' => 699, 'interval' => 'month'])->assertCreated()->json('data.id');
        $this->putJson("/api/admin/plans/{$id}", ['price' => 650, 'is_active' => false])->assertOk()->assertJsonPath('data.price', 650);
        $this->getJson('/api/admin/plans')->assertOk()->assertJsonCount(3, 'data');

        // Inactive plans are hidden from companies and cannot be bought.
        Sanctum::actingAs($this->owner);
        $this->getJson('/api/billing')->assertJsonCount(2, 'plans');
        $this->postJson('/api/billing/order', ['plan_id' => $id])->assertStatus(422)->assertJsonValidationErrors('plan_id');

        Sanctum::actingAs(User::factory()->superAdmin()->create());
        $this->deleteJson("/api/admin/plans/{$id}")->assertOk();
        $this->getJson('/api/admin/plans')->assertJsonCount(2, 'data');
    }

    public function test_super_admin_overview_shows_plan_revenue(): void
    {
        $this->keys();
        $this->postJson('/api/billing/order', ['plan_id' => $this->monthly()->id]);
        $this->pay('order_RZP1', 'pay_1')->assertOk();

        Sanctum::actingAs(User::factory()->superAdmin()->create());
        $res = $this->getJson('/api/admin/overview')->assertOk()
            ->assertJsonPath('revenue.payments', 1)
            ->assertJsonPath('recent_payments.0.plan', 'Monthly')
            ->assertJsonCount(6, 'revenue.months');
        $this->assertEquals(250, $res->json('revenue.this_month'));
        $this->assertEquals(250, $res->json('revenue.total'));
        $this->assertSame('2026-10', $res->json('revenue.months.5.month'));

        Sanctum::actingAs($this->owner);
        $this->getJson('/api/admin/overview')->assertForbidden();
    }

    public function test_plan_description_in_both_languages(): void
    {
        Sanctum::actingAs(User::factory()->superAdmin()->create());
        $id = $this->monthly()->id;
        $this->putJson("/api/admin/plans/{$id}", ['description' => 'Perfect to get started.', 'description_mr' => 'नवीन सुरुवात करणाऱ्यांसाठी उत्तम.'])
            ->assertOk()->assertJsonPath('data.description_mr', 'नवीन सुरुवात करणाऱ्यांसाठी उत्तम.');

        Sanctum::actingAs($this->owner);
        $plan = collect($this->getJson('/api/billing')->json('plans'))->firstWhere('id', $id);
        $this->assertSame('Perfect to get started.', $plan['description']);
        $this->assertSame('नवीन सुरुवात करणाऱ्यांसाठी उत्तम.', $plan['description_mr']);
    }

    public function test_company_users_cannot_manage_plans(): void
    {
        $this->postJson('/api/admin/plans', ['name' => 'Free', 'price' => 1, 'interval' => 'month'])->assertForbidden();
    }

    // ------------------------------------------------------------- hardening: never lose a paid order

    public function test_checkout_signature_alone_is_not_enough_payment_must_be_captured(): void
    {
        $this->keys();
        $order = $this->newOrder();
        $this->rzpPayment($order, 'pay_1', 'failed');
        $this->pay($order, 'pay_1')->assertStatus(422)->assertJsonValidationErrors('payment');
        $this->assertNull($this->company()->expires_at);
    }

    public function test_authorized_payment_is_captured_with_our_amount_then_activated(): void
    {
        $this->keys();
        $order = $this->newOrder();
        $this->rzpPayment($order, 'pay_1', 'authorized');
        $this->pay($order, 'pay_1')->assertOk()->assertJsonPath('expires_at', '2026-11-08');
        $this->assertSame('captured', $this->rzp['pay_1']['status']);
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/payments/pay_1/capture') && $r['amount'] === 25000);
    }

    public function test_authorized_payment_that_cannot_be_captured_is_not_activated(): void
    {
        $this->keys();
        $this->captureFails = true;
        $order = $this->newOrder();
        $this->rzpPayment($order, 'pay_1', 'authorized');
        $this->pay($order, 'pay_1')->assertStatus(422);
        $this->assertNull($this->company()->expires_at);
        $this->assertSame(0, BillingPayment::count());
    }

    public function test_razorpay_api_down_at_confirm_activates_on_signature_flags_it_then_check_clears_it(): void
    {
        $this->keys();
        $order = $this->newOrder();
        $this->rzpPayment($order, 'pay_1');
        $this->apiDown = true;
        $this->pay($order, 'pay_1')->assertOk()->assertJsonPath('expires_at', '2026-11-08');
        $this->assertStringStartsWith('activated on signature only', BillingOrder::first()->review_note);

        $this->apiDown = false;
        // Throttled within 15 seconds: does not call Razorpay yet.
        $this->postJson('/api/billing/check')->assertOk()->assertJsonPath('result', 'none');
        $this->assertTrue(BillingOrder::first()->unverified);

        Carbon::setTestNow(now()->addMinute());
        $this->postJson('/api/billing/check')->assertOk()->assertJsonPath('result', 'none');
        $orderRow = BillingOrder::first();
        $this->assertFalse($orderRow->unverified);
        $this->assertNull($orderRow->review_note);
        $this->assertSame(1, BillingPayment::count());
    }

    public function test_check_finds_a_payment_when_neither_popup_nor_webhook_reported_it(): void
    {
        $this->keys();
        $order = $this->newOrder();
        $this->postJson('/api/billing/check')->assertOk()->assertJsonPath('result', 'pending');

        // UPI finished in the other app; the page reloaded and the webhook is switched off.
        $this->rzpPayment($order, 'pay_1');
        Carbon::setTestNow(now()->addSeconds(20));
        $this->postJson('/api/billing/check')->assertOk()->assertJsonPath('result', 'activated')->assertJsonPath('expires_at', '2026-11-08');
        $this->postJson('/api/billing/check')->assertOk()->assertJsonPath('result', 'none'); // nothing left to look at
    }

    public function test_late_success_after_a_failed_attempt_is_activated(): void
    {
        $this->keys();
        $order = $this->newOrder();
        $this->app['auth']->forgetGuards();
        $this->webhook($this->event('payment.failed', ['id' => 'pay_1', 'order_id' => $order, 'status' => 'failed']), eventId: 'evt_1')->assertOk();
        $this->assertSame('failed', BillingOrder::withoutGlobalScope('company')->first()->status);

        // Retry inside the same popup succeeded with another payment.
        $this->webhook($this->event('payment.captured', $this->rzpPayment($order, 'pay_2')), eventId: 'evt_2')->assertOk();
        $this->assertSame('2026-11-08', $this->company()->expires_at->toDateString());

        // A failed event arriving late never un-pays it.
        $this->webhook($this->event('payment.failed', ['id' => 'pay_1', 'order_id' => $order, 'status' => 'failed']), eventId: 'evt_3')->assertOk();
        $this->assertSame('paid', BillingOrder::withoutGlobalScope('company')->first()->status);
    }

    public function test_same_event_twice_and_order_paid_plus_payment_captured_activate_once(): void
    {
        $this->keys();
        $order = $this->newOrder();
        $p = $this->rzpPayment($order, 'pay_1');
        $this->app['auth']->forgetGuards();
        $this->webhook($this->event('payment.captured', $p), eventId: 'evt_1')->assertOk();
        $this->webhook($this->event('payment.captured', $p), eventId: 'evt_1')->assertOk();
        $this->webhook(['event' => 'order.paid', 'payload' => ['order' => ['entity' => ['id' => $order]], 'payment' => ['entity' => $p]]], eventId: 'evt_2')->assertOk();

        $this->assertSame('2026-11-08', $this->company()->expires_at->toDateString());
        $this->assertSame(1, BillingPayment::withoutGlobalScope('company')->count());
        $this->assertSame(2, BillingEvent::count());
        $this->assertSame(['activated', 'repeat'], BillingEvent::orderBy('id')->pluck('result')->all());
    }

    public function test_webhook_crash_is_retried_with_the_same_event_id_and_processed(): void
    {
        $this->keys();
        $order = $this->newOrder();
        $p = $this->rzpPayment($order, 'pay_1');
        $boom = true;
        BillingPayment::creating(function () use (&$boom) {
            if ($boom) {
                $boom = false;
                throw new \RuntimeException('database hiccup');
            }
        });
        $this->app['auth']->forgetGuards();
        $this->withoutExceptionHandling();
        try {
            $this->webhook($this->event('payment.captured', $p), eventId: 'evt_1');
            $this->fail('should have thrown');
        } catch (\RuntimeException $e) {
            $this->assertSame('database hiccup', $e->getMessage());
        }
        $this->withExceptionHandling();
        $this->assertSame(0, BillingEvent::count()); // forgotten, so the retry is not a "duplicate"
        $this->assertNull($this->company()->expires_at);

        $this->webhook($this->event('payment.captured', $p), eventId: 'evt_1')->assertOk();
        $this->assertSame('2026-11-08', $this->company()->expires_at->toDateString());
    }

    public function test_event_stuck_in_processing_is_taken_over_after_a_minute(): void
    {
        $this->keys();
        $order = $this->newOrder();
        $p = $this->rzpPayment($order, 'pay_1');
        $this->app['auth']->forgetGuards();

        BillingEvent::create(['event_id' => 'evt_1', 'event' => 'payment.captured', 'result' => 'processing']);
        $this->webhook($this->event('payment.captured', $p), eventId: 'evt_1')->assertStatus(409);
        $this->assertNull($this->company()->expires_at); // still being processed by the first delivery

        Carbon::setTestNow(now()->addMinutes(2));
        $this->webhook($this->event('payment.captured', $p), eventId: 'evt_1')->assertOk();
        $this->assertNotNull($this->company()->expires_at);
        $this->assertSame('activated', BillingEvent::first()->result);
    }

    public function test_wrong_amount_unknown_order_and_deleted_company_answer_200_and_are_flagged(): void
    {
        $this->keys();
        $order = $this->newOrder();
        $this->app['auth']->forgetGuards();

        $this->webhook($this->event('payment.captured', $this->rzpPayment($order, 'pay_1', paise: 100)), eventId: 'e1')->assertOk();
        $this->assertNull($this->company()->expires_at);
        $this->assertStringContainsString('amount 100 paise', BillingOrder::withoutGlobalScope('company')->first()->review_note);

        $this->webhook($this->event('payment.captured', ['id' => 'pay_x', 'order_id' => 'order_other', 'amount' => 25000, 'currency' => 'INR', 'status' => 'captured']), eventId: 'e2')->assertOk();
        $this->assertSame('ignored', BillingEvent::where('event_id', 'e2')->value('result'));

        $this->company()->delete();
        $this->webhook($this->event('payment.captured', $this->rzpPayment($order, 'pay_2')), eventId: 'e3')->assertOk();
        $this->assertSame('needs_review', BillingEvent::where('event_id', 'e3')->value('result'));
        $this->assertSame(0, BillingPayment::withoutGlobalScope('company')->count());
    }

    public function test_authorized_webhook_captures_the_payment(): void
    {
        $this->keys();
        $order = $this->newOrder();
        $this->app['auth']->forgetGuards();
        $this->webhook($this->event('payment.authorized', $this->rzpPayment($order, 'pay_1', 'authorized')), eventId: 'e1')->assertOk();
        $this->assertSame('captured', $this->rzp['pay_1']['status']);
        $this->assertNotNull($this->company()->expires_at);
    }

    public function test_second_captured_payment_on_a_paid_order_is_flagged_not_double_counted(): void
    {
        $this->keys();
        $order = $this->newOrder();
        $this->pay($order, 'pay_1')->assertOk();
        $this->app['auth']->forgetGuards();
        $this->webhook($this->event('payment.captured', $this->rzpPayment($order, 'pay_2')), eventId: 'e1')->assertOk();

        $this->assertSame('2026-11-08', $this->company()->expires_at->toDateString());
        $this->assertStringContainsString('second payment pay_2', BillingOrder::withoutGlobalScope('company')->first()->review_note);
    }

    public function test_refunds_are_recorded_and_revenue_is_net_but_plan_is_kept(): void
    {
        $this->keys();
        $order = $this->newOrder();
        $this->pay($order, 'pay_1')->assertOk();
        $this->app['auth']->forgetGuards();

        $p = ['amount_refunded' => 5000] + $this->rzp['pay_1'];
        $this->webhook($this->event('refund.processed', $p, ['id' => 'rfnd_1', 'payment_id' => 'pay_1', 'amount' => 5000]), eventId: 'r1')->assertOk();
        $row = BillingPayment::withoutGlobalScope('company')->first();
        $this->assertSame(50.0, $row->refunded_amount);
        $this->assertSame('paid', $row->status);

        $p['amount_refunded'] = 25000;
        $this->webhook($this->event('refund.processed', $p, ['id' => 'rfnd_2', 'payment_id' => 'pay_1', 'amount' => 20000]), eventId: 'r2')->assertOk();
        $this->assertSame('refunded', $row->fresh()->status);
        $this->assertSame('refunded', BillingOrder::withoutGlobalScope('company')->first()->status);
        $this->assertSame('2026-11-08', $this->company()->expires_at->toDateString()); // owner decides

        Sanctum::actingAs(User::factory()->superAdmin()->create());
        $this->assertEquals(0, $this->getJson('/api/admin/overview')->json('revenue.total'));
    }

    public function test_open_order_is_reused_for_the_same_plan_new_one_for_another(): void
    {
        $this->keys();
        $first = $this->newOrder();
        $this->assertSame($first, $this->newOrder()); // two taps / two tabs: one Razorpay order
        $this->assertNotSame($first, $this->newOrder(Plan::where('interval', 'year')->first()));
        Carbon::setTestNow(now()->addMinutes(31));
        $this->assertNotSame($first, $this->newOrder());
    }

    public function test_starting_a_payment_when_an_earlier_one_was_paid_says_already_paid(): void
    {
        $this->keys();
        $order = $this->newOrder();
        $this->rzpPayment($order, 'pay_1'); // paid, but the app never heard about it
        $this->postJson('/api/billing/order', ['plan_id' => $this->monthly()->id])->assertOk()
            ->assertJsonPath('mode', 'already_paid')->assertJsonPath('expires_at', '2026-11-08');
        $this->assertSame(1, $this->orders);
    }

    public function test_plan_edited_after_the_order_keeps_the_period_that_was_sold(): void
    {
        $this->keys();
        $plan = $this->monthly();
        $order = $this->newOrder($plan);
        $plan->update(['interval' => 'year']);
        $this->pay($order, 'pay_1')->assertOk()->assertJsonPath('expires_at', '2026-11-08');
    }

    public function test_month_end_does_not_overflow(): void
    {
        $this->keys();
        $this->owner->company->update(['expires_at' => '2027-01-31 00:00:00']);
        $this->pay($this->newOrder(), 'pay_1')->assertOk()->assertJsonPath('expires_at', '2027-02-28');
    }

    public function test_tenant_isolation(): void
    {
        $this->keys();
        $order = $this->newOrder();
        $this->rzpPayment($order, 'pay_1');

        $other = User::factory()->create();
        Sanctum::actingAs($other);
        $this->pay($order, 'pay_1')->assertStatus(422);
        $this->postJson('/api/billing/check')->assertOk()->assertJsonPath('result', 'none');
        $this->assertNull($this->company()->expires_at);
        $this->assertNull(Company::find($other->company_id)->expires_at);

        $this->postJson("/api/admin/companies/{$this->owner->company_id}/billing-check")->assertForbidden();
        Sanctum::actingAs(User::factory()->superAdmin()->create());
        $this->postJson("/api/admin/companies/{$this->owner->company_id}/billing-check")->assertOk()
            ->assertJsonPath('result', 'activated');
        $this->assertSame('2026-11-08', $this->company()->expires_at->toDateString());
    }

    public function test_webhook_without_configured_secret_is_refused(): void
    {
        $this->keys();
        config(['services.razorpay.webhook_secret' => '']);
        $this->app['auth']->forgetGuards();
        $this->webhook(['event' => 'order.paid'], '')->assertStatus(400);
    }

    public function test_racing_second_payment_on_same_order_is_flagged_inside_activate(): void
    {
        $this->keys();
        $order = $this->newOrder();
        $this->rzpPayment($order, 'pay_1');
        $this->rzpPayment($order, 'pay_2');

        // Simulate pay_1 committing in a concurrent webhook right as verify('pay_2') looks up pay_2.
        $raced = false;
        Http::fake(function (HttpRequest $r) use ($order, &$raced) {
            $path = Str::after($r->url(), '/v1');
            if ($r->method() === 'GET' && $path === '/payments/pay_2') {
                if (! $raced) {
                    $raced = true;
                    $row = BillingOrder::withoutGlobalScope('company')->where('razorpay_order_id', $order)->first();
                    $row->update(['status' => 'paid', 'razorpay_payment_id' => 'pay_1']);
                    BillingPayment::create([
                        'company_id' => $row->company_id,
                        'billing_order_id' => $row->id,
                        'plan_id' => $row->plan_id,
                        'razorpay_payment_id' => 'pay_1',
                        'amount' => $row->amount,
                        'period_end' => now()->addMonthNoOverflow(),
                    ]);
                }

                return Http::response($this->rzp['pay_2']);
            }

            return Http::response(['error' => 'unexpected'], 404);
        });

        $this->pay($order, 'pay_2')->assertStatus(422);
        $this->assertStringContainsString('second payment pay_2', BillingOrder::withoutGlobalScope('company')->first()->review_note);
        $this->assertSame(1, BillingPayment::withoutGlobalScope('company')->count());
    }

    public function test_flagged_order_is_skipped_by_company_check_and_can_be_resolved_by_admin(): void
    {
        $this->keys();
        $order = $this->newOrder();
        $this->app['auth']->forgetGuards();
        $this->webhook($this->event('payment.captured', $this->rzpPayment($order, 'pay_1', paise: 100)), eventId: 'e1')->assertOk();

        Sanctum::actingAs($this->owner);
        $this->getJson('/api/billing')->assertOk()->assertJsonPath('payment_review', true);

        // Regular company check skips already-flagged orders and hits Razorpay 0 extra times.
        Http::assertSentCount(1); // only POST /orders
        $this->postJson('/api/billing/check')->assertOk()->assertJsonPath('result', 'none');
        Http::assertSentCount(1);

        $orderId = BillingOrder::first()->id;
        $this->postJson("/api/admin/companies/{$this->owner->company_id}/billing-orders/{$orderId}/resolve")->assertForbidden();

        // Super-admin billing-check still sees needs_review, then Mark resolved clears & closes it.
        Sanctum::actingAs(User::factory()->superAdmin()->create());
        $this->postJson("/api/admin/companies/{$this->owner->company_id}/billing-check")->assertOk()
            ->assertJsonPath('result', 'needs_review');
        $this->postJson("/api/admin/companies/{$this->owner->company_id}/billing-orders/{$orderId}/resolve")->assertOk()
            ->assertJsonCount(0, 'data.payment_reviews');

        $row = BillingOrder::withoutGlobalScope('company')->find($orderId);
        $this->assertNull($row->review_note);
        $this->assertSame('closed', $row->status);

        Sanctum::actingAs($this->owner);
        $this->getJson('/api/billing')->assertOk()->assertJsonPath('payment_review', false);
    }

    public function test_second_payment_note_does_not_hide_signature_only_reconfirm(): void
    {
        $this->keys();
        $order = $this->newOrder();
        $this->rzpPayment($order, 'pay_1');
        $this->apiDown = true;
        $this->pay($order, 'pay_1')->assertOk();

        // A second payment arrives and sets review_note while order is still unverified.
        $this->app['auth']->forgetGuards();
        $this->webhook($this->event('payment.captured', $this->rzpPayment($order, 'pay_2')), eventId: 'e2')->assertOk();

        $this->apiDown = false;
        Sanctum::actingAs($this->owner);
        Carbon::setTestNow(now()->addMinute());
        $this->postJson('/api/billing/check')->assertOk()->assertJsonPath('result', 'none');

        $row = BillingOrder::first();
        $this->assertFalse($row->unverified);
        $this->assertStringContainsString('second payment pay_2', $row->review_note);
    }

    public function test_already_paid_on_different_plan_names_both_plans(): void
    {
        $this->keys();
        $order = $this->newOrder($this->monthly());
        $this->rzpPayment($order, 'pay_1');

        $yearly = Plan::where('interval', 'year')->firstOrFail();
        $res = $this->postJson('/api/billing/order', ['plan_id' => $yearly->id])->assertOk()
            ->assertJsonPath('mode', 'already_paid')
            ->assertJsonPath('expires_at', '2026-11-08');
        $this->assertStringContainsString('मासिक', $res->json('message'));
        $this->assertStringContainsString('वार्षिक', $res->json('message'));
    }

    public function test_refunding_a_flagged_second_payment_updates_the_review_note(): void
    {
        $this->keys();
        $order = $this->newOrder();
        $this->pay($order, 'pay_1')->assertOk();
        $this->app['auth']->forgetGuards();

        $this->webhook($this->event('payment.captured', $this->rzpPayment($order, 'pay_2')), eventId: 'e_second')->assertOk();
        $this->assertStringContainsString('second payment pay_2', BillingOrder::withoutGlobalScope('company')->first()->review_note);

        // Refund webhook with only refund entity (no payment.order_id): still matches via review_note and marks it refunded.
        $this->webhook([
            'event' => 'refund.processed',
            'payload' => ['refund' => ['entity' => ['id' => 'rfnd_2', 'payment_id' => 'pay_2', 'amount' => 25000]]],
        ], eventId: 'e_refund')->assertOk();

        $row = BillingOrder::withoutGlobalScope('company')->first();
        $this->assertStringContainsString('second payment pay_2', $row->review_note);
        $this->assertStringContainsString('refunded', $row->review_note);
        $this->assertSame('refunded', BillingEvent::where('event_id', 'e_refund')->value('result'));
        $this->assertSame('paid', BillingPayment::withoutGlobalScope('company')->first()->status);
    }
}
