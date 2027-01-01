<?php

namespace Tests\Feature\Products;

use App\Models\Category;
use App\Models\Consignor;
use App\Models\ConsignmentMovement;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\ProductWarehouse;
use App\Models\Setting;
use App\Models\StockOpname;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Accounting\AutoJournalService;
use App\Services\Accounting\ReportService;
use App\Services\CashierShiftService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Menu Kedaluwarsa Barang: isi tanggal, koreksi, larangan jual, dan pengeluaran dari stok. */
class ProductExpiryTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Warehouse $toko;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-31 12:00:00');
        $this->seed([PermissionSeeder::class, RoleSeeder::class, UserSeeder::class]);
        $this->user = User::where('email', 'cashier@gmail.com')->first();
        $this->user->markEmailAsVerified();
        $this->user->givePermissionTo(['products-access', 'products-edit', 'stock-opnames-finalize']);
        $this->toko = Warehouse::create(['code' => 'TOKO', 'name' => 'Toko', 'type' => 'main', 'is_active' => true, 'sort_order' => 0]);
    }

    private function product(int $stock, array $extra = []): Product
    {
        $cat = Category::firstOrCreate(['name' => 'Makanan'], ['description' => '-', 'image' => '']);
        $p = Product::create($extra + ['title' => 'Biskuit '.uniqid(), 'barcode' => uniqid('B'), 'sku' => uniqid('S'), 'category_id' => $cat->id,
            'buy_price' => 1000, 'sell_price' => 2000, 'stock' => $stock, 'tax_rate' => 0]);
        $p->warehouses()->attach($this->toko->id, ['stock' => $stock]);

        return $p;
    }

    private function batch(Product $p, string $date, int $stock): ProductBatch
    {
        return ProductBatch::create(['product_id' => $p->id, 'warehouse_id' => $this->toko->id, 'batch_number' => 'EXP-'.str_replace('-', '', $date),
            'expired_at' => $date, 'received_at' => '2026-12-01', 'stock' => $stock]);
    }

    private function sell(Product $p, int $qty)
    {
        app(CashierShiftService::class)->openShift($this->user, $this->user, 0, null, $this->toko->id);
        $this->actingAs($this->user)->post(route('transactions.addToCart'), ['product_id' => $p->id, 'sell_price' => $p->sell_price, 'qty' => $qty])->assertRedirect();

        return $this->post(route('transactions.store'), ['payment_method' => 'cash', 'cash' => 1000000]);
    }

    private function stocks(Product $p): array
    {
        return [(int) $p->fresh()->stock, (int) ProductWarehouse::where('product_id', $p->id)->value('stock')];
    }

    public function test_dates_are_recorded_up_to_the_undated_stock(): void
    {
        $p = $this->product(10);
        $payload = ['product_id' => $p->id, 'warehouse_id' => $this->toko->id, 'expired_at' => '2027-01-15', 'qty' => 6];
        $this->actingAs($this->user)->post(route('product-expiry.store'), $payload)->assertSessionHasNoErrors();
        $this->post(route('product-expiry.store'), $payload)->assertSessionHasErrors('qty');
        $this->post(route('product-expiry.store'), ['qty' => 4] + $payload)->assertSessionHasNoErrors();

        $this->assertSame(1, ProductBatch::count(), 'tanggal yang sama digabung');
        $this->assertSame(10, ProductBatch::first()->stock);
        $this->assertSame([10, 10], $this->stocks($p), 'stok tidak berubah');
    }

    public function test_page_groups_dated_undated_over_and_exempt(): void
    {
        $dated = $this->product(5);
        $this->batch($dated, '2027-01-10', 5);
        $over = $this->product(2);
        $this->batch($over, '2026-12-30', 3);
        $undated = $this->product(7);
        $pen = $this->product(4);
        $this->actingAs($this->user)->post(route('product-expiry.exempt'), ['product_ids' => [$pen->id], 'no_expiry' => true])->assertSessionHasNoErrors();

        $this->get(route('product-expiry.index', ['product' => $dated->id]))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Dashboard/ProductExpiry/Index')
            ->has('batches', 2)->where('batches.0.days_left', -1)->where('batches.1.days_left', 10)->where('batches.1.value', 5000)
            ->has('undated', 1)->where('undated.0.product_id', $undated->id)->where('undated.0.undated', 7)
            ->has('over', 1)->where('over.0.product_id', $over->id)
            ->has('exempt', 1)->where('focus.id', $dated->id));
        $this->get(route('products.edit', $dated))->assertInertia(fn (Assert $page) => $page->where('product.batches.0.expired_at', '2027-01-10'));
        $this->get(route('products.index'))->assertInertia(fn (Assert $page) => $page->has('products.data.0.nearest_expiry'));
    }

    public function test_header_warns_a_month_ahead_and_clears_when_handled(): void
    {
        $alert = fn ($check) => $this->actingAs($this->user)->get(route('product-expiry.index'))->assertInertia(fn (Assert $page) => $check($page));
        $aman = $this->product(5);
        $this->batch($aman, '2027-01-31', 5); // 31 hari lagi
        $pen = $this->product(5, ['title' => 'Pulpen']);
        $this->batch($pen, '2026-12-01', 5);
        $pen->forceFill(['no_expiry' => true])->save();
        $alert(fn ($page) => $page->where('expiryAlert', null));

        $soon = $this->product(5);
        $batch = $this->batch($soon, '2027-01-30', 3); // 30 hari lagi
        $alert(fn ($page) => $page->where('expiryAlert.expired', 0)->where('expiryAlert.soon', 1)
            ->where('expiryAlert.items.0', ['title' => $soon->title, 'date' => '30/01/2027', 'days' => 30, 'stock' => 3]));

        $lewat = $this->product(4);
        $old = $this->batch($lewat, '2026-12-30', 2);
        $this->batch($lewat, '2027-01-05', 2); // barang yang sama dihitung sekali
        $alert(fn ($page) => $page->where('expiryAlert.expired', 1)->where('expiryAlert.soon', 1)->where('expiryAlert.items.0.stock', 4));

        ProductBatch::whereKey([$batch->id, $old->id])->update(['stock' => 0]);
        $alert(fn ($page) => $page->where('expiryAlert.expired', 0)->where('expiryAlert.soon', 1));
    }

    public function test_correct_and_forget_keep_stock(): void
    {
        $p = $this->product(10);
        $b = $this->batch($p, '2027-01-15', 4);
        $this->actingAs($this->user)->put(route('product-expiry.update', $b), ['expired_at' => '2027-02-01', 'qty' => 9])->assertSessionHasNoErrors();
        $this->assertSame(['2027-02-01', 'EXP-20270201', 9], [$b->fresh()->expired_at->toDateString(), $b->fresh()->batch_number, $b->fresh()->stock]);
        $this->put(route('product-expiry.update', $b), ['expired_at' => '2027-02-01', 'qty' => 11])->assertSessionHasErrors('qty');
        $this->delete(route('product-expiry.destroy', $b))->assertSessionHasNoErrors();
        $this->assertSame(0, ProductBatch::count());
        $this->assertSame([10, 10], $this->stocks($p));
    }

    public function test_expired_units_cannot_be_sold_but_the_rest_can(): void
    {
        $p = $this->product(10);
        $old = $this->batch($p, '2026-12-30', 6);
        $this->sell($p, 5)->assertSessionHasErrors('stock');
        $this->assertSame(0, Transaction::count());

        $this->patch(route('transactions.updateCart', \App\Models\Cart::first()->id), ['qty' => 4]);
        $this->post(route('transactions.store'), ['payment_method' => 'cash', 'cash' => 1000000])->assertSessionHasNoErrors();
        $this->assertSame([6, 6], $this->stocks($p));
        $this->assertSame(6, $old->fresh()->stock);
    }

    public function test_goods_can_still_be_sold_on_the_expiry_date(): void
    {
        $p = $this->product(3);
        $b = $this->batch($p, '2026-12-31', 3);
        $this->sell($p, 2)->assertSessionHasNoErrors();
        $this->assertSame(1, $b->fresh()->stock);
    }

    public function test_dispose_reduces_stock_and_journals_the_loss(): void
    {
        Setting::set(AutoJournalService::FROM_KEY, '2026-01-01');
        $p = $this->product(10);
        $b = $this->batch($p, '2026-12-20', 4);
        $fresh = $this->batch($p, '2027-03-01', 2);
        $this->actingAs($this->user)->post(route('product-expiry.dispose', $fresh), ['qty' => 1])->assertSessionHasErrors('qty');
        $this->post(route('product-expiry.dispose', $b), ['qty' => 5])->assertSessionHasErrors('qty');
        $this->post(route('product-expiry.dispose', $b), ['qty' => 4, 'note' => 'dimusnahkan'])->assertSessionHasNoErrors();

        $this->assertSame([6, 6], $this->stocks($p));
        $this->assertSame(0, $b->fresh()->stock);
        $so = StockOpname::with('items')->sole();
        $this->assertSame(['finalized', -4], [$so->status, $so->items[0]->difference]);
        app(AutoJournalService::class)->flushDirty();
        $this->assertSame(4000, app(ReportService::class)->accountBalance('51105', '2030-12-31'));
    }

    public function test_dispose_of_consigned_goods_returns_them_to_the_consignor(): void
    {
        $c = Consignor::create(['name' => 'Penitip A']);
        $p = $this->product(5, ['consignor_id' => $c->id]);
        $b = $this->batch($p, '2026-12-20', 5);
        $this->actingAs($this->user)->post(route('product-expiry.dispose', $b), ['qty' => 5])->assertSessionHasNoErrors();
        $this->assertSame([0, 0], $this->stocks($p));
        $this->assertSame(0, StockOpname::count());
        $this->assertSame('out', ConsignmentMovement::sole()->type);
    }

    public function test_changes_need_permission(): void
    {
        $p = $this->product(5);
        $b = $this->batch($p, '2026-12-20', 5);
        $this->user->syncRoles([]);
        $this->user->syncPermissions(['products-access']);
        $this->actingAs($this->user)->get(route('product-expiry.index'))->assertOk();
        $this->post(route('product-expiry.store'), [])->assertForbidden();
        $this->post(route('product-expiry.dispose', $b), ['qty' => 1])->assertForbidden();
    }
}
