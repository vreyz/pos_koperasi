<?php

namespace Tests\Feature\Inventory;

use App\Models\Category;
use App\Models\Product;
use App\Models\StockMutation;
use App\Models\Warehouse;
use App\Services\Inventory\OpnameAnchorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

/** Stock opname fisik 30 Juni jadi patokan: saldo awal dihitung mundur, sesudahnya mutasi biasa. */
class OpnameAnchorTest extends TestCase
{
    use RefreshDatabase;

    private Warehouse $wh;

    private function product(string $sku): Product
    {
        $cat = Category::firstOrCreate(['name' => 'Umum'], ['description' => 'Umum', 'image' => '']);
        $p = Product::create(['title' => 'Barang '.$sku, 'barcode' => $sku, 'sku' => $sku, 'category_id' => $cat->id, 'buy_price' => 1000, 'sell_price' => 1500, 'stock' => 0, 'tax_rate' => 0]);
        $p->warehouses()->attach($this->wh->id, ['stock' => 0]);

        return $p;
    }

    private function mut(Product $p, string $ref, string $type, int $qty, string $at): void
    {
        (new StockMutation)->forceFill(['product_id' => $p->id, 'warehouse_id' => $this->wh->id, 'reference_type' => $ref, 'mutation_type' => $type,
            'qty' => $qty, 'stock_before' => 0, 'stock_after' => 0, 'created_at' => $at, 'updated_at' => $at])->save();
        $p->increment('stock', $type === 'in' ? $qty : -$qty);
    }

    private function file(array $rows): string
    {
        $ss = new Spreadsheet;
        $sheet = $ss->getActiveSheet();
        $sheet->setCellValue('F2', 'LAPORAN ITEM OPNAME');
        $sheet->fromArray([null, null, 'No.', 'Kode Item', null, null, 'Keterangan', null, null, null, null, null, 'Rak', 'Awal (31/5/2026)', null, 'Masuk', 'Keluar', null, 'Akhir', null, null, 'Fisik (30/6/2026)'], null, 'A15');
        $r = 20;
        foreach ($rows as $i => [$code, $fisik]) {
            $sheet->setCellValueExplicit('D'.$r, $code, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
            $sheet->setCellValue('C'.$r, $i + 1);
            $sheet->setCellValue('G'.$r, 'Barang '.$code);
            if ($fisik !== null) {
                $sheet->setCellValue('V'.$r, $fisik);
            }
            $r += 2;
        }
        $path = tempnam(sys_get_temp_dir(), 'so').'.xlsx';
        (new Xlsx($ss))->save($path);

        return $path;
    }

    public function test_physical_count_anchors_stock_and_back_calculates_opening(): void
    {
        $this->wh = Warehouse::factory()->create();
        $a = $this->product('0001'); // saldo awal 5, jual 40, beli 10 sebelum opname -> minus; fisik 7
        $this->mut($a, 'opening_balance', 'in', 5, '2026-01-01 00:00:00');
        $this->mut($a, 'goods_receiving', 'in', 10, '2026-02-01 10:00:00');
        $this->mut($a, 'transaction', 'out', 40, '2026-03-01 10:00:00');
        $this->mut($a, 'transaction', 'out', 3, '2026-07-05 10:00:00'); // sesudah opname: mutasi biasa
        $b = $this->product('0002'); // beli 20, jual 5, fisik kosong (0) -> saldo awal 0, selisih 15 keluar saat opname
        $this->mut($b, 'goods_receiving', 'in', 20, '2026-02-01 10:00:00');
        $this->mut($b, 'transaction', 'out', 5, '2026-03-01 10:00:00');
        $c = $this->product('0003'); // tidak ada di laporan: tidak diubah
        $this->mut($c, 'opening_balance', 'in', 4, '2026-01-01 00:00:00');

        $service = app(OpnameAnchorService::class);
        $data = $service->read($this->file([['0001', 7], ['0002', null], ['9999', 1]]));
        $this->assertSame('2026-06-30', $data['date']);
        $this->assertSame(['0001' => 7, '0002' => 0], $data['counts']);
        $this->assertSame(1, $data['unmatched']);

        $preview = $service->anchor($data['counts'], $data['date'], $this->wh->id, false);
        $this->assertSame(1, $preview['negative_old']);
        $this->assertSame(-28, (int) $a->fresh()->stock); // pratinjau tidak mengubah apa pun

        $stats = $service->anchor($data['counts'], $data['date'], $this->wh->id, true);
        $this->assertSame(37 + 0, $stats['opening_new']); // 7 - (10 - 40) = 37
        $this->assertSame(15, $stats['adjust_qty']);
        $this->assertSame(0, $stats['negative_new']);

        $this->assertSame(4, (int) $a->fresh()->stock); // 7 di 30/6, lalu jual 3
        $this->assertSame(4, (int) $a->warehouses()->first()->pivot->stock);
        $this->assertSame(37, (int) StockMutation::where('product_id', $a->id)->where('reference_type', 'opening_balance')->sole()->qty);
        $last = StockMutation::where('product_id', $a->id)->orderByDesc('created_at')->first();
        $this->assertSame([7, 4], [$last->stock_before, $last->stock_after]);
        $this->assertSame(0, (int) $b->fresh()->stock);
        $adj = StockMutation::where('product_id', $b->id)->where('reference_type', 'stock_opname')->sole();
        $this->assertSame(['out', 15, '2026-06-30 23:59:59'], [$adj->mutation_type, $adj->qty, $adj->created_at->format('Y-m-d H:i:s')]);
        $this->assertSame(4, (int) $c->fresh()->stock);

        // Diulang: hasil sama.
        $service->anchor($data['counts'], $data['date'], $this->wh->id, true);
        $this->assertSame(4, (int) $a->fresh()->stock);
        $this->assertSame(1, StockMutation::where('reference_type', 'stock_opname')->count());
        $this->assertSame(1, StockMutation::where('product_id', $a->id)->where('reference_type', 'opening_balance')->count());
    }
}
