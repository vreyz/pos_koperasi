<?php

namespace Tests\Feature\Members;

use App\Models\Customer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class MemberManagementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([
            'customers-access',
            'customers-create',
            'customers-edit',
            'transactions-access',
        ] as $permission) {
            Permission::firstOrCreate([
                'name' => $permission,
                'guard_name' => 'web',
            ]);
        }
    }

    public function test_member_index_can_filter_by_member_code_and_status(): void
    {
        $user = $this->createUserWithPermissions(['customers-access']);

        $activeMember = Customer::create([
            'name' => 'Member Aktif',
            'no_telp' => '62811001',
            'address' => 'Jl. Aktif',
            'is_loyalty_member' => true,
            'member_code' => 'MEM-1001',
            'loyalty_tier' => Customer::MEMBER_ANGGOTA,
            'loyalty_points' => 25,
            'loyalty_total_spent' => 150000,
            'loyalty_transaction_count' => 3,
            'loyalty_member_since' => now()->subMonths(3),
        ]);

        Customer::create([
            'name' => 'Mantan Member',
            'no_telp' => '62811002',
            'address' => 'Jl. Nonaktif',
            'is_loyalty_member' => false,
            'member_code' => 'MEM-1002',
            'loyalty_tier' => Customer::MEMBER_UMUM,
            'loyalty_points' => 10,
            'loyalty_member_since' => now()->subMonths(2),
        ]);

        $this->actingAs($user)
            ->get(route('members.index', ['search' => 'MEM-1001', 'status' => 'active']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard/Members/Index')
                ->where('filters.search', 'MEM-1001')
                ->where('filters.status', 'active')
                ->where('members.data.0.id', $activeMember->id)
                ->count('members.data', 1));
    }

    public function test_member_store_creates_active_member_with_generated_code(): void
    {
        $user = $this->createUserWithPermissions(['customers-create']);
        $this->seedRegionHierarchy();

        $response = $this->actingAs($user)->post(route('members.store'), [
            'name' => 'Member Baru',
            'no_telp' => '62812001',
            'address' => 'Jl. Member Baru',
            'is_loyalty_member' => true,
            'loyalty_tier' => Customer::MEMBER_ANGGOTA,
            'province_id' => '11',
            'regency_id' => '11.01',
            'district_id' => '11.01.01',
            'village_id' => '11.01.01.1001',
        ]);

        $customer = Customer::query()->latest('id')->first();

        $response->assertRedirect(route('members.index'));
        $this->assertNotNull($customer);
        $this->assertTrue($customer->is_loyalty_member);
        $this->assertSame(Customer::MEMBER_ANGGOTA, $customer->loyalty_tier);
        $this->assertNotNull($customer->member_code);
        $this->assertSame('11', $customer->province_id);
    }

    public function test_pos_ajax_customer_registration_can_create_member(): void
    {
        $user = $this->createUserWithPermissions(['customers-create']);

        $response = $this->actingAs($user)->postJson(route('customers.storeAjax'), [
            'name' => 'POS Member',
            'no_telp' => '62813001',
            'address' => 'Jl. POS Member',
            'is_loyalty_member' => true,
            'loyalty_tier' => Customer::MEMBER_ANGGOTA,
        ]);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('customer.is_loyalty_member', true)
            ->assertJsonPath('customer.loyalty_tier', Customer::MEMBER_ANGGOTA);

        $this->assertDatabaseHas('customers', [
            'name' => 'POS Member',
            'is_loyalty_member' => true,
            'loyalty_tier' => Customer::MEMBER_ANGGOTA,
        ]);
    }

    public function test_customer_can_be_upgraded_and_member_deactivation_preserves_history(): void
    {
        $user = $this->createUserWithPermissions(['customers-edit']);
        $this->seedRegionHierarchy();

        $customer = Customer::create([
            'name' => 'Calon Member',
            'no_telp' => '62814001',
            'address' => 'Jl. Calon',
            'province_id' => '11',
            'province_name' => 'Aceh',
            'regency_id' => '11.01',
            'regency_name' => 'Kabupaten Test',
            'district_id' => '11.01.01',
            'district_name' => 'Kecamatan Test',
            'village_id' => '11.01.01.1001',
            'village_name' => 'Kelurahan Test',
        ]);

        $upgradeResponse = $this->actingAs($user)->postJson(
            route('customers.upgrade-member', $customer),
            ['loyalty_tier' => Customer::MEMBER_ANGGOTA]
        );

        $customer->refresh();

        $upgradeResponse->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('customer.is_loyalty_member', true);
        $this->assertNotNull($customer->member_code);
        $this->assertSame(Customer::MEMBER_ANGGOTA, $customer->loyalty_tier);

        $memberCode = $customer->member_code;
        $memberSince = $customer->loyalty_member_since;

        $this->actingAs($user)->put(route('members.update', $customer), [
            'name' => $customer->name,
            'no_telp' => (string) $customer->no_telp,
            'address' => $customer->address,
            'loyalty_tier' => Customer::MEMBER_UMUM,
            'province_id' => $customer->province_id,
            'regency_id' => $customer->regency_id,
            'district_id' => $customer->district_id,
            'village_id' => $customer->village_id,
        ])->assertRedirect(route('members.show', $customer));

        $customer->refresh();

        $this->assertFalse($customer->is_loyalty_member);
        $this->assertSame($memberCode, $customer->member_code);
        $this->assertTrue($customer->loyalty_member_since?->equalTo($memberSince));
    }

    public function test_member_type_follows_employee_data_and_membership(): void
    {
        $umum = Customer::create(['name' => 'Pembeli', 'no_telp' => '1', 'address' => '-']);
        $pegawai = Customer::create(['name' => 'Pegawai', 'no_telp' => '2', 'address' => '-', 'employee_type' => 'PNS']);
        $anggota = Customer::create(['name' => 'Anggota', 'no_telp' => '3', 'address' => '-', 'employee_type' => 'PNS', 'is_loyalty_member' => true]);

        $this->assertSame(['umum', 'pegawai', 'anggota'], [$umum->loyalty_tier, $pegawai->loyalty_tier, $anggota->loyalty_tier]);

        $pegawai->update(['is_loyalty_member' => true]);
        $this->assertSame('anggota', $pegawai->loyalty_tier);
        $anggota->update(['loyalty_tier' => 'pegawai']);
        $this->assertFalse($anggota->fresh()->is_loyalty_member);
        $umum->update(['employee_type' => 'PPNPN']);
        $this->assertSame('pegawai', $umum->fresh()->loyalty_tier);
    }

    public function test_member_index_lists_non_member_employees_when_filtered(): void
    {
        $user = $this->createUserWithPermissions(['customers-access']);
        $pegawai = Customer::create(['name' => 'Pegawai', 'no_telp' => '2', 'address' => '-', 'employee_type' => 'PNS']);
        Customer::create(['name' => 'Anggota', 'no_telp' => '3', 'address' => '-', 'is_loyalty_member' => true]);

        $this->actingAs($user)
            ->get(route('members.index', ['tier' => 'pegawai']))
            ->assertInertia(fn (Assert $page) => $page->count('members.data', 1)->where('members.data.0.id', $pegawai->id));
    }

    public function test_old_tier_names_are_rejected(): void
    {
        $user = $this->createUserWithPermissions(['customers-create']);

        $this->actingAs($user)->postJson(route('customers.storeAjax'), [
            'name' => 'X', 'no_telp' => '9', 'address' => '-', 'loyalty_tier' => 'gold',
        ])->assertJsonValidationErrors('loyalty_tier');
    }

    private function createUserWithPermissions(array $permissions): User
    {
        $user = User::factory()->create();
        $user->givePermissionTo($permissions);

        return $user;
    }

    private function seedRegionHierarchy(): void
    {
        if (! Schema::hasTable('provinces')) {
            Schema::create('provinces', function ($table) {
                $table->id();
                $table->string('code')->unique();
                $table->string('name');
            });
        }

        if (! Schema::hasTable('cities')) {
            Schema::create('cities', function ($table) {
                $table->id();
                $table->string('code')->unique();
                $table->string('name');
                $table->string('province_code')->nullable();
            });
        }

        if (! Schema::hasTable('districts')) {
            Schema::create('districts', function ($table) {
                $table->id();
                $table->string('code')->unique();
                $table->string('name');
                $table->string('city_code')->nullable();
            });
        }

        if (! Schema::hasTable('villages')) {
            Schema::create('villages', function ($table) {
                $table->id();
                $table->string('code')->unique();
                $table->string('name');
                $table->string('district_code')->nullable();
            });
        }

        DB::table('provinces')->insert([
            'code' => '11',
            'name' => 'Aceh',
        ]);

        DB::table('cities')->insert([
            'code' => '11.01',
            'name' => 'Kabupaten Test',
            'province_code' => '11',
        ]);

        DB::table('districts')->insert([
            'code' => '11.01.01',
            'name' => 'Kecamatan Test',
            'city_code' => '11.01',
        ]);

        DB::table('villages')->insert([
            'code' => '11.01.01.1001',
            'name' => 'Kelurahan Test',
            'district_code' => '11.01.01',
        ]);
    }
}
