<?php

namespace Tests\Feature\Documents;

use App\Models\Category;
use App\Models\GoodsReceiving;
use App\Models\Payable;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Models\SupplierReturn;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\CashierShiftService;
use App\Services\DocumentNumber;
use App\Services\Payments\PaymentGatewayManager;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Nomor penerimaan, retur pemasok, nota penjualan, dan SKU otomatis. */
class DocumentNumberTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Warehouse $toko;

    private Supplier $supplier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-01-15 10:00:00');
        $this->seed([PermissionSeeder::class, RoleSeeder::class, UserSeeder::class]);
        $this->admin = User::where('email', 'arya@gmail.com')->first();
        $this->admin->markEmailAsVerified();
        $this->actingAs($this->admin);
        $this->toko = Warehouse::create(['code' => 'TOKO', 'name' => 'Toko', 'type' => 'main', 'is_active' => true, 'sort_order' => 0]);
        $this->supplier = Supplier::create(['name' => 'Pemasok Uji', 'code' => 'IDGR']);
    }

    private function product(string $sku = '0486', int $stock = 10): Product
    {
        $cat = Category::firstOrCreate(['name' => 'Uji'], ['description' => '-', 'image' => '']);
        $p = Product::create(['title' => "Barang {$sku}", 'barcode' => $sku, 'sku' => $sku, 'category_id' => $cat->id, 'buy_price' => 5000, 'sell_price' => 10000, 'stock' => $stock, 'tax_rate' => 0]);
        $p->warehouses()->attach($this->toko->id, ['stock' => $stock]);

        return $p;
    }

    private function sell(Product $p): Transaction
    {
        if (! app(CashierShiftService::class)->getActiveShiftForUser($this->admin->id)) {
            app(CashierShiftService::class)->openShift($this->admin, $this->admin, 0, null, $this->toko->id);
        }
        $this->post(route('transactions.addToCart'), ['product_id' => $p->id, 'sell_price' => 10000, 'qty' => 1]);
        $this->post(route('transactions.store'), ['payment_method' => 'cash', 'cash' => 10000])->assertSessionHasNoErrors();

        return Transaction::latest('id')->first();
    }

    public function test_receipt_and_supplier_return_numbers(): void
    {
        $p = $this->product();
        $this->post(route('purchase-orders.store'), ['supplier_id' => $this->supplier->id, 'warehouse_id' => $this->toko->id, 'items' => [['product_id' => $p->id, 'qty_ordered' => 4, 'unit_price' => 5000]]]);
        $order = PurchaseOrder::sole();
        $this->post(route('purchase-orders.place', $order));
        foreach (['NOTA/77', 'NOTA-78'] as $nota) {
            $this->post(route('goods-receivings.store'), ['purchase_order_id' => $order->id, 'supplier_invoice' => $nota,
                'items' => [['purchase_order_item_id' => $order->items()->value('id'), 'qty_received' => 2]]])->assertSessionHas('success');
        }
        $this->assertSame(['GR-001/IDGR/I/27', 'GR-002/IDGR/I/27'], GoodsReceiving::orderBy('id')->pluck('document_number')->all());
        $this->assertStringContainsString('Nota NOTA/77 · Nota NOTA-78', Payable::sole()->note);
        $this->get(route('goods-receivings.index', ['search' => 'NOTA-78']))->assertInertia(fn ($page) => $page->has('receivings.data', 1)->where('receivings.data.0.supplier_invoice', 'NOTA-78'));
        $this->get(route('pdf.payables.show', Payable::sole()))->assertOk();

        $this->post(route('supplier-returns.store'), ['supplier_id' => $this->supplier->id, 'items' => [['product_id' => $p->id, 'qty_returned' => 1, 'unit_price' => 5000]]]);
        $this->assertSame('RB-001/IDGR/I/27', SupplierReturn::sole()->document_number);
    }

    public function test_sales_numbers_run_in_order_and_every_document_opens(): void
    {
        $p = $this->product();
        $first = $this->sell($p);
        $second = $this->sell($p);
        $this->assertSame(['00001/KSR/I/27', '00002/KSR/I/27'], [$first->invoice, $second->invoice]);

        $this->get(route('transactions.print', $second->invoice))->assertOk()->assertInertia(fn ($page) => $page->where('transaction.invoice', $second->invoice));
        $this->getJson(route('transactions.status', $second->invoice))->assertOk();
        foreach (['invoice', 'receipt', 'thermal', 'shipping'] as $doc) {
            $this->get(route("pdf.transactions.{$doc}", $second->invoice))->assertOk();
        }
        $this->get(route('pdf.transactions.receipt', ['invoice' => $second->invoice, 'size' => '58']))->assertOk();
        // Nomor berurutan mudah ditebak: tautan publik tetap wajib membawa token.
        $this->get(route('transactions.public', $second->invoice))->assertNotFound();
        $this->get(route('transactions.public', ['invoice' => $second->invoice, 'token' => $first->access_token]))->assertNotFound();
        $this->get(route('transactions.public', ['invoice' => $second->invoice, 'token' => $second->access_token]))->assertOk();
        $this->get(route('portal.transaction', ['invoice' => $second->invoice, 'token' => $second->access_token]))->assertOk();
        $this->assertSame('00002~KSR~I~27', PaymentGatewayManager::orderId($second));

        // Webhook mengembalikan ~ menjadi garis miring sehingga transaksinya ketemu.
        \App\Models\PaymentSetting::create(['default_gateway' => 'midtrans', 'midtrans_enabled' => true, 'midtrans_server_key' => 'kunci-uji', 'midtrans_client_key' => 'klien-uji']);
        $second->update(['payment_status' => 'pending', 'payment_method' => 'midtrans']);
        $id = PaymentGatewayManager::orderId($second);
        $this->postJson('/api/webhooks/midtrans', ['order_id' => $id, 'status_code' => '200', 'gross_amount' => '10000.00', 'transaction_status' => 'settlement', 'transaction_id' => 'x',
            'signature_key' => hash('sha512', $id.'200'.'10000.00'.'kunci-uji')])->assertOk();
        $this->assertSame('paid', $second->fresh()->payment_status);

        $this->travelTo('2028-02-01 10:00:00');
        $this->assertSame('00001/KSR/II/28', DocumentNumber::invoice());
    }

    public function test_products_without_a_barcode_get_the_next_number(): void
    {
        $this->product('0486');
        $this->product('8991234567890');
        $this->get(route('products.create'))->assertInertia(fn ($page) => $page->where('nextSku', '0487'));
        $base = ['title' => 'Baru', 'category_id' => Category::first()->id, 'buy_price' => 1, 'sell_price' => 2, 'stock' => 0];
        $this->post(route('products.store'), $base)->assertSessionHasNoErrors();
        $this->post(route('products.store'), ['barcode' => '8990000000001'] + $base)->assertSessionHasNoErrors();
        $this->post(route('products.store'), ['barcode' => '0487'] + $base)->assertSessionHasErrors('barcode');
        $this->assertSame([['0487', '0487'], ['8990000000001', '8990000000001']], Product::where('title', 'Baru')->orderBy('id')->get()->map(fn ($p) => [$p->barcode, $p->sku])->all());
    }
}
