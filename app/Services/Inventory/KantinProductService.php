<?php

namespace App\Services\Inventory;

use App\Models\Product;
use App\Models\ProductWarehouse;
use App\Models\StockMutation;
use App\Services\Accounting\EventCatalog;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Jadikan barang yang sudah pernah terjual sebagai barang kantin.
 *
 * - Stoknya tidak dihitung lagi: kartu stok (saldo awal hitungan mundur + penjualan) dihapus, stok jadi 0.
 * - Penjualan lama ikut dihitung: bagian penjaga dicatat per baris, laba koperasi tinggal bagi hasilnya.
 * - Aman diulang, mis. sesudah persen bagi hasil diubah.
 */
class KantinProductService
{
    public function __construct(private readonly OpnameAnchorService $anchor) {}

    /**
     * @param  list<string>  $skus
     * @return array<string, int>
     */
    public function mark(array $skus, bool $apply): array
    {
        return $this->attempt(fn () => $this->process($skus), $apply);
    }

    /**
     * Kembalikan barang kantin menjadi barang toko: penjualan lama kembali jadi penjualan toko dan stoknya dihitung lagi.
     *
     * @param  list<string>  $skus
     * @param  array{date: ?string, counts: array<string, int>}|null  $opname  hasil OpnameAnchorService::read, patokan stok
     * @return array<string, int>
     */
    public function unmark(array $skus, int $warehouseId, ?array $opname, bool $apply): array
    {
        return $this->attempt(fn () => $this->restore($skus, $warehouseId, $opname), $apply);
    }

    /** @param  callable(): array<string, int>  $work */
    private function attempt(callable $work, bool $apply): array
    {
        DB::beginTransaction();
        try {
            $stats = $work();
            // Pratinjau = proses sungguhan yang dibatalkan, jadi angkanya persis sama.
            $apply ? DB::commit() : DB::rollBack();
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        return $stats;
    }

    private function find(array $skus): Collection
    {
        $products = Product::whereIn('sku', $skus)->get()->keyBy('id');
        if ($missing = array_diff($skus, $products->pluck('sku')->map(fn ($s) => (string) $s)->all())) {
            throw new RuntimeException('Barang tidak ada di aplikasi: '.implode(', ', $missing));
        }

        return $products;
    }

    private function restore(array $skus, int $warehouseId, ?array $opname): array
    {
        $products = $this->find($skus)->where('is_kantin', true);
        $ids = $products->keys()->all();
        Product::whereKey($ids)->update(['is_kantin' => false]);
        $lines = DB::table('transaction_details as d')->join('transactions as t', 't.id', '=', 'd.transaction_id')->whereIn('d.product_id', $ids)->orderBy('t.created_at')->orderBy('d.id')
            ->get(['d.product_id', 'd.qty', 'd.conversion_factor', 't.id', 't.invoice', 't.warehouse_id', 't.cashier_id', 't.created_at']);
        foreach ($lines as $l) {
            (new StockMutation)->forceFill(['product_id' => $l->product_id, 'warehouse_id' => $l->warehouse_id ?: $warehouseId, 'reference_type' => 'transaction', 'reference_id' => $l->id,
                'mutation_type' => 'out', 'qty' => (int) round($l->qty * (float) ($l->conversion_factor ?? 1)), 'stock_before' => 0, 'stock_after' => 0,
                'notes' => "Penjualan {$l->invoice}", 'created_by' => $l->cashier_id, 'created_at' => $l->created_at, 'updated_at' => $l->created_at])->save();
        }
        $counts = array_intersect_key($opname['counts'] ?? [], array_flip($products->pluck('sku')->all()));
        foreach ($products as $p) {
            if (! isset($counts[$p->sku])) {
                $this->anchor->rebuild($p->id, $warehouseId);
            }
        }
        if ($counts) {
            $this->anchor->anchor($counts, $opname['date'], $warehouseId, true);
        }

        return ['products' => count($ids), 'mutations_added' => $lines->count(), 'stock_after' => (int) Product::whereKey($ids)->sum('stock')]
            + $this->recost($ids, $products->map(fn ($p) => (int) $p->buy_price)->all());
    }

    private function process(array $skus): array
    {
        $products = $this->find($skus);
        foreach ($products as $p) {
            if ($p->consignor_id || $p->is_composite) {
                throw new RuntimeException("{$p->title} adalah barang titipan atau komposit; tidak bisa dijadikan barang kantin.");
            }
        }
        $ids = $products->keys()->all();
        $foreign = StockMutation::whereIn('product_id', $ids)->whereNotIn('reference_type', ['transaction', OpeningStockImportService::REFERENCE])
            ->where(fn ($q) => $q->where('reference_type', '!=', 'stock_opname')->orWhere('notes', '!=', OpnameAnchorService::NOTE))->distinct()->pluck('product_id');
        if ($foreign->isNotEmpty()) {
            throw new RuntimeException('Punya catatan pembelian/stok lain, periksa dulu: '.$products->only($foreign->all())->pluck('title')->implode(', '));
        }

        $stats = ['products' => $products->count(), 'marked_new' => $products->where('is_kantin', false)->count(),
            'negative_before' => $products->where('stock', '<', 0)->count(), 'mutations_removed' => StockMutation::whereIn('product_id', $ids)->delete()];
        ProductWarehouse::whereIn('product_id', $ids)->update(['stock' => 0]);
        Product::whereKey($ids)->update(['stock' => 0, 'is_kantin' => true]);

        return $stats + $this->recost($ids);
    }

    /**
     * @param  list<int>  $ids
     * @param  array<int, int>|null  $buyPrices  diisi bila kembali jadi barang toko: laba = harga jual - harga beli
     */
    private function recost(array $ids, ?array $buyPrices = null): array
    {
        $out = ['sales_lines' => 0, 'sales_amount' => 0, 'keeper_part' => 0, 'coop_part' => 0, 'profit_unmatched' => 0];
        $sales = DB::table('transactions')->whereIn('id', DB::table('transaction_details')->whereIn('product_id', $ids)->select('transaction_id'))->get(['id', 'discount']);
        foreach ($sales as $t) {
            $details = DB::table('transaction_details')->where('transaction_id', $t->id)->orderBy('id')->get(['id', 'product_id', 'price', 'qty', 'conversion_factor']);
            // Kasir dan impor iPos membuat satu baris laba per baris barang, berurutan.
            $profits = DB::table('profits')->where('transaction_id', $t->id)->orderBy('id')->pluck('id');
            $subtotal = max(1, (int) $details->sum('price'));
            foreach ($details as $i => $d) {
                if (! in_array((int) $d->product_id, $ids, true)) {
                    continue;
                }
                $keeper = $buyPrices === null ? EventCatalog::kantinKeeperPart((int) $d->price) : 0;
                $cost = $buyPrices === null ? $keeper : (int) round($d->qty * (float) ($d->conversion_factor ?? 1)) * $buyPrices[$d->product_id];
                DB::table('transaction_details')->where('id', $d->id)->update(['kantin_cost' => $buyPrices === null ? $keeper : null]);
                $profits->count() === $details->count()
                    ? DB::table('profits')->where('id', $profits[$i])->update(['total' => (int) $d->price - (int) round($t->discount * $d->price / $subtotal) - $cost])
                    : $out['profit_unmatched']++;
                $out['sales_lines']++;
                $out['sales_amount'] += (int) $d->price;
                $out['keeper_part'] += $keeper;
                $out['coop_part'] += (int) $d->price - $keeper;
            }
        }

        return $out;
    }
}
