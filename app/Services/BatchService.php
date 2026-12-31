<?php

namespace App\Services;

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
 * Tanggal kedaluwarsa per barang. Stok tetap di product_warehouse; batch hanya merinci
 * "berapa dari stok itu yang kedaluwarsa tanggal sekian". Sisanya = stok belum bertanggal.
 */
class BatchService
{
    /** Batch yang masih boleh dijual, yang paling dulu kedaluwarsa di depan (FEFO). */
    public function getAvailableBatches(int $productId, int $warehouseId, bool $lock = false): Collection
    {
        return ProductBatch::where('product_id', $productId)
            ->where('warehouse_id', $warehouseId)
            ->where('stock', '>', 0)
            ->where(fn ($q) => $q->whereNull('expired_at')->orWhereDate('expired_at', '>=', today()))
            ->orderByRaw('expired_at IS NULL')
            ->orderBy('expired_at')
            ->orderBy('received_at')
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
     * Potong batch untuk satu baris penjualan. Panggil di dalam transaksi DB yang sudah mengunci stok.
     * Barang kedaluwarsa tidak ikut terjual; kekurangan batch diambil dari stok belum bertanggal.
     *
     * @param  int  $stockBefore  stok gudang sebelum penjualan ini
     */
    public function consumeForSale(TransactionDetail $detail, Product $product, int $warehouseId, int $qty, int $stockBefore): void
    {
        $expired = (int) ProductBatch::where('product_id', $product->id)->where('warehouse_id', $warehouseId)->expired()->sum('stock');
        if ($expired > 0 && $stockBefore - $expired < $qty) {
            $sellable = max(0, $stockBefore - $expired);
            throw ValidationException::withMessages([
                'stock' => "{$product->title}: {$expired} unit sudah kedaluwarsa, yang boleh dijual tinggal {$sellable}. Keluarkan dulu lewat menu Kedaluwarsa Barang.",
            ]);
        }

        $remaining = $qty;
        $firstBatchId = null;
        foreach ($this->getAvailableBatches($product->id, $warehouseId, lock: true) as $batch) {
            if ($remaining <= 0) {
                break;
            }
            $take = min((int) $batch->stock, $remaining);
            $batch->decrement('stock', $take);
            $remaining -= $take;
            $firstBatchId ??= $batch->id;
            $detail->batchAllocations()->create(['product_batch_id' => $batch->id, 'qty' => $take]);
        }
        if ($firstBatchId) {
            $detail->update(['product_batch_id' => $firstBatchId]);
        }
    }

    /** Tambah tanggal kedaluwarsa untuk sejumlah stok. Tanpa nomor batch, tanggalnya yang jadi nomor. */
    public function add(int $productId, int $warehouseId, int $qty, ?string $expiredAt, ?string $batchNumber = null): ProductBatch
    {
        $expiredAt = $expiredAt ? Carbon::parse($expiredAt)->toDateString() : null;
        $number = $batchNumber ?: self::autoNumber($expiredAt);
        $batch = ProductBatch::where(['product_id' => $productId, 'warehouse_id' => $warehouseId, 'batch_number' => $number])->lockForUpdate()->first();
        if ($batch) {
            if ($batch->expired_at?->toDateString() !== $expiredAt) {
                throw ValidationException::withMessages(['batch_number' => "Nomor batch {$number} sudah dipakai barang ini dengan tanggal lain."]);
            }
            $batch->increment('stock', $qty);

            return $batch;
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

            return $this->add($productId, $warehouseId, $qty, $expiredAt, $batchNumber);
        });
    }

    /** Koreksi tanggal/jumlah. Stok barang tidak berubah, hanya rinciannya. */
    public function correct(ProductBatch $batch, string $expiredAt, int $qty): void
    {
        DB::transaction(function () use ($batch, $expiredAt, $qty) {
            $batch = $this->lock($batch);
            $this->ensureUndated($batch->product_id, $batch->warehouse_id, $qty - (int) $batch->stock);

            $expiredAt = Carbon::parse($expiredAt)->toDateString();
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
                'difference' => -$qty, 'adjustment_reason' => $reason,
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
        $undated = max(0, $stock - (int) ProductBatch::where($where)->where('stock', '>', 0)->sum('stock'));
        if ($extra > $undated) {
            throw ValidationException::withMessages(['qty' => "Stok yang belum bertanggal tinggal {$undated}."]);
        }
    }
}
