<?php

namespace Tests\Feature\Reports;

use App\Models\Category;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Cooperative\SpreadsheetReader;
use App\Services\ListExport;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ListDownloadTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    }

    private function admin(): User
    {
        $user = User::factory()->create();
        $user->assignRole('super-admin');

        return $user;
    }

    private function rows($response): array
    {
        return array_values(app(SpreadsheetReader::class)->readSheet($response->assertOk()->baseResponse->getFile()->getPathname(), null));
    }

    private function transaction(User $cashier, array $data = []): Transaction
    {
        static $n = 0;

        return Transaction::create($data + ['cashier_id' => $cashier->id, 'warehouse_id' => Warehouse::value('id'), 'invoice' => 'TRX-'.(++$n), 'cash' => 5000, 'change' => 0, 'discount' => 0, 'grand_total' => 5000, 'payment_method' => 'cash', 'payment_status' => 'paid']);
    }

    public function test_every_registered_list_can_be_downloaded(): void
    {
        $admin = $this->admin();
        $lists = (new \ReflectionClass(ListExport::class))->getConstant('LISTS');
        foreach ($lists as $route => [$file, $key, $columns]) {
            if ($route === 'stock-opnames.show') {
                continue;
            }
            $this->actingAs($admin)->get(route($route))->assertOk()->assertInertia(fn ($page) => $page->has($key === 'ledger.rows' ? 'ledger' : $key)->where('canDownloadList', true)->etc());
            $rows = $this->rows($this->actingAs($admin)->get(route($route, ['unduh' => 'xlsx'])));
            $this->assertSame(array_keys($columns), array_slice($rows[0], 0, count($columns)), $route);
        }
    }

    public function test_download_has_all_rows_for_the_filter_and_keeps_access_rules(): void
    {
        $admin = $this->admin();
        $cashier = User::factory()->create();
        $cashier->givePermissionTo('transactions-access');
        for ($i = 0; $i < 12; $i++) {
            $this->transaction($admin);
        }
        $this->transaction($cashier, ['invoice' => 'KHUSUS-1', 'payment_method' => 'potong_gaji', 'payment_status' => 'unpaid']);

        $this->assertCount(14, $this->rows($this->actingAs($admin)->get(route('transactions.history', ['unduh' => 'xlsx', 'page' => 2, 'per_page' => 5]))));
        $rows = $this->rows($this->actingAs($admin)->get(route('transactions.history', ['unduh' => 'xlsx', 'invoice' => 'KHUSUS'])));
        $this->assertCount(2, $rows);
        $this->assertSame(['KHUSUS-1', 'Potong gaji', 'Belum lunas'], [$rows[1][0], $rows[1][9], $rows[1][10]]);
        $this->assertCount(2, $this->rows($this->actingAs($cashier)->get(route('transactions.history', ['unduh' => 'xlsx']))), 'kasir hanya mengunduh transaksinya sendiri');
        $this->actingAs($cashier)->get(route('audit-logs.index', ['unduh' => 'xlsx']))->assertForbidden();
    }

    public function test_visible_table_is_written_as_excel(): void
    {
        $response = $this->actingAs($this->admin())->post(route('export.table'), ['name' => 'Daftar Contoh', 'tables' => [
            ['title' => 'Satu/Dua', 'headings' => ['Nama', 'NIP', 'Nilai'], 'rows' => [['=HYPERLINK("x")', '199001012015031001', 1500]]],
            ['title' => 'Satu/Dua', 'headings' => ['A'], 'rows' => [[1]]],
        ]]);
        $this->assertSame([['Nama', 'NIP', 'Nilai'], ['=HYPERLINK("x")', '199001012015031001', 1500]], $this->rows($response));
    }

    public function test_whatsapp_opens_the_customer_number_with_the_transaction(): void
    {
        $admin = $this->admin();
        $customer = Customer::create(['name' => 'Contoh Pembeli', 'no_telp' => '081200000001', 'address' => '']);
        $product = Product::create(['barcode' => '1', 'sku' => '1', 'title' => 'Teh & Roti', 'description' => '', 'image' => 'x.png', 'buy_price' => 1, 'sell_price' => 2500, 'stock' => 5,
            'category_id' => Category::create(['name' => 'U', 'description' => '', 'image' => 'x.png'])->id]);
        $transaction = $this->transaction($admin, ['customer_id' => $customer->id]);
        $transaction->details()->create(['product_id' => $product->id, 'qty' => 2, 'base_unit_price' => 2500, 'unit_price' => 2500, 'price' => 5000]);

        $location = $this->actingAs($admin)->get(route('transactions.whatsapp', $transaction))->assertRedirect()->headers->get('Location');
        $this->assertStringStartsWith('https://wa.me/6281200000001?text=', $location);
        $text = rawurldecode(explode('?text=', $location)[1]);
        foreach (['Contoh Pembeli', 'Teh & Roti — 2 x Rp2.500 = Rp5.000', 'Total: Rp5.000', 'Tunai (lunas)', 'token='.$transaction->access_token] as $part) {
            $this->assertStringContainsString($part, $text);
        }

        $other = User::factory()->create();
        $other->givePermissionTo('transactions-access');
        $this->actingAs($other)->get(route('transactions.whatsapp', $transaction))->assertNotFound();

        // Kasir melengkapi nomor yang kosong, tetapi tidak bisa mengganti nomor yang sudah ada.
        $empty = Customer::create(['name' => 'Tanpa Nomor', 'no_telp' => 0, 'address' => '']);
        $this->actingAs($other)->patch(route('customers.phone', $empty), ['no_telp' => '12'])->assertSessionHasErrors('no_telp');
        $this->actingAs($other)->patch(route('customers.phone', $empty), ['no_telp' => '0812 0000 0002'])->assertSessionHasNoErrors();
        $this->assertSame('6281200000002', $empty->fresh()->no_telp);
        $this->actingAs($other)->patch(route('customers.phone', $empty), ['no_telp' => '081200000009'])->assertForbidden();
    }
}
