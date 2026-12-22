<?php

namespace Tests\Feature\Inventory;

use App\Models\Category;
use App\Models\Customer;
use App\Models\GoodsReceiving;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\Receivable;
use App\Models\Setting;
use App\Models\StockMutation;
use App\Models\Transaction;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Accounting\AutoJournalService;
use App\Services\Accounting\ReportService;
use App\Services\Cooperative\PayrollReceivableService;
use App\Services\Inventory\IposSalesImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Penjualan kasir iPos (dump COPY) -> transaksi kasir, cara bayar, piutang, voucher SHU, stok & penerimaan barang. */
class IposSalesImportTest extends TestCase
{
    use RefreshDatabase;

    private function product(string $sku, int $buy, int $sell): Product
    {
        $cat = Category::firstOrCreate(['name' => 'Umum'], ['description' => 'Umum', 'image' => '']);
        $p = Product::create(['title' => 'Barang '.$sku, 'barcode' => $sku, 'sku' => $sku, 'category_id' => $cat->id,
            'buy_price' => $buy, 'sell_price' => $sell, 'stock' => 0, 'tax_rate' => 0]);
        $unit = Unit::firstOrCreate(['name' => 'Pieces'], ['short_name' => 'pcs']);
        $p->units()->attach($unit->id, ['is_base' => true, 'conversion_factor' => 1, 'buy_price' => $buy, 'sell_price' => $sell]);

        return $p;
    }

    private function dump(): string
    {
        $copy = fn (string $table, array $cols, array $rows) => "COPY public.{$table} (".implode(', ', $cols).") FROM stdin;\n"
            .implode('', array_map(fn ($r) => implode("\t", array_map(fn ($v) => $v ?? '\\N', $r))."\n", $rows))."\\.\n\n";
        $hd = ['notransaksi', 'tanggal', 'tipe', 'kodesupel', 'subtotal', 'potnomfaktur', 'totalakhir', 'jmltunai', 'jmlkredit', 'jmldebit', 'jmlkk', 'byr_debit_bank'];
        $sql = "-- dump uji\n"
            .$copy('tbl_ikhd', $hd, [
                ['0001/KSR/UTM/0126', '2026-01-05 09:00:00', 'KSR', 'UMUM', '10000', '0', '10000', '20000', '0', '0', '0', null],
                ['0002/KSR/UTM/0126', '2026-01-06 10:00:00', 'KSR', '199001012020011001', '5000', '0', '5000', '0', '5000', '0', '0', null],
                ['0003/KSR/UTM/0126', '2026-01-07 11:00:00', 'KSR', 'PL0001', '28000', '0', '28000', '0', '8000', '20000', '0', 'QR'],
                ['0004/KSR/UTM/0126', '2026-01-08 12:00:00', 'KSR', '199001012020011001', '3000', '0', '3000', '0', '0', '3000', '0', 'VC / SHU'],
                ['0001/IK/UTM/0126', '2026-01-09 12:00:00', 'IK', null, '900', '0', '900', '0', '0', '0', '0', null],
            ])
            .$copy('tbl_ikdt', ['notransaksi', 'nobaris', 'kodeitem', 'jumlah', 'satuan', 'harga', 'total'], [
                ['0001/KSR/UTM/0126', '1', 'A1', '10.000', 'PCS', '1000', '10000'],
                ['0002/KSR/UTM/0126', '1', 'A1', '5.000', 'PCS', '1000', '5000'],
                ['0003/KSR/UTM/0126', '1', 'B1', '2.000', 'DUS', '14000', '28000'],
                ['0004/KSR/UTM/0126', '1', 'A1', '3.000', 'PCS', '1000', '3000'],
            ])
            .$copy('tbl_itemsatuanjml', ['iddetail', 'kodeitem', 'satuan', 'jumlahkonv'], [['x', 'B1', 'DUS', '10.000']])
            .$copy('tbl_supel', ['kode', 'tipe', 'nama'], [['PL0001', 'PL', 'Toko Umum Sejahtera'], ['UMUM', 'PL', 'Pelanggan Umum Kasir']]);
        $path = tempnam(sys_get_temp_dir(), 'ipos').'.sql';
        file_put_contents($path, $sql);

        return $path;
    }

    public function test_ipos_sales_become_cashier_transactions_with_payments_receivables_and_stock(): void
    {
        Setting::set(AutoJournalService::FROM_KEY, '2026-01-01');
        $this->travelTo('2026-12-31 12:00:00');
        $user = User::factory()->create();
        $wh = Warehouse::factory()->create();
        $a = $this->product('A1', 600, 1000);
        $b = $this->product('B1', 800, 1500);
        $a->update(['stock' => 30]);
        $a->warehouses()->attach($wh->id, ['stock' => 30]);
        $employee = Customer::create(['name' => 'Pegawai Satu', 'nip' => '199001012020011001', 'employee_type' => 'pns', 'no_telp' => '0', 'address' => '-']);
        $shop = Customer::create(['name' => 'Toko Umum Sejahtera', 'no_telp' => '0', 'address' => '-']);
        $po = PurchaseOrder::create(['document_number' => 'IPOS-PO-1', 'status' => 'completed', 'warehouse_id' => $wh->id]);
        $gr = GoodsReceiving::create(['purchase_order_id' => $po->id, 'document_number' => 'IPOS-GR-1', 'received_at' => '2026-01-02 08:00:00', 'warehouse_id' => $wh->id]);
        $gr->items()->create(['product_id' => $b->id, 'qty_received' => 50]);

        $service = app(IposSalesImportService::class);
        $data = $service->load($this->dump(), 2026);
        $this->assertCount(4, $data['sales']);
        $this->assertSame(['IK' => 1], $data['skipped_types']);

        $stats = $service->apply($data, $wh->id, $user->id);
        $this->assertSame(4, $stats['sales']);
        $this->assertSame(1, $stats['receivings']);
        $this->assertSame(1, $stats['potong_gaji']);
        $this->assertSame(1, $stats['pay_later']);
        $this->assertSame(1, $stats['voucher']);

        $cash = Transaction::where('invoice', '0001/KSR/UTM/0126')->sole();
        $this->assertSame(['cash', 'paid', 20000, 10000], [$cash->payment_method, $cash->payment_status, (int) $cash->cash, (int) $cash->change]);
        $this->assertSame('2026-01-05 09:00:00', $cash->created_at->format('Y-m-d H:i:s'));
        $credit = Transaction::where('invoice', '0002/KSR/UTM/0126')->sole();
        $this->assertSame([PayrollReceivableService::POTONG_GAJI, 'unpaid', $employee->id], [$credit->payment_method, $credit->payment_status, $credit->customer_id]);
        $this->assertSame(PayrollReceivableService::POTONG_GAJI, Receivable::where('transaction_id', $credit->id)->sole()->source);
        $split = Transaction::where('invoice', '0003/KSR/UTM/0126')->with('tenders')->sole();
        $this->assertSame('split', $split->payment_method);
        $this->assertSame($shop->id, $split->customer_id);
        $this->assertEqualsCanonicalizing(['pay_later', 'qris_manual'], $split->tenders->pluck('method')->all());
        $this->assertSame(8000, (int) Receivable::where('transaction_id', $split->id)->sole()->total);
        $voucher = Transaction::where('invoice', '0004/KSR/UTM/0126')->sole();
        $this->assertSame([0, 3000], [(int) $voucher->grand_total, (int) $voucher->customer_voucher_discount]);

        // Stok: A1 30 - 10 - 5 - 3; B1 +50 (penerimaan 2 Jan) - 2 dus x 10.
        $this->assertSame(12, (int) $a->fresh()->stock);
        $this->assertSame(12, (int) $a->warehouses()->first()->pivot->stock);
        $this->assertSame(30, (int) $b->fresh()->stock);
        $out = StockMutation::where('product_id', $b->id)->where('reference_type', 'transaction')->sole();
        $this->assertSame([20, 50, 30], [$out->qty, $out->stock_before, $out->stock_after]);

        // Jurnal kasir dari transaksi hasil impor.
        app(AutoJournalService::class)->syncAll('2026-01-01', '2026-12-31');
        $bal = fn (string $code) => app(ReportService::class)->accountBalance($code, '2026-12-31');
        $this->assertSame(10000, $bal('11104'));
        $this->assertSame(5000, $bal('11204'));
        $this->assertSame(8000, $bal('11206'));
        $this->assertSame(20000, $bal('11102'));
        $this->assertSame(3000, $bal('21130'));
        $this->assertSame(-46000, $bal('41100'));
        $this->assertSame(18 * 600 + 20 * 800, $bal('51100'));

        // Dijalankan ulang: tidak dobel.
        $again = $service->apply($service->load($this->dump(), 2026), $wh->id, $user->id);
        $this->assertSame([0, 4, 0], [$again['sales'], $again['skipped_existing'], $again['receivings']]);
        $this->assertSame(4, Transaction::count());
        $this->assertSame(12, (int) $a->fresh()->stock);
    }

    public function test_split_never_exceeds_total(): void
    {
        $p = IposSalesImportService::split(['total' => 10000, 'credit' => 7000, 'debit' => 5000, 'card' => 0, 'bank' => 'QR', 'cash_received' => 0]);
        $this->assertSame(['voucher' => 0, 'credit' => 7000, 'debit' => 3000, 'card' => 0, 'cash' => 0], $p);
    }
}
