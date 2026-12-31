<?php

namespace App\Services\Inventory;

use App\Models\Product;
use App\Models\ProductWarehouse;
use App\Models\StockMutation;
use App\Services\Accounting\EventCatalog;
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
    /**
     * @param  list<string>  $skus
     * @return array<string, int>
     */
    public function mark(array $skus, bool $apply): array
    {
        DB::beginTransaction();
        try {
            $stats = $this->process($skus);
            // Pratinjau = proses sungguhan yang dibatalkan, jadi angkanya persis sama.
            $apply ? DB::commit() : DB::rollBack();
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        return $stats;
    }

    private function process(array $skus): array
    {
        $products = Product::whereIn('sku', $skus)->get()->keyBy('id');
        if ($missing = array_diff($skus, $products->pluck('sku')->map(fn ($s) => (string) $s)->all())) {
            throw new RuntimeException('Barang tidak ada di aplikasi: '.implode(', ', $missing));
        }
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

    /** @param  list<int>  $ids */
    private function recost(array $ids): array
    {
        $out = ['sales_lines' => 0, 'sales_amount' => 0, 'keeper_part' => 0, 'coop_part' => 0, 'profit_unmatched' => 0];
        $sales = DB::table('transactions')->whereIn('id', DB::table('transaction_details')->whereIn('product_id', $ids)->select('transaction_id'))->get(['id', 'discount']);
        foreach ($sales as $t) {
            $details = DB::table('transaction_details')->where('transaction_id', $t->id)->orderBy('id')->get(['id', 'product_id', 'price']);
            // Kasir dan impor iPos membuat satu baris laba per baris barang, berurutan.
            $profits = DB::table('profits')->where('transaction_id', $t->id)->orderBy('id')->pluck('id');
            $subtotal = max(1, (int) $details->sum('price'));
            foreach ($details as $i => $d) {
                if (! in_array((int) $d->product_id, $ids, true)) {
                    continue;
                }
                $keeper = EventCatalog::kantinKeeperPart((int) $d->price);
                DB::table('transaction_details')->where('id', $d->id)->update(['kantin_cost' => $keeper]);
                $profits->count() === $details->count()
                    ? DB::table('profits')->where('id', $profits[$i])->update(['total' => (int) $d->price - (int) round($t->discount * $d->price / $subtotal) - $keeper])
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
