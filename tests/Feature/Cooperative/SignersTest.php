<?php

namespace Tests\Feature\Cooperative;

use App\Models\BoardDecree;
use App\Models\Consignor;
use App\Models\Customer;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Penanda tangan dokumen: pengurus (SK) + kasir. */
class SignersTest extends TestCase
{
    use RefreshDatabase;

    public function test_cashier_and_board_can_sign_every_document(): void
    {
        $this->travelTo('2027-01-15 10:00:00');
        $this->seed([PermissionSeeder::class, RoleSeeder::class, UserSeeder::class]);
        User::whereHas('roles', fn ($q) => $q->where('name', 'cashier'))->get()->each->syncRoles([]);
        $admin = User::where('email', 'arya@gmail.com')->first();
        $admin->markEmailAsVerified();
        $admin->syncRoles(['super-admin']);
        $cashier = User::factory()->create(['name' => 'Kasirina']);
        $cashier->assignRole('cashier');
        $person = fn ($name) => Customer::create(['name' => $name, 'no_telp' => (string) random_int(1000000, 9999999), 'address' => '-']);
        $person('Kasirina Contoh Lengkap');
        $person('Bukan Kasirinawati'); // mirip, bukan kata yang sama
        $decree = BoardDecree::create(['number' => 'SK-1', 'decree_date' => '2027-01-01', 'effective_from' => '2027-01-01']);
        $decree->members()->create(['customer_id' => $person('Ketua Contoh')->id, 'position' => 'Ketua']);
        $expected = [['name' => 'Ketua Contoh', 'position' => 'Ketua'], ['name' => 'Kasirina Contoh Lengkap', 'position' => 'Kasir']];

        $this->actingAs($admin);
        $order = PurchaseOrder::create(['supplier_id' => Supplier::create(['name' => 'Pemasok Uji'])->id, 'document_number' => 'PO-001/UJI1/KSR/I/27', 'status' => 'draft', 'created_by' => $cashier->id]);
        $this->get(route('purchase-orders.print', $order))->assertOk()
            ->assertInertia(fn ($p) => $p->component('Dashboard/PurchaseOrders/Print')->where('signers', $expected)->where('defaultSigner', 'Kasirina Contoh Lengkap')->where('date', '2027-01-15'));
        $this->get(route('consignments.show', Consignor::create(['name' => 'Penitip Uji'])))->assertInertia(fn ($p) => $p->where('signers', $expected));
        $this->get(route('accounting.kantin'))->assertInertia(fn ($p) => $p->where('signers', $expected));

        $c = Customer::where('name', 'Ketua Contoh')->first();
        $f = \App\Models\Financing::create(['type' => 'dana', 'customer_id' => $c->id, 'status' => 'pengajuan', 'principal' => 1000000, 'tenor' => 10, 'installment' => 100000, 'margin_amount' => 0, 'admin_fee' => 0]);
        $this->get(route('financing.show', $f))->assertInertia(fn ($p) => $p->where('signers.suggestions', [$expected[0]])); // kasir tidak memutuskan pembiayaan

        // Pembuat PO yang bukan pengurus/kasir tidak otomatis menjadi penanda tangan.
        $order->update(['created_by' => $admin->id]);
        $this->get(route('purchase-orders.print', $order))->assertInertia(fn ($p) => $p->where('defaultSigner', null));
    }
}
