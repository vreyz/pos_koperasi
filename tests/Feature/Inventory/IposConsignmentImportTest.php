<?php

namespace Tests\Feature\Inventory;

use App\Models\Category;
use App\Models\ConsignmentMovement;
use App\Models\ConsignmentPayment;
use App\Models\Consignor;
use App\Models\Product;
use App\Models\StockMutation;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Consignment\ConsignmentService;
use App\Services\Consignment\DocumentNumber;
use App\Services\Inventory\IposConsignmentImportService;
use App\Services\Inventory\IposSalesImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Titipan iPos (KI/RKI/BHKI): barang ditandai, stok, harga titip saat terjual, dan pembayaran penitip. */
class IposConsignmentImportTest extends TestCase
{
    use RefreshDatabase;

    private Warehouse $wh;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->wh = Warehouse::factory()->create();
        $this->user = User::factory()->create();
    }

    private function product(string $sku, int $buy, int $sell): Product
    {
        $cat = Category::firstOrCreate(['name' => 'Umum'], ['description' => 'Umum', 'image' => '']);
        $p = Product::create(['title' => 'Barang '.$sku, 'barcode' => $sku, 'sku' => $sku, 'category_id' => $cat->id, 'buy_price' => $buy, 'sell_price' => $sell, 'stock' => 0, 'tax_rate' => 0]);
        $p->warehouses()->attach($this->wh->id, ['stock' => 0]);

        return $p;
    }

    private function sale(string $invoice, string $at, array $lines): Transaction
    {
        $total = array_sum(array_map(fn ($l) => $l[1] * $l[2], $lines));
        $t = (new Transaction)->forceFill(['cashier_id' => $this->user->id, 'warehouse_id' => $this->wh->id, 'invoice' => $invoice, 'cash' => $total, 'change' => 0, 'discount' => 0,
            'grand_total' => $total, 'payment_method' => 'cash', 'payment_status' => 'paid', 'note' => IposSalesImportService::NOTE, 'created_at' => $at, 'updated_at' => $at]);
        $t->save();
        foreach ($lines as [$p, $qty, $price]) {
            $t->details()->create(['product_id' => $p->id, 'qty' => $qty, 'conversion_factor' => 1, 'base_unit_price' => $price, 'unit_price' => $price, 'price' => $qty * $price]);
            $t->profits()->create(['total' => $qty * ($price - $p->buy_price)]);
            (new StockMutation)->forceFill(['product_id' => $p->id, 'warehouse_id' => $this->wh->id, 'reference_type' => 'transaction', 'reference_id' => $t->id, 'mutation_type' => 'out',
                'qty' => $qty, 'stock_before' => 0, 'stock_after' => 0, 'created_at' => $at, 'updated_at' => $at])->save();
            $p->decrement('stock', $qty);
        }

        return $t;
    }

    private function dump(): string
    {
        $copy = fn (string $table, array $cols, array $rows) => "COPY public.{$table} (".implode(', ', $cols).") FROM stdin;\n"
            .implode('', array_map(fn ($r) => implode("\t", array_map(fn ($v) => $v ?? '\\N', $r))."\n", $rows))."\\.\n\n";
        $sql = $copy('tbl_item', ['kodeitem', 'konsinyasi'], [['R1', 'Y'], ['R2', 'Y'], ['X1', 'Y'], ['T1', 'N']])
            .$copy('tbl_supel', ['kode', 'tipe', 'nama'], [['SUP1', 'SU', 'Roti Contoh'], ['SUP2', 'SU', 'Penitip Lama']])
            .$copy('tbl_imhd', ['notransaksi', 'tanggal', 'tipe', 'kodesupel'], [
                ['0001/KIN/UTM/0126', '2026-01-07 08:00:00', 'KI', 'SUP1'],
                ['0001/RKI/UTM/0126', '2026-01-14 08:00:00', 'RKI', 'SUP1'],
                ['0002/KIN/UTM/0726', '2026-07-01 08:00:00', 'KI', 'SUP1'],
                ['0003/KIN/UTM/0726', '2026-07-02 08:00:00', 'KI', 'SUP2'],
                ['0009/BLN/UTM/0126', '2026-01-07 08:00:00', 'BL', 'SUP1'],
            ])
            // R1 dua baris di satu dokumen; harga 5.000 dengan potongan 10% = bersih 4.500
            .$copy('tbl_imdt', ['iddetail', 'notransaksi', 'kodeitem', 'jumlah', 'satuan', 'harga', 'potongan', 'total'], [
                ['a', '0001/KIN/UTM/0126', 'R1', '6.000', 'PCS', '5000', '10', '27000'],
                ['b', '0001/KIN/UTM/0126', 'R1', '4.000', 'PCS', '4500', '0', '18000'],
                ['c', '0001/RKI/UTM/0126', 'R1', '3.000', 'PCS', '4500', '0', '13500'],
                ['d', '0002/KIN/UTM/0726', 'R1', '5.000', 'PCS', '4950', '0', '24750'],
                ['e', '0003/KIN/UTM/0726', 'R2', '2.000', 'PCS', '9000', '0', '18000'],
                ['f', '0009/BLN/UTM/0126', 'T1', '9.000', 'PCS', '1000', '0', '9000'],
            ])
            .$copy('tbl_itemsatuanjml', ['kodeitem', 'satuan', 'jumlahkonv'], [['R1', 'PCS', '1.000']])
            .$copy('tbl_byrhutanghd', ['notransaksi', 'tanggal', 'tipe', 'kodesupel', 'totalbayar', 'carabayar'], [['0001/HKI/UTM/0126', '2026-01-14 09:00:00', 'BHKI', 'SUP1', '31500.000', 'TN']])
            .$copy('tbl_byrhutangitem', ['iddetail', 'iddetailitem', 'notransaksi', 'kodeitem', 'jmlretur', 'jmllaku'], [
                ['1', 'a', '0001/HKI/UTM/0126', 'R1', '0.000', '6.000'], ['2', 'b', '0001/HKI/UTM/0126', 'R1', '3.000', '1.000'],
            ]);
        $path = tempnam(sys_get_temp_dir(), 'ipos').'.sql';
        file_put_contents($path, $sql);

        return $path;
    }

    public function test_consigned_goods_are_marked_with_stock_cost_and_payments(): void
    {
        $old = Consignor::create(['name' => 'Penitip Lama']);
        $r1 = $this->product('R1', 4950, 5500);
        $r2 = $this->product('R2', 9000, 10000);
        $x1 = $this->product('X1', 0, 15000);
        $t1 = $this->product('T1', 1000, 2000);
        $jan = $this->sale('J1', '2026-01-10 10:00:00', [[$t1, 1, 2000], [$r1, 7, 5000]]);
        $jul = $this->sale('J2', '2026-07-05 10:00:00', [[$r1, 4, 5500], [$r2, 1, 10000]]);
        $this->assertSame(-11, (int) $r1->fresh()->stock);

        $service = app(IposConsignmentImportService::class);
        $data = $service->load($this->dump(), 2026);
        $service->run($data, $this->wh->id, $this->user->id, [], null, false);
        $this->assertSame([0, 0, 1], [ConsignmentMovement::count(), ConsignmentPayment::count(), Consignor::count()], 'pratinjau tidak menyimpan');

        $result = $service->run($data, $this->wh->id, $this->user->id, [], null, true);
        $this->assertSame(['Barang X1'], $result['unowned']);
        $this->assertSame([2, 1, 2, 17, 3], [$result['stats']['marked'], $result['stats']['consignors_new'], $result['stats']['negative_before'], $result['stats']['qty_in'], $result['stats']['qty_out']]);
        // 10 titip - 3 retur + 5 titip - 11 terjual = 1
        $this->assertSame([1, 1, -1], [(int) $r1->fresh()->stock, (int) $r2->fresh()->stock, (int) $t1->fresh()->stock]);
        $this->assertSame($old->id, $r2->fresh()->consignor_id);
        $this->assertNull($x1->fresh()->consignor_id);

        // harga titip sesuai saat terjual: Januari 4.500, Juli 4.950
        $this->assertSame([0, 31500], $jan->details()->orderBy('id')->pluck('consignment_cost')->map(fn ($v) => (int) $v)->all());
        $this->assertSame([19800, 9000], $jul->details()->orderBy('id')->pluck('consignment_cost')->map(fn ($v) => (int) $v)->all());
        $this->assertSame([1000, 3500], $jan->profits()->orderBy('id')->pluck('total')->map(fn ($v) => (int) $v)->all());

        $pay = ConsignmentPayment::sole();
        $this->assertSame(['paid', '11104', 31500, '2026-01-07'], [$pay->status, $pay->cash_account, $pay->total, $pay->period_from->toDateString()]);
        $this->assertSame(31500, array_sum(array_column($pay->items, 'payment')));
        $this->assertSame('01/IP-NAP/XII/26', DocumentNumber::next('consignment', '2026-12-01'), 'nomor iPos tidak mengganggu urutan');
        $this->assertSame(19800, app(ConsignmentService::class)->balances()[$pay->consignor_id]['balance']);

        $again = $service->run($data, $this->wh->id, $this->user->id, [], null, true)['stats'];
        $this->assertSame([0, 0, 4, 1], [$again['moves_in'], $again['payments'], $again['moves_skipped'], $again['payments_skipped']]);
        $this->assertSame(1, (int) $r1->fresh()->stock);
    }

    public function test_physical_count_stays_the_anchor_and_owner_can_be_given(): void
    {
        $r1 = $this->product('R1', 4950, 5500);
        $this->product('R2', 9000, 10000);
        $x1 = $this->product('X1', 0, 15000);
        $this->sale('J1', '2026-01-10 10:00:00', [[$r1, 7, 5000]]);
        $this->sale('J2', '2026-07-05 10:00:00', [[$r1, 4, 5500]]);
        $owner = Consignor::create(['name' => 'Penitip X']);

        $service = app(IposConsignmentImportService::class);
        // fisik 30 Juni = 2: saldo awal 2 (10 - 3 - 7 = 0 dari mutasi), lalu + 5 - 4
        $result = $service->run($service->load($this->dump(), 2026), $this->wh->id, $this->user->id, ['X1' => $owner->id], ['date' => '2026-06-30', 'counts' => ['R1' => 2]], true);
        $this->assertSame(3, (int) $r1->fresh()->stock);
        $this->assertSame([], $result['unowned']);
        $this->assertSame($owner->id, $x1->fresh()->consignor_id);
    }
}
