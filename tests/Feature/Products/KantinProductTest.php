<?php

namespace Tests\Feature\Products;

use App\Models\Cart;
use App\Models\Category;
use App\Models\Consignor;
use App\Models\Customer;
use App\Models\JournalEntry;
use App\Models\KantinInvoice;
use App\Models\Product;
use App\Models\ProductWarehouse;
use App\Models\SalesReturn;
use App\Models\Setting;
use App\Models\ShuPeriod;
use App\Models\StockMutation;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Accounting\AutoJournalService;
use App\Services\Accounting\EventCatalog;
use App\Services\Accounting\ReportService;
use App\Services\CashierShiftService;
use App\Services\Cooperative\ShuCalculator;
use App\Services\Inventory\KantinProductService;
use App\Services\Inventory\OpnameAnchorService;
use App\Services\TransactionMessage;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Tests\TestCase;

/** Barang kantin yang dijual di kasir toko: tanpa stok, hasil dibagi dengan penjaga kantin. */
class KantinProductTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Warehouse $toko;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-31 12:00:00');
        $this->seed([PermissionSeeder::class, RoleSeeder::class, UserSeeder::class]);
        Setting::set(AutoJournalService::FROM_KEY, '2026-01-01');
        $this->user = User::where('email', 'cashier@gmail.com')->first();
        $this->user->markEmailAsVerified();
        $this->user->givePermissionTo(['products-access', 'products-edit', 'accounting-access']);
        $this->toko = Warehouse::create(['code' => 'TOKO', 'name' => 'Toko', 'type' => 'main', 'is_active' => true, 'sort_order' => 0]);
    }

    private function product(string $sku, int $stock, int $buy, int $sell, array $extra = []): Product
    {
        $cat = Category::firstOrCreate(['name' => 'Makanan'], ['description' => '-', 'image' => '']);
        $p = Product::create($extra + ['title' => 'Barang '.$sku, 'barcode' => $sku, 'sku' => $sku, 'category_id' => $cat->id,
            'buy_price' => $buy, 'sell_price' => $sell, 'stock' => $stock, 'tax_rate' => 0]);
        $p->warehouses()->attach($this->toko->id, ['stock' => $stock]);

        return $p;
    }

    private function bal(string $code): int
    {
        return app(ReportService::class)->accountBalance($code, '2030-12-31');
    }

    private function oldSale(string $at, array $lines): Transaction
    {
        $total = array_sum(array_map(fn ($l) => $l[1] * $l[2], $lines));
        $t = (new Transaction)->forceFill(['cashier_id' => $this->user->id, 'warehouse_id' => $this->toko->id, 'invoice' => uniqid('J'), 'cash' => $total, 'change' => 0, 'discount' => 0,
            'grand_total' => $total, 'payment_method' => 'cash', 'payment_status' => 'paid', 'created_at' => $at, 'updated_at' => $at]);
        $t->save();
        foreach ($lines as [$p, $qty, $price]) {
            $t->details()->create(['product_id' => $p->id, 'qty' => $qty, 'conversion_factor' => 1, 'base_unit_price' => $price, 'unit_price' => $price, 'price' => $qty * $price]);
            $t->profits()->create(['total' => $qty * ($price - $p->buy_price)]);
            (new StockMutation)->forceFill(['product_id' => $p->id, 'warehouse_id' => $this->toko->id, 'reference_type' => 'transaction', 'reference_id' => $t->id, 'mutation_type' => 'out',
                'qty' => $qty, 'stock_before' => 0, 'stock_after' => -$qty, 'created_at' => $at, 'updated_at' => $at])->save();
            $p->decrement('stock', $qty);
            ProductWarehouse::where('product_id', $p->id)->decrement('stock', $qty);
        }

        return $t;
    }

    public function test_kantin_goods_sell_without_stock_and_are_split_in_a_mixed_sale(): void
    {
        $nasi = $this->product('NASI', 0, 0, 10000, ['is_kantin' => true]);
        $susu = $this->product('SUSU', 5, 2000, 3000);
        $habis = $this->product('HABIS', 0, 2000, 3000);
        app(CashierShiftService::class)->openShift($this->user, $this->user, 0, null, $this->toko->id);

        $this->actingAs($this->user)->get(route('transactions.index'))->assertInertia(fn (Assert $page) => $page
            ->has('products', 2)->where('products.0.title', 'Barang NASI')->where('products.0.is_kantin', true)
            ->where('products.0.category', $nasi->category?->name)->has('products.0.image'));
        $this->post(route('transactions.addToCart'), ['product_id' => $habis->id, 'sell_price' => 3000, 'qty' => 1])->assertSessionHas('error');
        $this->post(route('transactions.addToCart'), ['product_id' => $nasi->id, 'sell_price' => 10000, 'qty' => 2])->assertSessionMissing('error');
        $this->post(route('transactions.addToCart'), ['product_id' => $susu->id, 'sell_price' => 3000, 'qty' => 1])->assertSessionMissing('error');
        $this->post(route('transactions.store'), ['payment_method' => 'cash', 'cash' => 50000]);

        $t = Transaction::with('details', 'profits')->sole();
        $this->assertSame([18000, null], $t->details->sortBy('id')->pluck('kantin_cost')->values()->all());
        $this->assertSame([2000, 1000], $t->profits->sortBy('id')->pluck('total')->map(fn ($v) => (int) $v)->values()->all());
        $this->assertSame([0, 4], [(int) $nasi->fresh()->stock, (int) $susu->fresh()->stock]);
        $this->assertSame(0, StockMutation::where('product_id', $nasi->id)->count());

        app(AutoJournalService::class)->syncAll('2026-12-31', '2026-12-31');
        $this->assertSame(['11104' => 23000, '41100' => -3000, '21112' => 0, '43101' => -2000, '21104' => -18000, '51100' => 2000, '11501' => -2000],
            collect(['11104', '41100', '21112', '43101', '21104', '51100', '11501'])->mapWithKeys(fn ($c) => [$c => $this->bal($c)])->all());
        $this->assertSame(2, JournalEntry::where('auto_key', 'like', 'pos:%')->count());

        $this->get(route('accounting.kantin.sales', ['from' => '2026-12-31', 'to' => '2026-12-31']))->assertExactJson(['sales' => 20000]);

        // Retur 1 nasi: bagi hasil & hutang penjaga berkurang, bukan retur penjualan toko.
        $d = $t->details->firstWhere('product_id', $nasi->id);
        $r = SalesReturn::create(['code' => 'RTR-1', 'transaction_id' => $t->id, 'cashier_id' => $this->user->id, 'status' => 'completed', 'return_type' => 'refund_cash',
            'refund_amount' => 10000, 'credited_amount' => 0, 'total_return_amount' => 10000, 'completed_at' => now()]);
        $r->items()->create(['transaction_detail_id' => $d->id, 'product_id' => $nasi->id, 'qty_sold' => 2, 'qty_returned_before' => 0, 'qty_return' => 1,
            'unit_price' => 10000, 'subtotal' => 10000, 'return_reason' => 'salah', 'restock_to_inventory' => true]);
        app(AutoJournalService::class)->syncReturn($r->id);
        $this->assertSame([0, -1000, -9000, 13000, -2000], array_map(fn ($c) => $this->bal($c), ['41109', '43101', '21104', '11104', '11501']));
    }

    public function test_cashier_bills_and_pays_one_day_from_the_daily_history(): void
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $user->assignRole('cashier');
        $nasi = $this->product('NASI', 0, 0, 10000, ['is_kantin' => true]);
        $shift = app(CashierShiftService::class)->openShift($user, $user, 100000, null, $this->toko->id);
        $this->actingAs($user);
        $this->post(route('transactions.addToCart'), ['product_id' => $nasi->id, 'sell_price' => 10000, 'qty' => 3]);
        $this->post(route('transactions.store'), ['payment_method' => 'cash', 'cash' => 30000]);
        $d = Transaction::with('details')->sole()->details->sole();
        $r = SalesReturn::create(['code' => 'RTR-1', 'transaction_id' => $d->transaction_id, 'cashier_id' => $user->id, 'status' => 'completed', 'return_type' => 'refund_cash',
            'refund_amount' => 10000, 'credited_amount' => 0, 'total_return_amount' => 10000, 'completed_at' => now()]);
        $r->items()->create(['transaction_detail_id' => $d->id, 'product_id' => $nasi->id, 'qty_sold' => 3, 'qty_returned_before' => 0, 'qty_return' => 1,
            'unit_price' => 10000, 'subtotal' => 10000, 'return_reason' => 'salah', 'restock_to_inventory' => false]);

        $this->get(route('accounting.kantin'))->assertOk()->assertInertia(fn (Assert $p) => $p->where('month', '2026-12')->has('daily', 1)
            ->where('daily.0.cash', 30000)->where('daily.0.returns', 10000)->where('daily.0.sales', 20000)->where('daily.0.commission', 2000)->where('daily.0.keeper', 18000)->where('daily.0.invoice', null));

        $this->post(route('accounting.kantin.invoices.day'), ['date' => '2026-12-30'])->assertSessionHasErrors('date');
        $this->post(route('accounting.kantin.invoices.day'), ['date' => '2025-12-30'])->assertSessionHasErrors('date');
        $this->post(route('accounting.kantin.invoices.day'), ['date' => '2026-12-31'])->assertSessionHasNoErrors();
        $this->post(route('accounting.kantin.invoices.day'), ['date' => '2026-12-31'])->assertSessionHasErrors('period_from');
        $this->post(route('accounting.kantin.invoices.store'), ['date' => '2026-12-31', 'period_from' => '2026-12-28', 'period_to' => '2026-12-31', 'sales' => 1000, 'fee_percent' => 10])->assertSessionHasErrors('period_from');
        $inv = KantinInvoice::sole();
        $this->assertSame(['01/BC-KKJ/XII/2026', 20000, 2000, 18000], [$inv->number, $inv->sales, $inv->fee(), $inv->total]);

        $this->post(route('accounting.kantin.invoices.pay', $inv), ['paid_at' => '2026-12-30', 'cash_account' => '11104'])->assertSessionHasErrors('cash_account');
        $this->post(route('accounting.kantin.invoices.pay', $inv), ['paid_at' => '2026-12-31', 'cash_account' => '11104'])->assertSessionHasNoErrors();
        $this->post(route('accounting.kantin.invoices.pay', $inv), ['paid_at' => '2026-12-31', 'cash_account' => '11104'])->assertSessionHasErrors('invoice');
        $this->assertSame(18000, app(CashierShiftService::class)->calculateSummary($shift->fresh())['cash_out_total']);

        app(AutoJournalService::class)->flushDirty();
        app(AutoJournalService::class)->syncAll('2026-12-31', '2026-12-31');
        // Hutang ke ibu kantin lunas, hanya komisi yang jadi pendapatan, dan kas keluar tidak dijurnal dua kali.
        $this->assertSame([0, 0, -2000, 0, 2000, 0], array_map(fn ($c) => $this->bal($c), ['21104', '21112', '43101', '41100', '11104', '11101']));
        $this->get(route('accounting.kantin'))->assertInertia(fn (Assert $p) => $p->where('daily.0.invoice.status', 'paid'));
    }

    public function test_revenue_counts_only_the_kantin_commission_but_keeps_the_gross_sales(): void
    {
        $this->user->givePermissionTo(['dashboard-access', 'reports-access', 'profits-access']);
        $pegawai = Customer::create(['name' => 'Pegawai Contoh', 'no_telp' => '62811', 'address' => '-', 'employee_type' => 'PNS']);
        $nasi = $this->product('NASI', 0, 0, 10000, ['is_kantin' => true]);
        $susu = $this->product('SUSU', 9, 2000, 3000);
        $t = $this->oldSale('2026-12-31 09:00:00', [[$nasi, 2, 10000], [$susu, 1, 3000]]);
        $t->forceFill(['customer_id' => $pegawai->id])->save();
        $this->actingAs($this->user);

        $kantin = ['sales' => 20000, 'keeper' => 18000, 'commission' => 2000];
        $this->get(route('dashboard'))->assertInertia(fn (Assert $p) => $p->where('todaySales', 5000)->where('currentMonthSales', 5000)->where('totalRevenue', 5000)
            ->where('averageOrder', 5000)->where('revenueTrend.0.total', 5000)->where('todayKantin', $kantin)->where('currentMonthKantin', $kantin)->where('totalKantin', $kantin)->where('recentTransactions.0.total', 23000)->where('topCustomers.0.total', 23000));
        $this->get(route('reports.sales.index'))->assertInertia(fn (Assert $p) => $p->where('summary.revenue_total', 5000)->where('summary.kantin', $kantin)->where('transactions.data.0.grand_total', 23000));
        $this->get(route('reports.profits.index'))->assertInertia(fn (Assert $p) => $p->where('summary.revenue_total', 5000));
        $this->get(route('reports.insights.index'))->assertInertia(fn (Assert $p) => $p->where('summary.revenue_total', 5000)->where('summary.kantin', $kantin)
            ->where('salesByDay.0.revenue_total', 5000)->where('salesByHour.9.revenue_total', 5000)->where('cashierPerformance.0.revenue_total', 5000)->where('topSellingProducts.0.revenue_total', 2000));

        // Dasar belanja SHU masih nilai penuh sampai diputuskan rapat.
        $this->assertSame([$pegawai->id => 23000], app(ShuCalculator::class)->purchases(new ShuPeriod(['year' => 2026, 'sales_source' => 'pos'])));
    }

    public function test_custom_menu_is_sold_at_the_price_the_cashier_types(): void
    {
        $custom = $this->product('CUSTOM', 0, 0, 0, ['is_kantin' => true, 'open_price' => true]);
        $susu = $this->product('SUSU', 5, 2000, 3000);
        app(CashierShiftService::class)->openShift($this->user, $this->user, 0, null, $this->toko->id);
        $this->actingAs($this->user);
        $add = fn (Product $p, $price, $name = 'Nasi rames') => $this->postJson(route('transactions.addToCart'), ['product_id' => $p->id, 'qty' => 1, 'custom_price' => $price, 'item_name' => $name]);

        $add($custom, null)->assertStatus(422);
        $add($custom, 0)->assertStatus(422);
        $add($custom, 89900001)->assertStatus(422); // barcode ter-scan ke kolom harga
        $add($custom, 12000, '  ')->assertStatus(422); // nama wajib
        $add($custom, 12000)->assertOk();
        $add($custom, 15000)->assertOk();
        $add($custom, 12000, ' nasi  RAMES ')->assertOk()
            ->assertJsonPath('data.items.0.key', "{$custom->id}@12000@NASI RAMES")->assertJsonPath('data.items.0.title', 'NASI RAMES')->assertJsonPath('data.items.0.price', 24000)
            ->assertJsonPath('data.items.1.price', 15000)->assertJsonPath('data.pricing.summary.grand_total', 39000);
        $add($susu, 1)->assertOk()->assertJsonPath('data.items.2.key', $susu->id)->assertJsonPath('data.items.2.price', 3000); // harga barang biasa tidak bisa diganti
        $row = Cart::where('custom_price', 15000)->sole();
        $this->patchJson(route('transactions.updateCart', $row->id), ['qty' => 2])->assertOk()->assertJsonPath('data.pricing.summary.grand_total', 57000);

        $this->post(route('transactions.store'), ['payment_method' => 'cash', 'cash' => 60000]);
        $t = Transaction::with('details', 'profits')->sole();
        $this->assertSame([57000, 3000], [(int) $t->grand_total, (int) $t->change]);
        $this->assertSame([[12000, 24000, 21600], [15000, 30000, 27000], [3000, 3000, null]], $t->details->sortBy('id')->map(fn ($d) => [(int) $d->unit_price, (int) $d->price, $d->kantin_cost])->values()->all());
        $this->assertSame([2400, 3000, 1000], $t->profits->sortBy('id')->map(fn ($x) => (int) $x->total)->values()->all());
        $this->get(route('accounting.kantin.sales', ['from' => '2026-12-31', 'to' => '2026-12-31']))->assertExactJson(['sales' => 54000]);

        // Nama yang diketik tampil di semua tempat, tetapi nama di daftar produk tetap.
        $this->assertSame(['NASI RAMES', 'NASI RAMES', null], $t->details->sortBy('id')->pluck('item_name')->values()->all());
        $shown = Transaction::with('details.product:id,title')->sole();
        $this->assertSame(['NASI RAMES', 'NASI RAMES', $susu->title], $shown->details->sortBy('id')->map(fn ($d) => $d->product->title)->values()->all());
        $this->assertStringContainsString('NASI RAMES', app(TransactionMessage::class)->text($shown));
        $shown->details->sortBy('id')->first()->product->forceFill(['sell_price' => 0, 'description' => 'x'])->save();
        $this->assertSame($custom->title, $custom->fresh()->title);
    }

    public function test_custom_menus_with_the_same_price_but_another_name_stay_apart(): void
    {
        $custom = $this->product('CUSTOM', 0, 0, 0, ['is_kantin' => true, 'open_price' => true]);
        app(CashierShiftService::class)->openShift($this->user, $this->user, 0, null, $this->toko->id);
        $this->actingAs($this->user);
        foreach (['Nasi rames', 'Mie ayam'] as $name) {
            $last = $this->postJson(route('transactions.addToCart'), ['product_id' => $custom->id, 'qty' => 1, 'custom_price' => 12000, 'item_name' => $name])->assertOk();
        }
        $last->assertJsonCount(2, 'data.items')->assertJsonPath('data.items.1.title', 'MIE AYAM');
    }

    public function test_custom_menu_sold_offline_keeps_its_price(): void
    {
        $custom = $this->product('CUSTOM', 0, 0, 0, ['is_kantin' => true, 'open_price' => true]);
        app(CashierShiftService::class)->openShift($this->user, $this->user, 0, null, $this->toko->id);
        Sanctum::actingAs($this->user, ['*']);
        $sale = fn (array $items) => $this->postJson('/api/v1/pos/transactions/sync', ['transactions' => [['client_uuid' => (string) Str::uuid(), 'payment_method' => 'cash', 'cash' => 50000, 'items' => $items]]]);

        $sale([['product_id' => $custom->id, 'qty' => 1]])->assertOk()->assertJsonPath('data.results.0.status', 'failed');
        $this->assertSame([0, 0], [Transaction::count(), Cart::count()]);
        $sale([['product_id' => $custom->id, 'qty' => 1, 'custom_price' => 12000], ['product_id' => $custom->id, 'qty' => 2, 'custom_price' => 7000, 'item_name' => 'Es teh']])
            ->assertOk()->assertJsonPath('data.results.0.status', 'synced')->assertJsonPath('data.results.0.grand_total', 26000);
        $this->assertSame([null, 'ES TEH'], Transaction::sole()->details->sortBy('id')->pluck('item_name')->values()->all());
        $this->assertSame([12000, 7000], Transaction::sole()->details->sortBy('id')->map(fn ($d) => (int) $d->unit_price)->values()->all());
    }

    public function test_past_sales_are_recalculated_and_the_stock_card_is_dropped(): void
    {
        $nasi = $this->product('NASI', 0, 0, 10000);
        $susu = $this->product('SUSU', 0, 2000, 3000);
        $t = $this->oldSale('2026-07-05 10:00:00', [[$susu, 1, 3000], [$nasi, 3, 10000]]);
        $service = app(KantinProductService::class);

        $stats = $service->mark(['NASI'], false);
        $this->assertSame([1, 30000, 27000, 3000, 0], [$stats['sales_lines'], $stats['sales_amount'], $stats['keeper_part'], $stats['coop_part'], $stats['profit_unmatched']]);
        $this->assertSame([-3, false], [(int) $nasi->fresh()->stock, $nasi->fresh()->is_kantin], 'pratinjau tidak menyimpan');

        $service->mark(['NASI'], true);
        $this->assertSame([0, 0, true], [(int) $nasi->fresh()->stock, (int) ProductWarehouse::where('product_id', $nasi->id)->value('stock'), $nasi->fresh()->is_kantin]);
        $this->assertSame([-1, 1], [(int) $susu->fresh()->stock, StockMutation::count()], 'barang toko tidak tersentuh');
        $this->assertSame([1000, 3000], $t->profits()->orderBy('id')->pluck('total')->map(fn ($v) => (int) $v)->all());

        // Aman diulang sesudah persen diubah; hasil opname tidak menghidupkan stoknya lagi.
        Setting::set(EventCatalog::KANTIN_SHARE_KEY, '20');
        $this->assertSame([0, 6000], [($again = $service->mark(['NASI'], true))['marked_new'], $again['coop_part']]);
        app(OpnameAnchorService::class)->anchor(['NASI' => 4], '2026-06-30', $this->toko->id, true);
        $this->assertSame(0, (int) $nasi->fresh()->stock);

        // Ternyata barang toko: penjualan, laba, dan kartu stok kembali, dengan opname sebagai patokan.
        $service->unmark(['NASI', 'SUSU'], $this->toko->id, ['date' => '2026-06-30', 'counts' => ['NASI' => 4, 'SUSU' => 9]], true);
        $this->assertSame([1, -1, false], [(int) $nasi->fresh()->stock, (int) $susu->fresh()->stock, $nasi->fresh()->is_kantin], 'SUSU memang bukan barang kantin, jadi dilewati');
        $this->assertSame([1000, 30000], $t->profits()->orderBy('id')->pluck('total')->map(fn ($v) => (int) $v)->all());
        $this->assertSame([null, null], $t->details()->orderBy('id')->pluck('kantin_cost')->all());
    }

    public function test_consigned_or_purchased_goods_are_refused(): void
    {
        $this->product('TITIP', 0, 1000, 2000, ['consignor_id' => Consignor::create(['name' => 'Penitip'])->id]);
        $beli = $this->product('BELI', 5, 1000, 2000);
        (new StockMutation)->forceFill(['product_id' => $beli->id, 'warehouse_id' => $this->toko->id, 'reference_type' => 'goods_receiving', 'mutation_type' => 'in',
            'qty' => 5, 'stock_before' => 0, 'stock_after' => 5])->save();
        foreach (['TITIP', 'BELI', 'TIDAKADA'] as $sku) {
            try {
                app(KantinProductService::class)->mark([$sku], true);
                $this->fail("{$sku} seharusnya ditolak");
            } catch (RuntimeException) {
                $this->assertSame(0, Product::where('is_kantin', true)->count());
            }
        }
        $this->assertSame(1, StockMutation::count());
    }

    public function test_flag_can_be_set_from_the_product_page_only_when_stock_is_empty(): void
    {
        $save = fn (Product $p, array $x) => $this->actingAs($this->user)->put(route('products.update', $p), $x + ['title' => $p->title, 'barcode' => $p->barcode, 'sku' => $p->sku,
            'category_id' => $p->category_id, 'buy_price' => $p->buy_price, 'sell_price' => $p->sell_price]);
        $ada = $this->product('ADA', 3, 0, 5000);
        $save($ada, ['is_kantin' => true])->assertSessionHasErrors('is_kantin');
        $kosong = $this->product('KOSONG', 0, 0, 5000);
        $save($kosong, ['is_kantin' => true])->assertSessionHasNoErrors();
        $this->assertSame([false, true], [$ada->fresh()->is_kantin, $kosong->fresh()->is_kantin]);
        $save($kosong, [])->assertSessionHasNoErrors();
        $this->assertTrue($kosong->fresh()->is_kantin, 'tanda tidak hilang bila tidak dikirim');
    }
}
