<?php

namespace Tests\Feature\Authorization;

use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CooperativeRolesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    }

    private function user(string $role): User
    {
        return User::factory()->create()->assignRole($role);
    }

    /** Hak akses (salah satu cukup) yang diminta sebuah rute; null bila rute tidak memintanya. */
    private function permissionsFor(string $name): ?array
    {
        $rule = collect(Route::getRoutes()->getByName($name)->gatherMiddleware())
            ->first(fn ($m) => is_string($m) && str_starts_with($m, 'permission:'));

        return $rule ? explode('|', substr($rule, 11)) : null;
    }

    public function test_there_are_exactly_seven_roles(): void
    {
        $this->assertEqualsCanonicalizing(
            ['super-admin', 'Ketua', 'Kepala Unit Usaha', 'Bendahara', 'Petugas Pembiayaan', 'cashier', 'Pengawas'],
            Role::pluck('name')->all()
        );
        foreach (RoleSeeder::ROLES as $name => $patterns) {
            foreach ($patterns as $p) {
                $this->assertTrue(\DB::table('permissions')->where('name', 'like', $p)->exists(), "{$name}: {$p} tidak ada");
            }
        }
    }

    public function test_supervisor_can_open_reports_but_change_nothing(): void
    {
        $user = $this->user('Pengawas');

        foreach (Route::getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'dashboard') || in_array('GET', $route->methods(), true)) {
                continue;
            }
            $permissions = $this->permissionsFor($route->getName() ?? '') ?? [];
            // dua rute pembiayaan ini memeriksa hak tahapnya di controller
            if (in_array($route->getName(), ['financing.step', 'financing.advance', 'financing.reject'], true)) {
                continue;
            }
            $this->assertFalse($user->canAny($permissions), $route->uri().' bisa diubah Pengawas');
        }

        foreach (['dashboard', 'transactions.history', 'suppliers.index', 'payables.index', 'product-expiry.index', 'consignments.index', 'accounting.reports', 'accounting.kantin', 'audit-logs.index'] as $name) {
            $this->actingAs($user)->get(route($name))->assertOk();
        }
        $this->actingAs($user)->get(route('transactions.index'))->assertForbidden();
    }

    public function test_cashier_runs_the_store_but_not_financing_savings_or_accounting(): void
    {
        $user = $this->user('cashier');

        foreach (['payables.pay', 'product-expiry.store', 'product-expiry.dispose', 'consignments.moves.store', 'consignments.payments.pay', 'transactions.store',
            'purchase-orders.store', 'goods-receivings.store', 'supplier-returns.store', 'products.store', 'accounting.kantin.invoices.store', 'accounting.kantin.invoices.day', 'accounting.kantin.invoices.pay'] as $name) {
            $this->assertTrue($user->canAny($this->permissionsFor($name)), $name);
        }
        foreach (['settings.store.update', 'settings.target.update', 'accounting.ledger', 'financing.index', 'financing.show', 'financing.documents.show'] as $name) {
            $this->assertFalse($user->canAny($this->permissionsFor($name)), $name);
        }
        $this->actingAs($user)->get(route('product-expiry.index'))->assertOk();
        $this->actingAs($user)->get(route('consignments.index'))->assertOk();
        $this->actingAs($user)->get(route('settings.store'))->assertForbidden();
        $this->actingAs($user)->get(route('financing.index', 'dana'))->assertForbidden();
        $forbidden = $user->getAllPermissions()->pluck('name')->filter(fn ($p) => preg_match('/^(financing|savings|shu|deductions|employees|board|accounting|users|roles|permissions|settings)-/', $p));
        $this->assertSame([], $forbidden->values()->all());
        // Selain pembiayaan, semua wewenang Kepala Unit Usaha juga ada di Kasir.
        $unit = Role::findByName('Kepala Unit Usaha')->permissions->pluck('name');
        $this->assertEqualsCanonicalizing(['financing-access', 'financing-review'], $unit->diff($user->getAllPermissions()->pluck('name'))->values()->all());
    }

    public function test_duties_are_split_between_unit_head_treasurer_and_financing_officer(): void
    {
        $can = fn (string $role, string $name) => $this->user($role)->canAny($this->permissionsFor($name));

        $this->assertTrue($can('Kepala Unit Usaha', 'accounting.kantin.invoices.store'));
        $this->assertTrue($can('Kepala Unit Usaha', 'product-expiry.dispose'));
        $this->assertFalse($can('Kepala Unit Usaha', 'accounting.kantin.invoices.pay'));
        $this->assertFalse($can('Kepala Unit Usaha', 'accounting.ledger'));
        $this->assertTrue($can('Bendahara', 'accounting.kantin.invoices.pay'));
        $this->assertTrue($can('Bendahara', 'consignments.payments.pay'));
        $this->assertFalse($can('Bendahara', 'transactions.store'));

        // satu petugas boleh mencatat semua tahap persetujuan
        $officer = $this->user('Petugas Pembiayaan');
        foreach (['check', 'review', 'approve', 'disburse'] as $step) {
            $this->assertTrue($officer->can("financing-{$step}"));
        }
        $this->assertTrue($this->user('Ketua')->can('financing-approve'));
        $this->assertFalse($this->user('Pengawas')->can('financing-approve'));
    }
}
