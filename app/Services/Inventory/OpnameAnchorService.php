<?php

namespace App\Services\Inventory;

use App\Models\ConsignmentMovement;
use App\Models\Product;
use App\Models\ProductWarehouse;
use App\Models\StockMutation;
use App\Services\Cooperative\SpreadsheetReader;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Stock opname fisik sebagai patokan stok (laporan "Item Opname" iPos: Kode Item ... Fisik (dd/mm/yyyy)).
 *
 * Stok per tanggal opname = hasil hitung fisik. Sebelum tanggal itu stok dihitung mundur:
 * saldo awal = fisik − (masuk − keluar) sejak saldo awal s.d. tanggal opname. Bila hasilnya minus
 * (lebih banyak barang tercatat masuk daripada yang terjual + terhitung), saldo awal = 0 dan selisihnya
 * dicatat sebagai penyesuaian opname pada tanggal opname. Sesudah tanggal opname stok mengikuti mutasi biasa.
 * Kolom Fisik kosong = 0. Barang yang tidak ada di laporan tidak diubah.
 */
class OpnameAnchorService
{
    public const NOTE = 'Penyesuaian stock opname fisik';

    public function __construct(private readonly SpreadsheetReader $reader) {}

    /**
     * @return array{date: ?string, counts: array<string, int>, unmatched: int}
     */
    public function read(string $path): array
    {
        $sheet = $this->reader->readSheet($path, null);
        $header = null;
        $col = [];
        $date = null;
        foreach ($sheet as $n => $row) {
            foreach ($row as $i => $cell) {
                $label = SpreadsheetReader::label($cell);
                if ($label === 'kode item') {
                    $col['code'] = $i;
                }
                if (str_starts_with($label, 'fisik')) {
                    $col['count'] = $i;
                    if (preg_match('#(\d{1,2})/(\d{1,2})/(\d{4})#', (string) $cell, $m)) {
                        $date = sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]);
                    }
                }
            }
            if (isset($col['code'], $col['count'])) {
                $header = $n;
                break;
            }
            $col = [];
        }
        if ($header === null) {
            throw new RuntimeException('Kolom "Kode Item" dan "Fisik" tidak ditemukan.');
        }
        $skus = Product::pluck('sku')->map(fn ($s) => (string) $s)->flip();
        $counts = [];
        $unmatched = 0;
        foreach ($sheet as $n => $row) {
            $code = trim((string) ($row[$col['code']] ?? ''));
            if ($n <= $header || $code === '' || ! is_numeric($row[$col['code'] - 1] ?? null)) {
                continue; // baris data diawali nomor urut di kolom sebelum Kode Item
            }
            if (! isset($skus[$code])) {
                $unmatched++;

                continue;
            }
            $counts[$code] = (int) round((float) ($row[$col['count']] ?? 0));
        }

        return ['date' => $date, 'counts' => $counts, 'unmatched' => $unmatched];
    }

    /**
     * Hitung tanpa menyimpan (atau simpan bila $apply).
     *
     * @param  array<string, int>  $counts  kode item => qty fisik
     * @return array<string, int>
     */
    public function anchor(array $counts, string $date, int $warehouseId, bool $apply, ?int $userId = null, string $openingDate = '2026-01-01'): array
    {
        $end = Carbon::parse($date)->endOfDay();
        $stats = ['products' => 0, 'changed' => 0, 'opening_old' => 0, 'opening_new' => 0, 'opening_value_new' => 0, 'adjust_out' => 0,
            'adjust_qty' => 0, 'stock_old' => 0, 'stock_new' => 0, 'negative_old' => 0, 'negative_new' => 0];
        $products = Product::whereIn('sku', array_keys($counts))->get()->keyBy(fn ($p) => (string) $p->sku);

        $run = function () use ($counts, $products, $end, $warehouseId, $apply, $userId, $openingDate, &$stats) {
            $consignmentOpenings = ConsignmentMovement::where('note', OpeningStockImportService::CONSIGNMENT_NOTE)->get()->keyBy('product_id');
            foreach ($counts as $sku => $physical) {
                $product = $products[$sku];
                if ($product->is_kantin) {
                    continue; // stok barang kantin tidak dihitung
                }
                $muts = StockMutation::where('product_id', $product->id)->orderBy('created_at')->orderBy('id')->get();
                $isOpening = fn ($m) => $m->reference_type === OpeningStockImportService::REFERENCE
                    || ($m->reference_type === 'consignment' && $m->reference_id === $consignmentOpenings->get($product->id)?->id)
                    || ($m->reference_type === 'stock_opname' && $m->notes === self::NOTE);
                $signed = fn ($m) => $m->mutation_type === 'in' ? (int) $m->qty : -(int) $m->qty;
                $opening = $muts->filter(fn ($m) => $m->reference_type === OpeningStockImportService::REFERENCE
                    || ($m->reference_type === 'consignment' && $m->reference_id === $consignmentOpenings->get($product->id)?->id))->sum($signed);
                $others = $muts->reject($isOpening);
                $netBefore = $others->filter(fn ($m) => $m->created_at <= $end)->sum($signed);
                $netTotal = $others->sum($signed);
                $newOpening = max(0, $physical - $netBefore);
                $adjust = $newOpening - ($physical - $netBefore); // > 0: barang hilang/selisih kurang saat opname
                $oldStock = (int) $muts->sum($signed);
                $newStock = $newOpening + $netTotal - $adjust;

                $stats['products']++;
                $stats['opening_old'] += $opening;
                $stats['opening_new'] += $newOpening;
                $stats['opening_value_new'] += $product->consignor_id ? 0 : $newOpening * (int) $product->buy_price;
                $stats['adjust_out'] += $adjust > 0 ? 1 : 0;
                $stats['adjust_qty'] += $adjust;
                $stats['stock_old'] += $oldStock;
                $stats['stock_new'] += $newStock;
                $stats['negative_old'] += $oldStock < 0 ? 1 : 0;
                $stats['negative_new'] += $newStock < 0 ? 1 : 0;
                $stats['changed'] += ($newOpening !== $opening || $adjust > 0 || $muts->contains(fn ($m) => $m->reference_type === 'stock_opname' && $m->notes === self::NOTE)) ? 1 : 0;
                if (! $apply) {
                    continue;
                }

                // Ganti saldo awal + penyesuaian lama, lalu tulis ulang kartu stok barang ini.
                $muts->filter($isOpening)->each->delete();
                $consignmentOpenings->get($product->id)?->delete();
                $at = Carbon::parse($openingDate);
                $openingAt = $at;
                if ($newOpening > 0) {
                    $reference = [OpeningStockImportService::REFERENCE, null, 'Saldo awal stok (dihitung mundur dari stock opname fisik)'];
                    if ($product->consignor_id) {
                        $movement = ConsignmentMovement::create(['consignor_id' => $product->consignor_id, 'product_id' => $product->id, 'warehouse_id' => $warehouseId,
                            'type' => 'in', 'qty' => $newOpening, 'date' => $openingAt->toDateString(), 'note' => OpeningStockImportService::CONSIGNMENT_NOTE, 'created_by' => $userId]);
                        $reference = ['consignment', $movement->id, 'Titip masuk konsinyasi: '.OpeningStockImportService::CONSIGNMENT_NOTE];
                    }
                    $this->mutation($product->id, $warehouseId, $reference, 'in', $newOpening, $userId, $openingAt);
                }
                if ($adjust > 0) {
                    $this->mutation($product->id, $warehouseId, ['stock_opname', null, self::NOTE], 'out', $adjust, $userId, $end->copy()->startOfSecond());
                }
                $this->rebuild($product->id, $warehouseId);
            }
        };
        $apply ? DB::transaction($run) : $run();

        return $stats;
    }

    /** @param  array{0:string,1:?int,2:string}  $reference */
    private function mutation(int $productId, int $warehouseId, array $reference, string $type, int $qty, ?int $userId, Carbon $at): void
    {
        (new StockMutation)->forceFill([
            'product_id' => $productId, 'warehouse_id' => $warehouseId, 'reference_type' => $reference[0], 'reference_id' => $reference[1],
            'mutation_type' => $type, 'qty' => $qty, 'stock_before' => 0, 'stock_after' => 0, 'notes' => $reference[2],
            'created_by' => $userId, 'created_at' => $at, 'updated_at' => $at,
        ])->save();
    }

    /** Hitung ulang stok sebelum/sesudah tiap mutasi (urut waktu) dan stok akhir barang. */
    public function rebuild(int $productId, int $warehouseId): void
    {
        $stock = 0;
        foreach (StockMutation::where('product_id', $productId)->orderBy('created_at')->orderBy('id')->get() as $m) {
            $before = $stock;
            $stock += $m->mutation_type === 'in' ? (int) $m->qty : -(int) $m->qty;
            if ((int) $m->stock_before !== $before || (int) $m->stock_after !== $stock) {
                StockMutation::whereKey($m->id)->update(['stock_before' => $before, 'stock_after' => $stock]);
            }
        }
        ProductWarehouse::updateOrCreate(['product_id' => $productId, 'warehouse_id' => $warehouseId], ['stock' => $stock]);
        Product::whereKey($productId)->update(['stock' => (int) ProductWarehouse::where('product_id', $productId)->sum('stock')]);
    }
}
