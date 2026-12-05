<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Delivery boy logins: added by the owner, limited to the delivery screens, and to the customers they serve. */
class DeliveryBoyTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private int $ravi;

    private int $amit;

    private array $c = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create();
        $this->owner->company->update(['delivery_enabled' => true, 'routes_enabled' => true]);
        Sanctum::actingAs($this->owner);
        $this->postJson('/api/jars', ['quantity' => 50])->assertCreated();

        $this->ravi = $this->addBoy('Ravi', '9876500001');
        $this->amit = $this->addBoy('Amit', '9876500002');

        // One customer for each boy and one that nobody is assigned to; all on the morning route.
        $mk = fn ($name, $mobile, $boy) => $this->postJson('/api/customers', ['name' => $name, 'mobile' => $mobile, 'route_morning' => true, 'delivery_user_id' => $boy])
            ->assertCreated()->json('data.id');
        $this->c = ['ravi' => $mk('Ravi Customer', '9811111111', $this->ravi), 'amit' => $mk('Amit Customer', '9822222222', $this->amit), 'free' => $mk('Free Customer', '9833333333', null)];
    }

    private function addBoy(string $name, string $mobile): int
    {
        return $this->postJson('/api/staff', ['name' => $name, 'mobile' => $mobile, 'password' => 'boy12345'])->assertCreated()->json('data.id');
    }

    private function as(int|User $user): void
    {
        Sanctum::actingAs($user instanceof User ? $user : User::findOrFail($user));
        $this->app->forgetScopedInstances();
    }

    private function give(int $customer, int $qty = 2, int $paid = 60)
    {
        return $this->postJson('/api/jar-transactions', [
            'customer_id' => $customer, 'transaction_date' => now()->toDateString(), 'transaction_type' => 'given',
            'jar_quantity' => $qty, 'rate' => 30, 'payment_type' => $paid > 0 ? 'cash' : 'udhari', 'paid_amount' => $paid,
        ]);
    }

    public function test_the_feature_is_off_until_the_super_admin_switches_it_on(): void
    {
        $this->owner->company->update(['delivery_enabled' => false]);
        $this->as($this->owner);
        $this->postJson('/api/staff', ['name' => 'X', 'mobile' => '9876500009', 'password' => 'boy12345'])->assertNotFound();
        $this->getJson('/api/settings')->assertJsonPath('features.delivery', false);
    }

    public function test_owner_adds_a_delivery_boy_who_logs_in_with_the_mobile_number(): void
    {
        $this->postJson('/api/staff', ['name' => 'Dup', 'mobile' => '9876500001', 'password' => 'boy12345'])->assertUnprocessable(); // mobile in use
        $this->postJson('/api/staff', ['name' => 'Short', 'mobile' => '9876500007', 'password' => '123'])->assertUnprocessable();

        $this->app['auth']->forgetGuards();
        $this->postJson('/api/login', ['login' => '9876500001', 'password' => 'boy12345'])->assertOk()
            ->assertJsonPath('user.role', 'delivery')->assertJsonPath('user.name', 'Ravi');

        $this->as($this->owner);
        $list = $this->getJson('/api/staff')->assertOk()->json('data');
        $this->assertCount(2, $list);
        $this->assertSame([1, 1], array_column($list, 'customers')); // one customer each
    }

    public function test_a_delivery_boy_only_reaches_the_delivery_endpoints(): void
    {
        $this->as($this->ravi);

        foreach (['/api/dashboard', '/api/reports/daily', '/api/payments', '/api/jar-transactions', '/api/expenses', '/api/bookings', '/api/staff', '/api/jars', '/api/notifications'] as $url) {
            $this->getJson($url)->assertForbidden()->assertJsonPath('code', 'role_forbidden');
        }
        $this->postJson('/api/customers', ['name' => 'New', 'mobile' => '9899999999'])->assertForbidden();
        $this->putJson('/api/settings', ['default_rate' => 99])->assertForbidden();
        $this->postJson('/api/staff', ['name' => 'Evil', 'mobile' => '9876500055', 'password' => 'boy12345'])->assertForbidden();
        $this->deleteJson("/api/customers/{$this->c['ravi']}")->assertForbidden();

        $this->getJson('/api/settings')->assertOk();
        $this->getJson('/api/customers')->assertOk();
        $this->getJson('/api/jars/summary')->assertOk();
        $this->getJson('/api/delivery/summary')->assertOk();
    }

    public function test_a_delivery_boy_serves_his_customers_and_the_unassigned_ones_only(): void
    {
        $this->as($this->ravi);

        $names = array_column($this->getJson('/api/customers')->assertOk()->json('data'), 'name');
        sort($names);
        $this->assertSame(['Free Customer', 'Ravi Customer'], $names);

        $this->getJson("/api/customers/{$this->c['ravi']}")->assertOk();
        $this->getJson("/api/customers/{$this->c['amit']}")->assertNotFound();

        $this->give($this->c['ravi'])->assertCreated();
        $this->give($this->c['free'])->assertCreated();
        $this->give($this->c['amit'])->assertNotFound();
        $this->postJson('/api/payments', ['customer_id' => $this->c['amit'], 'payment_date' => now()->toDateString(), 'amount' => 10, 'payment_mode' => 'cash'])->assertNotFound();
    }

    public function test_the_route_shows_only_his_customers_and_he_cannot_touch_anothers_stop(): void
    {
        $this->as($this->ravi);
        // He opens the route first: it is saved for everyone, but he sees only his own stops.
        $stops = $this->postJson('/api/routes/morning/start')->assertOk()->json('stops');
        $this->assertEqualsCanonicalizing([$this->c['ravi'], $this->c['free']], array_column($stops, 'customer_id'));

        $this->as($this->owner);
        $all = $this->getJson('/api/routes/morning')->assertOk()->json('stops');
        $this->assertCount(3, $all);
        $amitStop = collect($all)->firstWhere('customer_id', $this->c['amit'])['id'];

        $this->as($this->ravi);
        $this->patchJson("/api/route-stops/{$amitStop}", ['status' => 'skipped', 'skip_reason' => 'other'])->assertNotFound();
        $this->postJson('/api/routes/morning/stops', ['customer_id' => $this->c['amit']])->assertNotFound();
        $this->postJson('/api/routes/morning/order', ['ids' => [1]])->assertForbidden();
    }

    public function test_his_day_summary_and_the_owner_sees_it_too(): void
    {
        $this->as($this->ravi);
        $this->give($this->c['ravi'], 2, 60)->assertCreated();                         // ₹60 cash at the door
        $this->give($this->c['free'], 1, 0)->assertCreated();                          // 1 jar on udhari
        $this->postJson('/api/payments', ['customer_id' => $this->c['free'], 'payment_date' => now()->toDateString(), 'amount' => 10, 'payment_mode' => 'upi'])->assertCreated();

        $s = $this->getJson('/api/delivery/summary')->assertOk()->json();
        $this->assertSame(3, $s['jars_given']);
        $this->assertSame(2, $s['customers_served']);
        $this->assertEquals(60, $s['cash']);
        $this->assertEquals(10, $s['upi']);
        $this->assertEquals(30, $s['udhari']);
        $this->assertEquals(70, $s['collected']);

        // Amit did nothing: his day is empty and does not include Ravi's work.
        $this->as($this->amit);
        $this->assertSame(0, $this->getJson('/api/delivery/summary')->json('jars_given'));

        $this->as($this->owner);
        $row = collect($this->getJson('/api/staff')->assertOk()->json('data'))->firstWhere('id', $this->ravi);
        $this->assertSame(3, $row['today']['jars_given']);
        $this->getJson("/api/staff/{$this->ravi}/summary")->assertOk()->assertJsonPath('summary.cash', 60);
    }

    public function test_switching_a_delivery_boy_off_ends_his_login(): void
    {
        $this->app['auth']->forgetGuards();
        $token = $this->postJson('/api/login', ['login' => '9876500001', 'password' => 'boy12345'])->json('token');

        $this->as($this->owner);
        $this->putJson("/api/staff/{$this->ravi}", ['is_active' => false])->assertOk()->assertJsonPath('data.is_active', false);

        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/delivery/summary')->assertUnauthorized(); // his phone is logged out
        $this->postJson('/api/login', ['login' => '9876500001', 'password' => 'boy12345'])->assertUnprocessable(); // and cannot log in again

        $this->as($this->owner);
        $this->putJson("/api/staff/{$this->ravi}", ['is_active' => true])->assertOk();
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/login', ['login' => '9876500001', 'password' => 'boy12345'])->assertOk();
    }

    public function test_when_the_super_admin_switches_the_feature_off_delivery_logins_stop(): void
    {
        $this->owner->company->update(['delivery_enabled' => false]);
        $this->as($this->ravi);
        $this->getJson('/api/customers')->assertForbidden()->assertJsonPath('code', 'delivery_off');
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/login', ['login' => '9876500001', 'password' => 'boy12345'])->assertUnprocessable();
    }

    public function test_the_owner_assigns_and_unassigns_customers_and_only_to_a_real_delivery_boy(): void
    {
        $this->as($this->owner);
        $id = $this->c['free'];
        $put = fn ($v) => $this->putJson("/api/customers/{$id}", ['name' => 'Free Customer', 'mobile' => '9833333333', 'delivery_user_id' => $v]);

        $put($this->amit)->assertOk()->assertJsonPath('data.delivery_user_id', $this->amit);
        $put(null)->assertOk()->assertJsonPath('data.delivery_user_id', null);          // back to "anyone"
        $put($this->owner->id)->assertUnprocessable();                                   // the owner is not a delivery boy

        $this->owner->company->update(['delivery_enabled' => false]);
        $this->as($this->owner);
        $put($this->amit)->assertOk()->assertJsonPath('data.delivery_user_id', null);   // ignored while the feature is off
    }

    public function test_another_shops_owner_cannot_see_or_change_these_delivery_boys(): void
    {
        $other = User::factory()->create();
        $other->company->update(['delivery_enabled' => true]);
        $this->as($other);
        $this->assertSame([], $this->getJson('/api/staff')->assertOk()->json('data'));
        $this->putJson("/api/staff/{$this->ravi}", ['name' => 'Hacked'])->assertNotFound();
        $this->getJson("/api/staff/{$this->ravi}/summary")->assertNotFound();
    }
}
