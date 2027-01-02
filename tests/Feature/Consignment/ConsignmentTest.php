<?php

namespace Tests\Feature\Consignment;

use App\Models\Category;
use App\Models\Consignor;
use App\Models\ConsignmentPayment;
use App\Models\JournalEntry;
use App\Models\KantinInvoice;
use App\Models\Product;
use App\Models\Profit;
use App\Models\SalesReturn;
use App\Models\Setting;
use App\Models\StockOpname;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Accounting\AutoJournalService;
use App\Services\Accounting\ReportService;
use App\Services\Consignment\DocumentNumber;
use App\Services\StockMutationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Konsinyasi: titip/tarik, penjualan barang titipan (hutang penitip + komisi), instruksi pembayaran, invoice kantin. */
class ConsignmentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::set(AutoJournalService::FROM_KEY, '2026-01-01');
        foreach (['products-access', 'products-edit', 'consignments-pay'] as $p) {
            Permission::findOrCreate($p, 'web');
        }
        $this->travelTo('2026-12-31 12:00:00');
    }

    private function user(): User
    {
        $user = User::factory()->create();
        $user->givePermissionTo(['products-access', 'products-edit', 'consignments-pay', 'accounting-access', 'accounting-create']);

        return $user;
    }

    private function bal(string $code): int
    {
        return app(ReportService::class)->accountBalance($code, '2030-12-31');
    }

    private function consigned(Consignor $c, int $buy = 95000, int $sell = 100000): Product
    {
        $cat = Category::firstOrCreate(['name' => 'Titipan'], ['description' => 'Titipan', 'image' => '']);

        return Product::create(['title' => 'Sepatu titipan', 'barcode' => 'KNS-'.uniqid(), 'sku' => 'KNS-'.uniqid(), 'category_id' => $cat->id,
            'buy_price' => $buy, 'sell_price' => $sell, 'stock' => 0, 'tax_rate' => 0, 'consignor_id' => $c->id]);
    }

    public function test_document_numbers_follow_koperasi_format_and_restart_every_year(): void
    {
        $this->assertSame('01/BC-KKJ/X/2026', DocumentNumber::next('kantin', '2026-10-26'));
        $this->assertSame('01/IP-NAP/XI/26', DocumentNumber::next('consignment', '2026-11-03'));
        KantinInvoice::create(['number' => '40/BC-KKJ/X/2026', 'year' => 2026, 'seq' => 40, 'date' => '2026-10-26', 'period_from' => '2026-10-19', 'period_to' => '2026-10-23']);
        $this->assertSame('41/BC-KKJ/XI/2026', DocumentNumber::next('kantin', '2026-11-02'));
        $this->assertSame('01/BC-KKJ/I/2027', DocumentNumber::next('kantin', '2027-01-04'));
        $this->assertSame(30, DocumentNumber::parseSeq('30/IP-NAP/XI/26'));
    }

    public function test_deposit_and_withdrawal_change_stock_without_journal(): void
    {
        $user = $this->user();
        $wh = Warehouse::factory()->create(['name' => 'Toko']);
        $c = Consignor::create(['name' => 'Penitip A']);
        $p = $this->consigned($c);

        $this->actingAs($user)->post(route('consignments.moves.store', $c), ['product_id' => $p->id, 'warehouse_id' => $wh->id, 'type' => 'in', 'qty' => 10, 'date' => '2026-11-01'])->assertSessionHasNoErrors();
        $this->actingAs($user)->post(route('consignments.moves.store', $c), ['product_id' => $p->id, 'warehouse_id' => $wh->id, 'type' => 'out', 'qty' => 3, 'date' => '2026-11-02'])->assertSessionHasNoErrors();
        $this->actingAs($user)->post(route('consignments.moves.store', $c), ['product_id' => $p->id, 'warehouse_id' => $wh->id, 'type' => 'out', 'qty' => 8, 'date' => '2026-11-03'])->assertSessionHasErrors('qty');

        $this->assertSame(7, (int) $p->fresh()->stock);
        $this->assertSame(7, (int) $p->warehouses()->first()->pivot->stock);
        $this->assertSame(0, JournalEntry::count());
    }

    public function test_sold_and_withdrawn_stock_are_reported_separately(): void
    {
        $user = $this->user();
        $wh = Warehouse::factory()->create(['name' => 'Toko']);
        $c = Consignor::create(['name' => 'Penitip A']);
        $p = $this->consigned($c);
        $move = fn (string $type, int $qty, string $date) => $this->actingAs($user)->post(route('consignments.moves.store', $c),
            ['product_id' => $p->id, 'warehouse_id' => $wh->id, 'type' => $type, 'qty' => $qty, 'date' => $date])->assertSessionHasNoErrors();
        $move('in', 20, '2026-10-01');
        $move('out', 3, '2026-11-02');

        $this->travelTo('2026-11-05 10:00:00');
        $t = Transaction::create(['cashier_id' => $user->id, 'warehouse_id' => $wh->id, 'invoice' => 'TRX-JUAL', 'cash' => 500000, 'change' => 0,
            'discount' => 0, 'grand_total' => 500000, 'payment_method' => 'cash', 'payment_status' => 'paid']);
        $t->details()->create(['product_id' => $p->id, 'qty' => 5, 'conversion_factor' => 1, 'price' => 500000]);
        $mutations = app(StockMutationService::class);
        $mutations->recordMutation($p, $wh->id, 'transaction', $t->id, 'out', 5, 17, 12);
        $mutations->recordMutation($p, $wh->id, 'stock_opname', 1, 'adjustment', 2, 12, 10, 'Hilang');
        $p->update(['stock' => 10]);

        $flow = ['in' => 20, 'sold' => 5, 'out' => 3, 'adjust' => -2];
        $this->get(route('consignments.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('consignors.0.summary', fn ($s) => collect($s)->only(array_keys($flow))->all() === $flow));
        $this->get(route('consignments.show', $c))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('products.0.flow', ['consignor_id' => $c->id, 'stock' => 10] + $flow)->where('history.total', 4)
            ->where('historyTotals', fn ($totals) => collect($totals)->map(fn ($q) => (int) $q)->sortKeys()->all() === ['adjust' => -2, 'in' => 20, 'out' => 3, 'sold' => 5]));
        $this->get(route('consignments.show', [$c, 'kind' => 'sold']))->assertInertia(fn (Assert $page) => $page->has('history.data', 1)
            ->where('history.data.0.note', 'TRX-JUAL')->where('history.data.0.cost', 475000)->where('history.data.0.date', '2026-11-05'));
        $this->get(route('consignments.show', [$c, 'kind' => 'out', 'month' => '2026-11']))->assertInertia(fn (Assert $page) => $page->has('history.data', 1)->where('history.data.0.date', '2026-11-02'));
        $this->get(route('consignments.show', [$c, 'month' => '2026-10']))->assertInertia(fn (Assert $page) => $page->has('history.data', 1)->where('history.data.0.kind', 'in'));
        $this->get(route('consignments.show', [$c, 'q' => 'tidak ada']))->assertInertia(fn (Assert $page) => $page->has('history.data', 0));
    }

    public function test_consigned_sale_becomes_payable_and_commission_then_payment_clears_it(): void
    {
        $user = $this->user();
        $wh = Warehouse::factory()->create(['name' => 'Toko']);
        $c = Consignor::create(['name' => 'Penitip A', 'bank_name' => 'BSI', 'bank_account' => '123', 'account_holder' => 'Penitip A']);
        $p = $this->consigned($c);

        $this->travelTo('2026-11-05 10:00:00');
        $t = Transaction::create(['cashier_id' => $user->id, 'warehouse_id' => $wh->id, 'invoice' => 'TRX-'.uniqid(), 'cash' => 200000, 'change' => 0,
            'discount' => 0, 'grand_total' => 200000, 'payment_method' => 'cash', 'payment_status' => 'paid']);
        $detail = $t->details()->create(['product_id' => $p->id, 'qty' => 2, 'conversion_factor' => 1, 'price' => 200000]);
        Profit::create(['transaction_id' => $t->id, 'total' => 10000]);
        $this->travelTo('2026-12-31 12:00:00');
        app(AutoJournalService::class)->syncAll('2026-01-01', '2026-12-31');

        $this->assertSame($c->id, (int) $detail->fresh()->consignor_id);
        $this->assertSame(190000, (int) $detail->fresh()->consignment_cost);
        $this->assertSame(0, $this->bal('41100'));        // bukan penjualan barang koperasi
        $this->assertSame(-190000, $this->bal('21101'));  // hutang ke penitip
        $this->assertSame(-10000, $this->bal('42101'));   // komisi koperasi
        $this->assertSame(0, $this->bal('51100'));        // tanpa HPP
        $this->assertSame(200000, $this->bal('11104'));

        $this->actingAs($user)->get(route('consignments.show', [$c, 'from' => '2026-11-01', 'to' => '2026-11-30']))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Dashboard/Consignment/Show')->where('sales.0.qty', 2)->where('sales.0.payment', 190000)->where('nextNumber', '01/IP-NAP/XII/26'));

        $this->actingAs($user)->post(route('consignments.payments.store', $c), ['number' => '30/IP-NAP/XII/26', 'date' => '2026-12-03', 'period_from' => '2026-11-01', 'period_to' => '2026-11-30'])->assertSessionHasNoErrors();
        $payment = ConsignmentPayment::firstOrFail();
        $this->assertSame(190000, $payment->total);
        $this->assertSame(30, $payment->seq);
        $this->actingAs($user)->get(route('consignments.payments.print', $payment))->assertOk();

        $this->actingAs($user)->post(route('consignments.payments.pay', $payment), ['paid_at' => '2026-12-04', 'cash_account' => '11102'])->assertSessionHasNoErrors();
        app(AutoJournalService::class)->flushDirty();
        $this->assertSame(0, $this->bal('21101'));
        $this->assertSame(-190000, $this->bal('11102'));
    }

    public function test_returned_consigned_goods_reduce_payable_commission_and_next_payment(): void
    {
        $user = $this->user();
        $wh = Warehouse::factory()->create(['name' => 'Toko']);
        $c = Consignor::create(['name' => 'Penitip A']);
        $p = $this->consigned($c);
        $own = Product::create(['title' => 'Susu', 'barcode' => 'OWN-1', 'sku' => 'OWN-1', 'category_id' => $p->category_id, 'buy_price' => 2000, 'sell_price' => 3000, 'stock' => 0, 'tax_rate' => 0]);

        $this->travelTo('2026-11-05 10:00:00');
        $t = Transaction::create(['cashier_id' => $user->id, 'warehouse_id' => $wh->id, 'invoice' => 'TRX-JUAL', 'cash' => 303000, 'change' => 0,
            'discount' => 0, 'grand_total' => 303000, 'payment_method' => 'cash', 'payment_status' => 'paid']);
        $d = $t->details()->create(['product_id' => $p->id, 'qty' => 3, 'conversion_factor' => 1, 'price' => 300000]);
        $o = $t->details()->create(['product_id' => $own->id, 'qty' => 1, 'conversion_factor' => 1, 'price' => 3000, 'stock_cost' => 2000]);
        Profit::create(['transaction_id' => $t->id, 'total' => 15000]);
        Profit::create(['transaction_id' => $t->id, 'total' => 1000]);
        // Harga titip berubah sesudah terjual: retur tetap memakai harga titip saat penjualan.
        $p->update(['buy_price' => 99000]);

        $return = function (string $code, string $at, array $items) use ($t, $user) {
            $total = array_sum(array_column($items, 2));
            $r = SalesReturn::create(['code' => $code, 'transaction_id' => $t->id, 'cashier_id' => $user->id, 'status' => 'completed', 'return_type' => 'refund_cash',
                'refund_amount' => $total, 'credited_amount' => 0, 'total_return_amount' => $total, 'completed_at' => $at]);
            foreach ($items as [$detail, $qty, $sub, $restock]) {
                $r->items()->create(['transaction_detail_id' => $detail->id, 'product_id' => $detail->product_id, 'qty_sold' => $detail->qty, 'qty_returned_before' => 0, 'qty_return' => $qty,
                    'unit_price' => intdiv($sub, $qty), 'subtotal' => $sub, 'return_reason' => 'salah', 'restock_to_inventory' => $restock]);
            }
        };
        $return('RTR-1', '2026-11-20 10:00:00', [[$d, 1, 100000, true], [$o, 1, 3000, true]]);
        $return('RTR-2', '2026-12-02 10:00:00', [[$d, 1, 100000, false]]);

        $this->travelTo('2026-12-31 12:00:00');
        app(AutoJournalService::class)->syncAll('2026-01-01', '2026-12-31');
        $balances = fn () => collect(['21101', '42101', '41109', '11104', '11501', '51100'])->mapWithKeys(fn ($a) => [$a => $this->bal($a)])->all();
        // Tersisa 1 titipan terjual; hanya barang koperasi yang masuk retur penjualan dan kembali ke persediaan.
        $this->assertSame(['21101' => -95000, '42101' => -5000, '41109' => 3000, '11104' => 100000, '11501' => 0, '51100' => 0], $balances());

        $show = fn (string $from, string $to) => $this->actingAs($user)->get(route('consignments.show', [$c, 'from' => $from, 'to' => $to]))->assertOk();
        $show('2026-11-01', '2026-11-30')->assertInertia(fn (Assert $page) => $page->has('sales', 1)->where('sales.0.qty', 2)->where('sales.0.returned', 1)
            ->where('sales.0.sales', 200000)->where('sales.0.payment', 190000)->where('summary.owed', 95000)->where('summary.sales', 100000)->where('summary.balance', 95000));
        $show('2026-12-01', '2026-12-31')->assertInertia(fn (Assert $page) => $page->where('sales.0.qty', -1)->where('sales.0.payment', -95000));

        $pay = fn (string $from, string $to) => $this->post(route('consignments.payments.store', $c), ['date' => '2026-12-31', 'period_from' => $from, 'period_to' => $to]);
        $pay('2026-12-01', '2026-12-31')->assertSessionHasErrors('period_from');
        $pay('2026-11-01', '2026-12-31')->assertSessionHasNoErrors();
        $payment = ConsignmentPayment::sole();
        $this->assertSame([95000, 100000], [(int) $payment->total, (int) $payment->sales_total]);
        $this->post(route('consignments.payments.pay', $payment), ['paid_at' => '2026-12-31', 'cash_account' => '11104'])->assertSessionHasNoErrors();
        app(AutoJournalService::class)->flushDirty();
        $this->assertSame([0, 5000], [$this->bal('21101'), $this->bal('11104')]);
    }

    public function test_opname_difference_of_consigned_goods_is_not_journaled_as_inventory(): void
    {
        $c = Consignor::create(['name' => 'Penitip A']);
        $p = $this->consigned($c);
        $own = Product::create(['title' => 'Susu', 'barcode' => 'OWN-1', 'sku' => 'OWN-1', 'category_id' => $p->category_id, 'buy_price' => 2000, 'sell_price' => 3000, 'stock' => 0, 'tax_rate' => 0]);
        $opname = function (string $code, array $items) {
            $so = StockOpname::create(['code' => $code, 'status' => 'finalized', 'finalized_at' => now(), 'created_by' => User::factory()->create()->id]);
            foreach ($items as [$product, $diff, $cost]) {
                $so->items()->create(['product_id' => $product->id, 'system_stock' => 10, 'physical_stock' => 10 + $diff, 'difference' => $diff, 'stock_cost' => $cost]);
            }
            app(AutoJournalService::class)->syncOpname($so->id);

            return JournalEntry::where('auto_key', "so:{$so->id}")->count();
        };

        $this->assertSame(0, $opname('SO-1', [[$p, -2, 190000]]) + $opname('SO-3', [[$p, 1, null]]));
        $this->assertSame(1, $opname('SO-2', [[$p, -2, 190000], [$own, -3, 6000]]));
        $this->assertSame([6000, -6000, 0], [$this->bal('51105'), $this->bal('11501'), $this->bal('21101')]);
    }

    public function test_kantin_invoice_totals_and_payment_journal(): void
    {
        $user = $this->user();
        $this->actingAs($user)->post(route('accounting.kantin.invoices.store'), [
            'number' => '40/BC-KKJ/X/2026', 'date' => '2026-10-26', 'period_from' => '2026-10-19', 'period_to' => '2026-10-23',
            'sales' => 3546000, 'fee_percent' => 10, 'deductions' => [['label' => 'Potongan hutang kantin 2025', 'amount' => 450000]],
        ])->assertSessionHasNoErrors();
        $inv = KantinInvoice::firstOrFail();
        $this->assertSame(2741400, $inv->total); // 3.546.000 − 10% − 450.000
        $this->actingAs($user)->get(route('accounting.kantin.invoices.print', $inv))->assertOk();

        $this->actingAs($user)->post(route('accounting.kantin.invoices.pay', $inv), ['paid_at' => '2026-10-27', 'cash_account' => '11102'])->assertSessionHasNoErrors();
        app(AutoJournalService::class)->flushDirty();
        $this->assertSame(3191400, $this->bal('21104'));  // bagian penjaga dilunasi (debit)
        $this->assertSame(-450000, $this->bal('11205'));  // potongan mengurangi piutang ibu kantin
        $this->assertSame(-2741400, $this->bal('11102'));

        $this->actingAs($user)->get(route('accounting.kantin', ['year' => 2026]))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('invoices', 1)->where('nextInvoiceNumber', '41/BC-KKJ/XII/2026'));
    }
}
