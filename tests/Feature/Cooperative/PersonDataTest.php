<?php

namespace Tests\Feature\Cooperative;

use App\Models\Customer;
use App\Models\User;
use App\Services\Cooperative\EmployeeImportService;
use App\Services\Cooperative\SpreadsheetReader;
use App\Support\Phone;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Data orang sama dari menu Pelanggan maupun Pegawai: isian, unduhan, dan unggahannya. */
class PersonDataTest extends TestCase
{
    use RefreshDatabase;
    use WritesSpreadsheets;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    }

    private function user(): User
    {
        $user = User::factory()->create();
        $user->givePermissionTo(['customers-access', 'customers-create', 'customers-edit', 'customers-export', 'customers-import', 'employees-access', 'employees-create', 'employees-edit']);

        return $user;
    }

    public function test_phone_is_normalised_and_zero_means_empty(): void
    {
        $this->assertSame('6281234567890', Phone::normalize('0812-3456-7890'));
        $this->assertSame('6281234567890', Phone::normalize('+62 812 3456 7890'));
        $this->assertSame('6281234567890', Phone::normalize(81234567890));
        $this->assertNull(Phone::normalize('0'));
        $this->assertSame('081234567890', Phone::local('6281234567890'));
        $this->assertNull(Phone::whatsapp('0812'));

        $customer = Customer::create(['name' => 'A', 'no_telp' => 0, 'address' => '']);
        $this->assertNull($customer->fresh()->no_telp);
        $this->assertDatabaseHas('customers', ['id' => $customer->id, 'no_telp' => 0]);
    }

    public function test_same_fields_can_be_filled_from_both_menus(): void
    {
        $user = $this->user();
        $data = ['name' => 'Contoh Satu', 'no_telp' => '0812 0000 0001', 'nip' => '199001012015031001', 'employee_type' => 'PNS', 'employment_status' => '', 'work_unit' => 'UMUM',
            'position' => 'Pelaksana', 'rank' => 'Penata', 'grade' => 'III.c', 'active_from' => '2020-01-01', 'active_until' => '', 'address' => '', 'loyalty_tier' => 'anggota', 'aliases' => 'CONTOH S'];

        $this->actingAs($user)->post(route('customers.store'), $data)->assertSessionHasNoErrors();
        $this->actingAs($user)->post(route('employees.store'), ['name' => 'Contoh Dua', 'no_telp' => '081200000002', 'nip' => '199001012015031002', 'aliases' => 'CONTOH D'] + $data)->assertSessionHasNoErrors();

        foreach (['Contoh Satu' => '6281200000001', 'Contoh Dua' => '6281200000002'] as $name => $phone) {
            $person = Customer::where('name', $name)->firstOrFail();
            $this->assertSame([$phone, 'PNS', 'AKTIF', 'UMUM', 'anggota', true], [$person->no_telp, $person->employee_type, $person->employment_status, $person->work_unit, $person->loyalty_tier, $person->is_loyalty_member]);
            $this->assertNotNull($person->member_code);
            $this->assertCount(1, $person->aliases);
        }

        // Nama saja sudah cukup; dua orang boleh sama-sama tanpa nomor.
        $this->actingAs($user)->post(route('customers.store'), ['name' => 'Tanpa Nomor 1', 'no_telp' => '', 'loyalty_tier' => 'umum'])->assertSessionHasNoErrors();
        $this->actingAs($user)->post(route('customers.store'), ['name' => 'Tanpa Nomor 2', 'no_telp' => '', 'loyalty_tier' => 'umum'])->assertSessionHasNoErrors();
        $this->actingAs($user)->post(route('customers.store'), ['name' => 'Nomor Dobel', 'no_telp' => '+62812 0000 0001'])->assertSessionHasErrors('no_telp');

        // Ubah sebagian tidak menghapus data kepegawaian.
        $one = Customer::where('name', 'Contoh Satu')->first();
        $this->actingAs($user)->put(route('customers.update', $one), ['name' => 'Contoh Satu', 'address' => 'Jl. Baru'])->assertSessionHasNoErrors();
        $one->refresh();
        $this->assertSame(['Jl. Baru', 'PNS', 'AKTIF', '199001012015031001', '6281200000001'], [$one->address, $one->employee_type, $one->employment_status, $one->nip, $one->no_telp]);
    }

    public function test_customer_list_download_follows_filter_and_can_be_uploaded_again_after_confirmation(): void
    {
        $user = $this->user();
        $member = Customer::create(['name' => 'Contoh Anggota', 'nip' => '199001012015031001', 'employee_type' => 'PNS', 'employment_status' => 'AKTIF', 'loyalty_tier' => 'anggota', 'is_loyalty_member' => true, 'no_telp' => 0, 'address' => '']);
        $guest = Customer::create(['name' => '=1+1', 'loyalty_tier' => 'umum', 'no_telp' => 0, 'address' => '']);

        $response = $this->actingAs($user)->get(route('customers.export', ['tier' => 'umum']));
        $rows = array_values(app(SpreadsheetReader::class)->readSheet($response->baseResponse->getFile()->getPathname(), null));
        $this->assertCount(2, $rows);
        $this->assertSame(EmployeeImportService::HEADINGS, $rows[0]);
        $this->assertSame('=1+1', $rows[1][1], 'nama berawalan = tetap teks, bukan rumus');

        $row = fn ($id, $name, $tier, $phone) => [$id, $name, '', $tier, '', $phone, '', '', '', '', '', '', '', '', '', '', '', '', '', ''];
        $path = $this->xlsx([EmployeeImportService::HEADINGS,
            $row($member->id, 'Contoh Anggota', 'Anggota Koperasi', '081200000001'),
            $row($guest->id, 'Tamu Lama', 'Pegawai Non Anggota', ''),
            $row('', 'Tamu Baru', 'Non Member (Umum)', '081200000003'),
            $row('', 'Salah Kategori', 'Gold', ''),
        ]);
        $location = $this->actingAs($user)->post(route('customers.import.preview'), ['file' => $this->upload($path)])->headers->get('Location');
        parse_str(parse_url($location, PHP_URL_QUERY), $query);
        $this->actingAs($user)->get($location)->assertInertia(fn (Assert $page) => $page
            ->where('base', 'customers')->where('preview.rows.0.status', 'changed')->where('preview.rows.0.diff.no_telp.new', '081200000001')
            ->where('preview.rows.1.status', 'suspect')->where('preview.rows.2.status', 'new')->etc());
        $this->assertSame(2, Customer::count(), 'belum ada yang tersimpan sebelum dikonfirmasi');

        $this->actingAs($user)->post(route('customers.import.commit'), ['token' => $query['token'], 'actions' => [3 => "update:{$guest->id}"]])->assertRedirect(route('customers.index'));
        $this->assertSame('6281200000001', $member->fresh()->no_telp);
        $this->assertSame('PNS', $member->fresh()->employee_type, 'sel kosong tidak menghapus data');
        $this->assertSame(['Tamu Lama', 'pegawai'], [$guest->fresh()->name, $guest->fresh()->loyalty_tier]);
        $new = Customer::where('name', 'Tamu Baru')->firstOrFail();
        $this->assertSame([null, null, 'umum'], [$new->employee_type, $new->employment_status, $new->loyalty_tier]);
    }

    public function test_two_people_with_the_same_name_are_never_guessed(): void
    {
        $a = Customer::create(['name' => 'Nama Kembar', 'no_telp' => 0, 'address' => '']);
        $b = Customer::create(['name' => 'Nama Kembar', 'no_telp' => 0, 'address' => '']);
        $service = app(EmployeeImportService::class);
        $rows = array_values($service->classify($service->parse($this->xlsx([['ID', 'Nama', 'Alamat'], ['', 'Nama Kembar', 'Jl. A'], [$b->id, 'Nama Kembar', 'Jl. B']]), true), true));
        $this->assertSame(['suspect', 'skip', [$a->id, $b->id]], [$rows[0]['status'], $rows[0]['default_action'], array_column($rows[0]['candidates'], 'id')]);
        $this->assertSame(['changed', [$b->id]], [$rows[1]['status'], array_column($rows[1]['candidates'], 'id')]);
    }

    public function test_upload_needs_permission(): void
    {
        $user = User::factory()->create();
        $user->givePermissionTo('customers-access');
        $this->actingAs($user)->get(route('customers.import'))->assertForbidden();
        $this->actingAs($user)->get(route('customers.export'))->assertForbidden();
    }
}
