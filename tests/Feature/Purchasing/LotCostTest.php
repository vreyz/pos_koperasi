<?php

namespace Tests\Feature\Purchasing;

use App\Models\Category;
use App\Models\Consignor;
use App\Models\GoodsReceiving;
use App\Models\GoodsReceivingItem;
use App\Models\Payable;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\ProductWarehouse;
use App\Models\Profit;
use App\Models\PurchaseOrder;
use App\Models\SalesReturn;
use App\Models\Setting;
use App\Models\StockOpname;
use App\Models\Supplier;
use App\Models\SupplierReturn;
use App\Models\TransactionDetail;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Accounting\AutoJournalService;
use App\Services\Accounting\ReportService;
use App\Services\CashierShiftService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Nomor PO & lot otomatis; satu lot = satu harga beli + satu kedaluwarsa; dijual FIFO dengan modal riil. */
class LotCostTest extends TestCase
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
        Setting::set(AutoJournalService::FROM_KEY, '2027-01-01');
    }

    private function product(int $stock = 0, int $buy = 5000): Product
    {
        $cat = Category::firstOrCreate(['name' => 'Uji'], ['description' => '-', 'image' => '']);
        $p = Product::create(['title' => 'Barang '.uniqid(), 'barcode' => uniqid('B'), 'sku' => uniqid('S'), 'category_id' => $cat->id,
            'buy_price' => $buy, 'sell_price' => 10000, 'stock' => $stock, 'tax_rate' => 0]);
        $p->warehouses()->attach($this->toko->id, ['stock' => $stock]);

        return $p;
    }

    private function order(Product $p, int $qty, int $price, array $extra = []): PurchaseOrder
    {
        $this->post(route('purchase-orders.store'), $extra + ['supplier_id' => $this->supplier->id, 'warehouse_id' => $this->toko->id, 'division' => 'KSR',
            'items' => [['product_id' => $p->id, 'qty_ordered' => $qty, 'unit_price' => $price]]])->assertSessionHasNoErrors();
        $order = PurchaseOrder::latest('id')->first();
        $this->post(route('purchase-orders.place', $order));

        return $order->fresh('items');
    }

    private function receive(PurchaseOrder $order, array ...$lots): void
    {
        $item = $order->items->first()->id;
        $this->post(route('goods-receivings.store'), ['purchase_order_id' => $order->id,
            'items' => array_map(fn ($l) => $l + ['purchase_order_item_id' => $item], $lots)])->assertSessionHasNoErrors()->assertSessionHas('success');
    }

    private function buy(Product $p, int $qty, int $price, ?string $expired = null): void
    {
        $this->receive($this->order($p, $qty, $price), ['qty_received' => $qty, 'expired_at' => $expired]);
    }

    public function test_consigned_goods_cannot_go_through_purchasing(): void
    {
        $p = $this->product();
        $own = $this->product();
        $titip = Consignor::create(['name' => 'Penitip A'])->id;
        $create = fn () => $this->post(route('purchase-orders.store'), ['warehouse_id' => $this->toko->id,
            'items' => [['product_id' => $p->id, 'qty_ordered' => 2, 'unit_price' => 1000], ['product_id' => $own->id, 'qty_ordered' => 2, 'unit_price' => 1000]]]);

        $p->update(['consignor_id' => $titip]);
        $this->get(route('purchase-orders.create'))->assertOk()->assertInertia(fn ($page) => $page
            ->where('products', fn ($rows) => collect($rows)->pluck('consigned', 'id')->all() == [$p->id => true, $own->id => false]));
        $create()->assertSessionHasErrors('items');
        $this->assertSame(0, PurchaseOrder::count());

        // Ditandai titipan sesudah PO dibuat: tidak bisa dipesan, dan barisnya tidak bisa diterima.
        $p->update(['consignor_id' => null]);
        $create()->assertSessionHasNoErrors();
        $order = PurchaseOrder::sole();
        $p->update(['consignor_id' => $titip]);
        $this->post(route('purchase-orders.place', $order))->assertSessionHas('error');
        $this->assertSame('draft', $order->fresh()->status);

        $order->update(['status' => 'ordered']);
        [$consigned, $normal] = $order->items()->orderBy('id')->pluck('id')->all();
        $receive = fn (int $item) => $this->post(route('goods-receivings.store'), ['purchase_order_id' => $order->id, 'items' => [['purchase_order_item_id' => $item, 'qty_received' => 2]]]);
        $receive($consigned)->assertSessionHas('error');
        $this->assertSame([0, 0, 0], [GoodsReceiving::count(), Payable::count(), (int) $p->fresh()->stock]);
        $receive($normal)->assertSessionHas('success');
        $this->assertSame(2, (int) $own->fresh()->stock);
    }

    private function sell(Product $p, int $qty): TransactionDetail
    {
        if (! app(CashierShiftService::class)->getActiveShiftForUser($this->admin->id)) {
            app(CashierShiftService::class)->openShift($this->admin, $this->admin, 0, null, $this->toko->id);
        }
        $this->post(route('transactions.addToCart'), ['product_id' => $p->id, 'sell_price' => 10000, 'qty' => $qty])->assertSessionHasNoErrors();
        $this->post(route('transactions.store'), ['payment_method' => 'cash', 'cash' => 10000000])->assertSessionHasNoErrors();

        return TransactionDetail::latest('id')->first();
    }

    private function inventoryMatchesLots(): void
    {
        app(AutoJournalService::class)->syncAll();
        $lots = ProductBatch::get()->sum(fn ($b) => $b->stock * $b->unit_cost);
        $this->assertSame((int) $lots, app(ReportService::class)->accountBalance('11501', '2030-12-31'), 'persediaan di jurnal = nilai lot');
    }

    public function test_po_number_is_sequential_per_year(): void
    {
        $p = $this->product();
        $this->assertSame('PO-001/IDGR/KSR/I/27', $this->order($p, 1, 1000)->document_number);
        $this->assertSame('PO-002/UMUM/BDH/I/27', $this->order($p, 1, 1000, ['supplier_id' => null, 'division' => 'BDH'])->document_number);
        $this->assertSame('PO MANUAL 9', $this->order($p, 1, 1000, ['document_number' => 'PO MANUAL 9'])->document_number);
        $this->travelTo('2027-12-02 10:00:00');
        $this->flushSession()->actingAs($this->admin);
        $this->assertSame('PO-003/IDGR/KSR/XII/27', $this->order($p, 1, 1000)->document_number);
        $this->travelTo('2028-02-02 10:00:00');
        $this->flushSession()->actingAs($this->admin);
        $this->assertSame('PO-001/IDGR/KSR/II/28', $this->order($p, 1, 1000)->document_number);
        $this->post(route('purchase-orders.store'), ['document_number' => 'PO MANUAL 9', 'items' => [['product_id' => $p->id, 'qty_ordered' => 1, 'unit_price' => 1]]])->assertSessionHasErrors('document_number');
        $this->get(route('purchase-orders.create'))->assertInertia(fn ($page) => $page->where('numbering.sequence', '002')->where('numbering.period', 'II/28'));
    }

    public function test_supplier_codes_are_four_characters_and_unique(): void
    {
        $codes = collect(['Sumber Makmur', 'CV Sumber Makmur', 'Tunai', 'PT Aneka Jaya Abadi', 'Ab', 'Umum', 'Satu Dua Tiga Empat Lima'])->map(fn ($n) => Supplier::create(['name' => $n])->code);
        $this->assertSame(['SUMA', 'SUM2', 'TUNA', 'ANJA', 'ABXX', 'UMU2', 'SDTE'], $codes->all());
        $this->put(route('suppliers.update', $this->supplier), ['name' => 'Pemasok Uji', 'code' => 'suma'])->assertSessionHasErrors('code');
        $this->put(route('suppliers.update', $this->supplier), ['name' => 'Pemasok Uji', 'code' => 'pmsk'])->assertSessionHasNoErrors();
        $this->assertSame('PMSK', $this->supplier->fresh()->code);
    }

    public function test_each_expiry_date_becomes_its_own_numbered_lot(): void
    {
        $p = $this->product();
        $this->receive($this->order($p, 20, 5000), ['qty_received' => 12, 'expired_at' => '2027-06-01'], ['qty_received' => 8, 'expired_at' => '2027-09-01', 'unit_price' => 4500]);

        $this->assertSame([['IDGR.270115.001-27', 12, 5000.0, '2027-06-01'], ['IDGR.270115.001-27-B', 8, 4500.0, '2027-09-01']],
            ProductBatch::orderBy('id')->get()->map(fn ($b) => [$b->batch_number, $b->stock, $b->unit_cost, $b->expired_at->toDateString()])->all());
        $this->assertSame(['IDGR.270115.001-27', 'IDGR.270115.001-27-B'], GoodsReceivingItem::orderBy('id')->pluck('lot_number')->all());
        $this->assertSame(96000.0, Payable::sole()->total);
        $this->inventoryMatchesLots();
    }

    public function test_sales_take_the_first_lot_in_and_use_its_price(): void
    {
        $p = $this->product(2, 4000); // stok lama
        $this->buy($p, 3, 5000, '2027-12-01');
        $this->travel(1)->days();
        $this->flushSession()->actingAs($this->admin);
        $this->buy($p, 5, 6000, '2027-03-01'); // lebih cepat kedaluwarsa, tetapi masuk belakangan
        $this->assertSame(6000, $p->fresh()->buy_price);

        $detail = $this->sell($p, 6);
        $cost = 2 * 4000 + 3 * 5000 + 1 * 6000;
        $this->assertSame($cost, $detail->stock_cost);
        $this->assertSame(60000 - $cost, (int) Profit::sole()->total);
        $this->assertSame([2, 3, 1], $detail->batchAllocations()->orderBy('id')->pluck('qty')->all());
        $this->assertSame(4, ProductBatch::sum('stock') + 0);
        $this->assertSame(4, $p->fresh()->stock);

        app(AutoJournalService::class)->syncAll();
        $this->assertSame($cost, app(ReportService::class)->accountBalance('51100', '2030-12-31'));
    }

    public function test_old_stock_without_a_price_follows_the_next_purchase(): void
    {
        $p = $this->product(2, 0);
        $this->buy($p, 3, 5000);
        $this->assertSame(10000, $this->sell($p, 2)->stock_cost);
    }

    public function test_sales_return_goes_back_to_its_lot_at_its_price(): void
    {
        $p = $this->product();
        $this->buy($p, 3, 5000);
        $this->buy($p, 3, 6000);
        $detail = $this->sell($p, 4);
        $this->post(route('sales-returns.store', $detail->transaction_id), ['return_type' => 'refund_cash',
            'items' => [['transaction_detail_id' => $detail->id, 'qty_return' => 2, 'return_reason' => 'rusak', 'restock_to_inventory' => true]]])->assertSessionHasNoErrors();
        $this->post(route('sales-returns.complete', SalesReturn::sole()))->assertSessionHasNoErrors();

        $this->assertSame([1, 3], ProductBatch::orderBy('id')->pluck('stock')->all());
        $this->assertSame(11000, SalesReturn::sole()->items()->sole()->stock_cost);
        $this->assertSame(2 * 10000 - 10000, (int) Profit::sum('total'), 'tersisa 2 unit terjual dengan modal 5.000');
        $this->inventoryMatchesLots();
    }

    public function test_partial_receipts_add_to_the_payable_and_keep_payments(): void
    {
        $order = $this->order($this->product(), 10, 5000);
        $this->receive($order, ['qty_received' => 4]);
        Payable::sole()->update(['paid' => 20000, 'status' => 'paid']);
        $this->receive($order, ['qty_received' => 6]);
        $payable = Payable::sole();
        $this->assertSame([50000.0, 20000.0, 'partial'], [$payable->total, $payable->paid, $payable->status]);
    }

    public function test_stock_opname_shortage_uses_the_oldest_lot(): void
    {
        $p = $this->product();
        $this->buy($p, 3, 5000);
        $this->buy($p, 3, 6000);
        $so = StockOpname::create(['code' => 'SO-1', 'warehouse_id' => $this->toko->id, 'status' => 'draft', 'created_by' => $this->admin->id]);
        $so->items()->create(['product_id' => $p->id, 'system_stock' => 6, 'physical_stock' => 2, 'difference' => -4, 'adjustment_reason' => 'hilang']);
        $this->post(route('stock-opnames.finalize', $so))->assertSessionHasNoErrors();

        $this->assertSame([0, 2], ProductBatch::orderBy('id')->pluck('stock')->all());
        $this->assertSame(21000, $so->items()->sole()->stock_cost);
        $this->inventoryMatchesLots();
    }

    public function test_supplier_return_takes_the_returned_receipt(): void
    {
        $p = $this->product();
        $this->buy($p, 3, 5000);
        $this->buy($p, 3, 6000);
        $gr = GoodsReceiving::latest('id')->first();
        $this->post(route('supplier-returns.store'), ['supplier_id' => $this->supplier->id, 'goods_receiving_id' => $gr->id,
            'items' => [['product_id' => $p->id, 'qty_returned' => 2, 'unit_price' => 6000]]])->assertSessionHasNoErrors();
        $this->post(route('supplier-returns.complete', SupplierReturn::sole()))->assertSessionHasNoErrors();
        $this->assertSame([3, 1], ProductBatch::orderBy('id')->pluck('stock')->all());
        $this->inventoryMatchesLots();
    }

    public function test_dates_filled_later_stay_on_the_lot(): void
    {
        $p = $this->product();
        $this->buy($p, 5, 5000);
        $payload = ['product_id' => $p->id, 'warehouse_id' => $this->toko->id, 'expired_at' => '2027-08-01', 'qty' => 2];
        $this->get(route('product-expiry.index'))->assertInertia(fn ($page) => $page->where('undated.0.undated', 5));
        $this->post(route('product-expiry.store'), $payload)->assertSessionHasNoErrors();
        $this->post(route('product-expiry.store'), ['qty' => 4] + $payload)->assertSessionHasErrors('qty');
        $this->assertSame([[3, 5000.0], [2, 5000.0]], ProductBatch::orderBy('id')->get()->map(fn ($b) => [$b->stock, $b->unit_cost])->all());

        $dated = ProductBatch::whereNotNull('expired_at')->sole();
        $this->put(route('product-expiry.update', $dated), ['expired_at' => '2027-08-02', 'qty' => 1])->assertSessionHasNoErrors();
        $this->delete(route('product-expiry.destroy', $dated))->assertSessionHasNoErrors();
        $this->assertSame([5, 0], [(int) ProductBatch::where('unit_cost', 5000)->sum('stock'), ProductBatch::whereNotNull('expired_at')->count()]);
        $this->assertSame(5, (int) ProductWarehouse::where('product_id', $p->id)->value('stock'));
    }

    public function test_later_prices_do_not_change_earlier_journals(): void
    {
        $p = $this->product(4, 4000);
        $sold = $this->sell($p, 1);
        TransactionDetail::whereKey($sold->id)->update(['stock_cost' => null]); // penjualan lama, sebelum ada lot
        $this->buy($p, 2, 9000);
        $this->assertSame(4000, $sold->fresh()->stock_cost);
        $this->assertSame([3, 4000.0], [ProductBatch::first()->stock, ProductBatch::first()->unit_cost]);
    }
}
