<?php

namespace App\Services;

use App\Models\GoodsReceivingItem;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\ProductWarehouse;
use App\Models\StockOpname;
use App\Models\TransactionDetail;
use App\Services\Consignment\ConsignmentService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Lot barang. Stok tetap di product_warehouse; lot merinci "berapa dari stok itu yang diterima kapan,
 * dengan harga beli berapa (unit_cost), dan kedaluwarsa kapan". Satu lot = satu harga + satu tanggal.
 * Stok tanpa lot (stok sebelum ada lot, kelebihan opname) memakai harga beli di data barang.
 */
class BatchService
{
    /** Lot yang masih boleh dijual, yang paling dulu masuk di depan (FIFO). */
    public function getAvailableBatches(int $productId, int $warehouseId, bool $lock = false): Collection
    {
        return ProductBatch::where('product_id', $productId)
            ->where('warehouse_id', $warehouseId)
            ->where('stock', '>', 0)
            ->where(fn ($q) => $q->whereNull('expired_at')->orWhereDate('expired_at', '>=', today()))
            ->orderBy('received_at')
            ->orderByRaw('expired_at IS NULL')
            ->orderBy('expired_at')
            ->orderBy('id')
            ->when($lock, fn ($q) => $q->lockForUpdate())
            ->get();
    }

    public function allocate(Product $product, int $warehouseId, int $qty): array
    {
        $allocations = [];
        $remaining = $qty;

        foreach ($this->getAvailableBatches($product->id, $warehouseId) as $batch) {
            if ($remaining <= 0) {
                break;
            }
            $take = min($batch->stock, $remaining);
            $allocations[] = [
                'batch_id' => $batch->id,
                'batch_number' => $batch->batch_number,
                'expired_at' => $batch->expired_at,
                'qty' => $take,
            ];
            $remaining -= $take;
        }

        return $allocations;
    }

    /**
     * Potong lot untuk satu baris penjualan (FIFO) dan kembalikan modalnya. Panggil di dalam transaksi DB yang
     * sudah mengunci stok. Barang kedaluwarsa tidak ikut terjual; kekurangan lot diambil dari stok tanpa lot.
     *
     * @param  int  $stockBefore  stok gudang sebelum penjualan ini
     * @return int modal (HPP) untuk $qty satuan dasar
     */
    public function consumeForSale(TransactionDetail $detail, Product $product, ?int $warehouseId, int $qty, int $stockBefore): int
    {
        if (! $warehouseId) {
            return $qty * (int) $product->buy_price;
        }
        $expired = (int) ProductBatch::where('product_id', $product->id)->where('warehouse_id', $warehouseId)->expired()->sum('stock');
        if ($expired > 0 && $stockBefore - $expired < $qty) {
            $sellable = max(0, $stockBefore - $expired);
            throw ValidationException::withMessages([
                'stock' => "{$product->title}: {$expired} unit sudah kedaluwarsa, yang boleh dijual tinggal {$sellable}. Keluarkan dulu lewat menu Kedaluwarsa Barang.",
            ]);
        }

        return $this->takeFifo($product, $warehouseId, $qty, $stockBefore, function (ProductBatch $batch, int $take, float $cost) use ($detail) {
            $detail->batchAllocations()->create(['product_batch_id' => $batch->id, 'qty' => $take, 'unit_cost' => $cost]);
            if (! $detail->product_batch_id) {
                $detail->update(['product_batch_id' => $batch->id]);
            }
        });
    }

    /**
     * Ambil $qty dari lot tertua; sisanya dari stok tanpa lot. Kembalikan nilai modalnya.
     *
     * @param  list<int>  $firstItemIds  lot dari baris penerimaan ini didahulukan
     */
    private function takeFifo(Product $product, int $warehouseId, int $qty, int $stockBefore, ?callable $each = null, array $firstItemIds = []): int
    {
        $lots = $this->getAvailableBatches($product->id, $warehouseId, lock: true);
        $expired = (int) ProductBatch::where('product_id', $product->id)->where('warehouse_id', $warehouseId)->expired()->sum('stock');

        // Stok bisa berkurang di luar lot (transfer, impor penjualan lama): anggap yang tertua sudah keluar.
        $excess = $expired + (int) $lots->sum('stock') - max(0, $stockBefore);
        foreach ($lots as $lot) {
            if ($excess <= 0) {
                break;
            }
            $gone = min((int) $lot->stock, $excess);
            $lot->decrement('stock', $gone);
            $excess -= $gone;
        }

        $value = 0.0;
        foreach ($lots->sortBy(fn ($lot) => in_array($lot->goods_receiving_item_id, $firstItemIds, true) ? 0 : 1) as $lot) {
            $take = min((int) $lot->stock, $qty);
            if ($take <= 0) {
                continue;
            }
            $cost = self::unitCost($product, $lot);
            $lot->decrement('stock', $take);
            $qty -= $take;
            $value += $take * $cost;
            $each && $each($lot, $take, $cost);
        }

        return (int) round($value + $qty * (float) $product->buy_price);
    }

    /** Barang titipan selalu memakai harga titip; lot tanpa harga memakai harga beli di data barang. */
    private static function unitCost(Product $product, ?ProductBatch $lot): float
    {
        return (float) ($product->consignor_id ? $product->buy_price : ($lot?->unit_cost ?? $product->buy_price));
    }

    /** Selisih opname: kurang = potong lot tertua, lebih = stok tanpa lot. Kembalikan nilai modalnya (selalu positif). */
    public function adjust(Product $product, ?int $warehouseId, int $difference, int $stockBefore): int
    {
        return $difference < 0 && $warehouseId
            ? $this->takeFifo($product, $warehouseId, -$difference, $stockBefore)
            : abs($difference) * (int) $product->buy_price;
    }

    /** Retur ke pemasok: lot dari penerimaan yang diretur didahulukan. */
    public function takeForSupplierReturn(Product $product, int $warehouseId, int $qty, int $stockBefore, ?int $goodsReceivingId): void
    {
        $items = $goodsReceivingId ? GoodsReceivingItem::where('goods_receiving_id', $goodsReceivingId)->where('product_id', $product->id)->pluck('id')->all() : [];
        $this->takeFifo($product, $warehouseId, $qty, $stockBefore, null, $items);
    }

    /** Retur penjualan: barang kembali ke lot asalnya (yang terakhir keluar kembali lebih dulu). Kembalikan modalnya. */
    public function returnToLots(TransactionDetail $detail, int $qty, bool $restock): int
    {
        $product = $detail->product;
        $sold = max(1, $detail->baseQuantity());
        $average = $detail->stock_cost !== null ? $detail->stock_cost / $sold : (float) ($product?->buy_price ?? 0);
        if (! $product || $product->is_composite) {
            return (int) round($qty * $average);
        }

        $value = 0.0;
        foreach ($detail->batchAllocations()->orderByDesc('id')->lockForUpdate()->get() as $allocation) {
            $back = min($allocation->qty - $allocation->qty_returned, $qty);
            if ($back <= 0) {
                continue;
            }
            $allocation->increment('qty_returned', $back);
            if ($restock) {
                ProductBatch::whereKey($allocation->product_batch_id)->increment('stock', $back);
            }
            $qty -= $back;
            $value += $back * ($allocation->unit_cost ?? $average);
        }

        return (int) round($value + $qty * $average);
    }

    /**
     * Sebelum penerimaan baru: stok lama dikunci menjadi lot sendiri dengan harga beli lama, supaya keluar lebih
     * dulu (FIFO) dan tidak ikut berubah harga. Nilai kejadian lama yang belum menyimpan modalnya ikut dikunci.
     */
    public function closeOldStock(Product $product): void
    {
        if ($product->consignor_id || $product->is_kantin) {
            return;
        }
        $price = (int) $product->buy_price ?: null; // belum ada harga = ikut harga pembelian berikutnya
        $yesterday = today()->subDay();
        foreach (ProductBatch::where('product_id', $product->id)->whereNull('unit_cost')->lockForUpdate()->get() as $lot) {
            $lot->update(['unit_cost' => $price, 'received_at' => $lot->received_at->min($yesterday)]);
        }
        foreach (ProductWarehouse::where('product_id', $product->id)->lockForUpdate()->get() as $pivot) {
            $loose = (int) $pivot->stock - (int) ProductBatch::where('product_id', $product->id)->where('warehouse_id', $pivot->warehouse_id)->sum('stock');
            if ($loose > 0) {
                ProductBatch::create([
                    'product_id' => $product->id, 'warehouse_id' => $pivot->warehouse_id, 'batch_number' => $this->lotNumber($product->id, 'STOK-LAMA'),
                    'received_at' => $yesterday, 'stock' => $loose, 'unit_cost' => $price,
                ]);
            }
        }
        if ($price) {
            $open = fn (string $table) => DB::table($table)->where('product_id', $product->id)->whereNull('stock_cost');
            $open('transaction_details')->whereNull('kantin_cost')->update(['stock_cost' => DB::raw("ROUND({$price} * qty * COALESCE(conversion_factor, 1))")]);
            $open('sales_return_items')->update(['stock_cost' => DB::raw("{$price} * qty_return")]);
            $open('stock_opname_items')->whereNotNull('difference')->update(['stock_cost' => DB::raw("{$price} * ABS(difference)")]);
            $open('stock_mutations')->where('reference_type', 'product_create')->update(['stock_cost' => DB::raw("{$price} * qty")]);
        }
    }

    /** Harga beli di data barang = harga pembelian terakhir (bawaan PO berikutnya); modal penjualan tetap dari lot. */
    public function setLatestPrice(Product $product, float $unitPrice): void
    {
        $price = (int) round($unitPrice);
        if ($price <= 0 || $product->consignor_id || $product->is_kantin) {
            return;
        }
        $product->update(['buy_price' => $price]);
        DB::table('product_units')->where('product_id', $product->id)->where('is_base', true)->update(['buy_price' => $price]);
    }

    /** Nomor lot yang belum dipakai barang ini: IDGR.270115.003-27, lalu …-B, …-C bila tanggal kedaluwarsanya beda. */
    public function lotNumber(int $productId, string $base): string
    {
        $used = fn (string $n) => ProductBatch::where('product_id', $productId)->where('batch_number', $n)->exists()
            || GoodsReceivingItem::where('product_id', $productId)->where('lot_number', $n)->exists();
        for ($number = $base, $suffix = 'B'; $used($number); $suffix++) {
            $number = "{$base}-{$suffix}";
        }

        return $number;
    }

    /** Tambah tanggal kedaluwarsa untuk sejumlah stok. Tanpa nomor batch, tanggalnya yang jadi nomor. */
    public function add(int $productId, int $warehouseId, int $qty, ?string $expiredAt, ?string $batchNumber = null): ProductBatch
    {
        $expiredAt = $expiredAt ? Carbon::parse($expiredAt)->toDateString() : null;
        $number = $batchNumber ?: self::autoNumber($expiredAt);
        $batch = ProductBatch::where(['product_id' => $productId, 'warehouse_id' => $warehouseId, 'batch_number' => $number])->lockForUpdate()->first();
        if ($batch) {
            if (! $batchNumber && $batch->unit_cost !== null) {
                $number = $this->lotNumber($productId, $number); // baris lama sudah terkunci harganya
                $batch = null;
            } elseif ($batch->expired_at?->toDateString() !== $expiredAt) {
                throw ValidationException::withMessages(['batch_number' => "Nomor batch {$number} sudah dipakai barang ini dengan tanggal lain."]);
            }
            if ($batch) {
                $batch->increment('stock', $qty);

                return $batch;
            }
        }

        return ProductBatch::create([
            'product_id' => $productId, 'warehouse_id' => $warehouseId, 'batch_number' => $number,
            'expired_at' => $expiredAt, 'received_at' => today(), 'stock' => $qty,
        ]);
    }

    /** Catat tanggal untuk stok yang sudah ada; jumlahnya tidak boleh melebihi stok yang belum bertanggal. */
    public function assign(int $productId, int $warehouseId, int $qty, string $expiredAt, ?string $batchNumber = null): ProductBatch
    {
        return DB::transaction(function () use ($productId, $warehouseId, $qty, $expiredAt, $batchNumber) {
            $this->ensureUndated($productId, $warehouseId, $qty);

            return $this->dateUndated($productId, $warehouseId, $qty, $expiredAt, $batchNumber);
        });
    }

    /** Beri tanggal pada lot yang belum bertanggal (tertua dulu), baru stok tanpa lot. Harga beli lot tidak berubah. */
    private function dateUndated(int $productId, int $warehouseId, int $qty, string $expiredAt, ?string $batchNumber = null): ProductBatch
    {
        $expiredAt = Carbon::parse($expiredAt)->toDateString();
        $dated = null;
        $lots = ProductBatch::where(['product_id' => $productId, 'warehouse_id' => $warehouseId])->whereNull('expired_at')->where('stock', '>', 0)
            ->orderBy('received_at')->orderBy('id')->lockForUpdate()->get();
        foreach ($lots as $lot) {
            if ($qty <= 0) {
                break;
            }
            $take = min((int) $lot->stock, $qty);
            $dated = $take === (int) $lot->stock ? tap($lot)->update(['expired_at' => $expiredAt]) : $this->split($lot, $take, $expiredAt);
            $qty -= $take;
        }

        return $qty > 0 ? $this->add($productId, $warehouseId, $qty, $expiredAt, $batchNumber) : $dated;
    }

    /** Pecah lot karena tanggalnya beda; penerimaan dan harga belinya tetap sama. */
    private function split(ProductBatch $lot, int $qty, ?string $expiredAt): ProductBatch
    {
        $part = $lot->replicate()->fill(['batch_number' => $this->lotNumber($lot->product_id, preg_replace('/-[B-Z]$/', '', $lot->batch_number)), 'stock' => $qty, 'expired_at' => $expiredAt]);
        $part->save();
        $lot->decrement('stock', $qty);

        return $part;
    }

    /** Koreksi tanggal/jumlah. Stok barang tidak berubah, hanya rinciannya. */
    public function correct(ProductBatch $batch, string $expiredAt, int $qty): void
    {
        DB::transaction(function () use ($batch, $expiredAt, $qty) {
            $batch = $this->lock($batch);
            $this->ensureUndated($batch->product_id, $batch->warehouse_id, $qty - (int) $batch->stock);

            $expiredAt = Carbon::parse($expiredAt)->toDateString();
            $extra = $qty - (int) $batch->stock;
            $hasUndatedLots = ProductBatch::where(['product_id' => $batch->product_id, 'warehouse_id' => $batch->warehouse_id])->whereNull('expired_at')->where('stock', '>', 0)->exists();
            if ($extra !== 0 && ($batch->unit_cost !== null || $hasUndatedLots)) {
                // Lot berharga tidak boleh tercampur: kelebihan dicatat di lot asalnya, kekurangan dipecah jadi lot tanpa tanggal.
                $extra > 0 ? $this->dateUndated($batch->product_id, $batch->warehouse_id, $extra, $expiredAt) : $this->split($batch, -$extra, null);
                $qty = (int) $batch->stock;
            }
            $number = $batch->batch_number;
            if ($number === self::autoNumber($batch->expired_at?->toDateString())) {
                $number = self::autoNumber($expiredAt);
                if ($number !== $batch->batch_number && ProductBatch::where(['product_id' => $batch->product_id, 'warehouse_id' => $batch->warehouse_id, 'batch_number' => $number])->exists()) {
                    throw ValidationException::withMessages(['expired_at' => 'Barang ini sudah punya baris dengan tanggal itu. Ubah jumlahnya di baris tersebut.']);
                }
            }
            $batch->update(['expired_at' => $expiredAt, 'batch_number' => $number, 'stock' => $qty]);
        });
    }

    /** Hapus catatan tanggal; stoknya kembali menjadi stok belum bertanggal. */
    public function forget(ProductBatch $batch): void
    {
        DB::transaction(function () use ($batch) {
            $batch = $this->lock($batch);
            if ($batch->unit_cost !== null || $batch->goods_receiving_item_id) {
                $batch->update(['expired_at' => null]);

                return;
            }
            // Batch yang pernah terjual tetap disimpan sebagai riwayat penjualan.
            $batch->transactionDetailAllocations()->exists() ? $batch->update(['stock' => 0]) : $batch->delete();
        });
    }

    /**
     * Keluarkan barang kedaluwarsa dari stok. Barang koperasi dicatat sebagai stock opname final
     * (jurnal selisih persediaan ikut otomatis); barang titipan dicatat ditarik penitip, tanpa rugi.
     */
    public function dispose(ProductBatch $batch, int $qty, ?string $note, ?int $userId): void
    {
        DB::transaction(function () use ($batch, $qty, $note, $userId) {
            $product = Product::whereKey($batch->product_id)->lockForUpdate()->firstOrFail();
            $pivot = ProductWarehouse::where(['product_id' => $product->id, 'warehouse_id' => $batch->warehouse_id])->lockForUpdate()->first();
            $batch = $this->lock($batch);
            $before = (int) ($pivot?->stock ?? 0);

            if (! $batch->expired_at || $batch->expired_at->gte(today())) {
                throw ValidationException::withMessages(['qty' => 'Barang ini belum kedaluwarsa.']);
            }
            if ($qty < 1 || $qty > min((int) $batch->stock, $before)) {
                throw ValidationException::withMessages(['qty' => 'Jumlah paling banyak '.max(0, min((int) $batch->stock, $before)).' (stok barang ini '.$before.').']);
            }
            $reason = Str::limit('Kedaluwarsa '.$batch->expired_at->format('d/m/Y').($note ? ': '.$note : ''), 250, '');
            $batch->decrement('stock', $qty);

            if ($product->consignor) {
                app(ConsignmentService::class)->move($product->consignor, $product, $batch->warehouse_id, 'out', $qty, today()->toDateString(), $reason, $userId);

                return;
            }

            $pivot->decrement('stock', $qty);
            $product->decrement('stock', $qty);
            $opname = StockOpname::create([
                'code' => 'EXP-'.now()->format('YmdHis').'-'.Str::upper(Str::random(4)), 'warehouse_id' => $batch->warehouse_id,
                'notes' => 'Barang kedaluwarsa dikeluarkan dari stok', 'status' => 'draft', 'created_by' => $userId,
            ]);
            $opname->items()->create([
                'product_id' => $product->id, 'system_stock' => $before, 'physical_stock' => $before - $qty,
                'difference' => -$qty, 'adjustment_reason' => $reason, 'stock_cost' => (int) round($qty * self::unitCost($product, $batch)),
            ]);
            app(StockMutationService::class)->recordStockOpnameAdjustment($product, $opname, $before, $before - $qty, $reason, $userId);
            $opname->update(['status' => 'finalized', 'finalized_by' => $userId, 'finalized_at' => now()]);
        });
    }

    public function getExpiringSoon(int $days = 30): Collection
    {
        return ProductBatch::with(['product:id,title', 'warehouse:id,name'])
            ->expiringSoon($days)
            ->orderBy('expired_at')
            ->limit(20)
            ->get();
    }

    public function getExpired(): Collection
    {
        return ProductBatch::with(['product:id,title', 'warehouse:id,name'])
            ->expired()
            ->orderBy('expired_at')
            ->get();
    }

    private static function autoNumber(?string $expiredAt): string
    {
        return $expiredAt ? 'EXP-'.str_replace('-', '', $expiredAt) : 'TANPA-TANGGAL';
    }

    private function lock(ProductBatch $batch): ProductBatch
    {
        return ProductBatch::whereKey($batch->id)->lockForUpdate()->firstOrFail();
    }

    private function ensureUndated(int $productId, int $warehouseId, int $extra): void
    {
        $where = ['product_id' => $productId, 'warehouse_id' => $warehouseId];
        $stock = (int) ProductWarehouse::where($where)->lockForUpdate()->first()?->stock;
        $undated = max(0, $stock - (int) ProductBatch::where($where)->where('stock', '>', 0)->whereNotNull('expired_at')->sum('stock'));
        if ($extra > $undated) {
            throw ValidationException::withMessages(['qty' => "Stok yang belum bertanggal tinggal {$undated}."]);
        }
    }
}
