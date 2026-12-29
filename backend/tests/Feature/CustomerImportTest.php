<?php

namespace Tests\Feature;

use App\Models\AdminAuditLog;
use App\Models\Customer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** The super admin imports a shop's customers from its old software, without changing any value. */
class CustomerImportTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create();
        $this->owner->company->update(['bottles_enabled' => true]);
        $this->admin = User::factory()->superAdmin()->create();
        $this->as($this->admin);
    }

    private function as(User $u): void
    {
        Sanctum::actingAs($u);
        $this->app->forgetScopedInstances();
    }

    private function send(array $rows, string $path = '', array $extra = [])
    {
        $rows = array_map(fn ($r) => array_combine(['name', 'mobile', 'balance', 'items'], $r), $rows);

        return $this->postJson("/api/admin/companies/{$this->owner->company_id}/customers/import{$path}", ['rows' => $rows] + $extra);
    }

    private function customer(string $name): Customer
    {
        return Customer::withoutGlobalScope('company')->where('name', $name)->sole();
    }

    public function test_values_arrive_exactly_and_only_the_sign_convention_flips(): void
    {
        $this->send([
            ['Owes', '98340 12450', '-1100', 'Jar: 1'],
            ['Advance', '9137491987', '1200', 'Jar: 30'],
            ['Settled', '8329345949', '0', 'Jar: 0, Pet Bottol: 2'],
            ['Only bottle', '8080063834', '-27325.5', 'Pet Bottol: 1'],
        ], '', ['add_stock' => true])->assertCreated()->assertJsonPath('summary.ready', 4);

        $owes = $this->customer('Owes');
        $this->assertSame('9834012450', $owes->mobile);
        $this->assertSame([1100.0, 1, 0], [$owes->opening_balance, $owes->opening_jars, $owes->opening_bottles]);
        $this->assertSame([-1200.0, 30], [$this->customer('Advance')->opening_balance, $this->customer('Advance')->opening_jars]);
        $this->assertSame([0.0, 0, 2, true, true], array_values($this->customer('Settled')->only('opening_balance', 'opening_jars', 'opening_bottles', 'takes_jar', 'takes_bottle')));
        $this->assertSame([27325.5, false, true], array_values($this->customer('Only bottle')->only('opening_balance', 'takes_jar', 'takes_bottle')));
        $this->assertSame(1, AdminAuditLog::where('action', 'company.customers_imported')->count());

        // The owner sees the same money and jars, and the stock covers what customers hold.
        $this->as($this->owner);
        $list = collect($this->getJson('/api/customers')->json('data'))->keyBy('name');
        $this->assertEquals(1100, $list['Owes']['pending_amount']);
        $this->assertEquals(-1200, $list['Advance']['pending_amount']);
        $this->assertSame(30, $list['Advance']['current_jars']);
        $this->assertSame(0, $this->getJson('/api/jars/summary')->json('by_product.jar.available_jars'));

        // A customer with an imported advance can still be edited, but nobody can type a new negative balance.
        $adv = $list['Advance'];
        $this->putJson("/api/customers/{$adv['id']}", ['name' => 'Advance', 'mobile' => $adv['mobile'], 'address' => 'Karad', 'opening_balance' => -1200, 'opening_jars' => 30])->assertOk();
        $this->putJson("/api/customers/{$list['Owes']['id']}", ['name' => 'Owes', 'mobile' => '9834012450', 'opening_balance' => -5])->assertUnprocessable();
    }

    public function test_preview_saves_nothing_and_reports_every_odd_row(): void
    {
        $r = $this->send([
            ['Good', '9137491987', '-20', 'Jar: 1'],
            ['Odd number', 'NO_1', '-5', 'Jar: 1'],
            ['Shares', '9137491987', '0', 'Jar: 1'],
            ['Minus bottle', '8600658843', '-90', 'Jar: 1, Pet Bottol: -1'],
            ['Unknown', '8600658844', '0', 'Dispenser: 1'],
            ['Bad money', '8600658845', 'abc', 'Jar: 1'],
            ['', '8600658846', '0', 'Jar: 1'],
        ], '/preview')->assertOk()->json();

        $this->assertSame(['ready', 'ready', 'ready', 'error', 'error', 'error', 'error'], array_column($r['rows'], 'status'));
        $this->assertSame([['shared_mobile'], ['odd_mobile'], ['shared_mobile'], ['negative_items'], ['unknown_item'], ['bad_balance'], ['no_name']], array_column($r['rows'], 'issues'));
        $this->assertSame('NO_1', $r['rows'][1]['data']['mobile']);
        $this->assertSame(3, $r['stock']['jar']['short']);
        $this->assertSame(0, Customer::withoutGlobalScope('company')->count());
    }

    public function test_importing_the_same_file_again_adds_nobody_twice(): void
    {
        $rows = [['A', '9137491987', '-20', 'Jar: 1'], ['B', '9137491987', '0', 'Jar: 0']];
        $this->send($rows, '', ['add_stock' => true])->assertCreated();
        $this->send($rows, '', ['add_stock' => true])->assertUnprocessable();
        $this->send([...$rows, ['C', '9137491988', '0', 'Jar: 0']])->assertCreated()->assertJsonPath('summary.exists', 2)->assertJsonPath('summary.ready', 1);
        $this->assertSame(3, Customer::withoutGlobalScope('company')->count());
    }

    public function test_it_stops_when_stock_or_bottles_are_not_ready(): void
    {
        $this->send([['A', '9137491987', '0', 'Jar: 2']])->assertUnprocessable();                     // stock missing, not allowed to add
        $this->owner->company->update(['bottles_enabled' => false]);
        $this->app->forgetScopedInstances();
        $this->send([['A', '9137491987', '0', 'Pet Bottol: 1']], '', ['add_stock' => true])->assertUnprocessable();
        $this->assertSame(0, Customer::withoutGlobalScope('company')->count());
    }

    public function test_only_the_super_admin_can_import(): void
    {
        $this->as($this->owner);
        $this->send([['A', '9137491987', '0', 'Jar: 0']], '/preview')->assertForbidden();
        $this->send([['A', '9137491987', '0', 'Jar: 0']])->assertForbidden();
    }
}
