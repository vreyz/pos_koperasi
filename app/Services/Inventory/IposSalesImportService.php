<?php

namespace App\Services\Inventory;

use App\Models\Customer;
use App\Models\GoodsReceiving;
use App\Models\Product;
use App\Models\ProductWarehouse;
use App\Models\Receivable;
use App\Models\StockMutation;
use App\Models\Transaction;
use App\Services\Cooperative\PayrollReceivableService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Penjualan kasir iPos (tbl_ikhd tipe KSR + tbl_ikdt) menjadi transaksi kasir aplikasi.
 *
 * - Nomor transaksi iPos dipakai sebagai invoice, jadi aman dijalankan ulang (yang sudah ada dilewati).
 * - Cara bayar: tunai -> cash; kredit -> piutang Potong Gaji (pegawai) atau piutang biasa;
 *   debit "VC / SHU" -> voucher SHU (hutang 21130); debit lain -> QRIS/transfer (rekening BSI).
 * - Stok keluar per baris (satuan besar dikali konversi iPos). Penerimaan barang iPos (dokumen IPOS-*)
 *   yang belum menambah stok ikut dimasukkan, semuanya diproses urut waktu agar kartu stok runtut.
 */
class IposSalesImportService
{
    public const NOTE = 'Impor penjualan iPos';

    /** @var array<string, int> */
    private array $stock = [];

    /**
     * @return array{sales: list<array<string, mixed>>, skipped_types: array<string, int>}
     */
    public function load(string $dumpPath, int $year): array
    {
        $t = IposDump::read($dumpPath, ['tbl_ikhd', 'tbl_ikdt', 'tbl_itemsatuanjml', 'tbl_supel']);
        $conv = [];
        foreach ($t['tbl_itemsatuanjml'] as $r) {
            $conv[$r['kodeitem'].'|'.$r['satuan']] = (float) $r['jumlahkonv'];
        }
        $names = array_column($t['tbl_supel'], 'nama', 'kode');
        $lines = [];
        foreach ($t['tbl_ikdt'] as $r) {
            $lines[$r['notransaksi']][] = $r;
        }

        $sales = [];
        $skipped = [];
        foreach ($t['tbl_ikhd'] as $h) {
            if (! str_starts_with((string) $h['tanggal'], (string) $year)) {
                continue;
            }
            if ($h['tipe'] !== 'KSR') {
                $skipped[$h['tipe']] = ($skipped[$h['tipe']] ?? 0) + 1;

                continue;
            }
            $details = $lines[$h['notransaksi']] ?? [];
            usort($details, fn ($a, $b) => (int) $a['nobaris'] <=> (int) $b['nobaris']);
            $sales[] = [
                'invoice' => $h['notransaksi'],
                'at' => substr((string) $h['tanggal'], 0, 19),
                'customer_code' => $h['kodesupel'],
                'customer_name' => $names[$h['kodesupel']] ?? null,
                'discount' => (int) round((float) $h['potnomfaktur'] ?: (float) $h['subtotal'] - (float) $h['totalakhir']),
                'total' => (int) round((float) $h['totalakhir']),
                'cash_received' => (int) round((float) $h['jmltunai']),
                'credit' => (int) round((float) $h['jmlkredit']),
                'debit' => (int) round((float) $h['jmldebit']),
                'card' => (int) round((float) $h['jmlkk']),
                'bank' => trim((string) $h['byr_debit_bank']),
                'lines' => array_map(fn ($d) => [
                    'code' => $d['kodeitem'],
                    'qty' => (float) $d['jumlah'],
                    'unit' => $d['satuan'],
                    'conversion' => $conv[$d['kodeitem'].'|'.$d['satuan']] ?? 1.0,
                    'price' => (int) round((float) $d['harga']),
                    'total' => (int) round((float) $d['total']),
                ], $details),
            ];
        }
        usort($sales, fn ($a, $b) => [$a['at'], $a['invoice']] <=> [$b['at'], $b['invoice']]);

        return ['sales' => $sales, 'skipped_types' => $skipped];
    }

    /**
     * Bagi total transaksi ke cara bayar: [voucher SHU, kredit, debit, kartu, tunai]. Total tidak pernah terlampaui.
     *
     * @param  array<string, mixed>  $sale
     * @return array{voucher: int, credit: int, debit: int, card: int, cash: int}
     */
    public static function split(array $sale): array
    {
        $rest = $sale['total'];
        $isVoucher = str_contains(strtoupper($sale['bank']), 'VC');
        $parts = [];
        foreach (['voucher' => $isVoucher ? $sale['debit'] : 0, 'credit' => $sale['credit'], 'debit' => $isVoucher ? 0 : $sale['debit'], 'card' => $sale['card']] as $k => $v) {
            $parts[$k] = max(0, min($v, $rest));
            $rest -= $parts[$k];
        }
        $parts['cash'] = $rest;

        return $parts;
    }

    /**
     * @param  array{sales: list<array<string, mixed>>}  $data
     * @return array<string, int>
     */
    public function apply(array $data, int $warehouseId, int $userId, string $receivingPrefix = 'IPOS-'): array
    {
        $products = Product::with(['units' => fn ($q) => $q->wherePivot('is_base', true)])->get()->keyBy(fn ($p) => (string) $p->sku);
        $customers = Customer::query()->get(['id', 'name', 'nip', 'employee_type']);
        $byNip = $customers->whereNotNull('nip')->keyBy(fn ($c) => (string) $c->nip);
        $norm = fn (?string $s) => preg_replace('/[^a-z]/', '', strtolower((string) $s));
        $byName = $customers->groupBy(fn ($c) => $norm($c->name))->filter(fn ($g) => $g->count() === 1)->map->first();
        $existing = Transaction::whereIn('invoice', array_column($data['sales'], 'invoice'))->pluck('invoice')->flip();

        $events = [];
        foreach ($data['sales'] as $sale) {
            if (! isset($existing[$sale['invoice']])) {
                $events[] = [$sale['at'], 1, 'sale', $sale];
            }
        }
        $receivings = GoodsReceiving::with('items')->where('document_number', 'like', $receivingPrefix.'%')
            ->whereNotIn('id', StockMutation::where('reference_type', 'goods_receiving')->select('reference_id'))->get();
        foreach ($receivings as $gr) {
            $events[] = [Carbon::parse($gr->received_at)->format('Y-m-d H:i:s'), 0, 'receiving', $gr];
        }
        usort($events, fn ($a, $b) => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

        $stats = ['sales' => 0, 'skipped_existing' => count($existing), 'lines' => 0, 'amount' => 0, 'receivings' => 0, 'received_qty' => 0,
            'potong_gaji' => 0, 'pay_later' => 0, 'voucher' => 0, 'no_customer' => 0, 'missing_product' => 0, 'negative_stock_lines' => 0];
        foreach ($events as [$at, , $type, $payload]) {
            DB::transaction(function () use ($type, $payload, $at, $warehouseId, $userId, $products, $byNip, $byName, $norm, &$stats) {
                if ($type === 'receiving') {
                    foreach ($payload->items as $item) {
                        $qty = (int) $item->qty_received;
                        if ($qty > 0) {
                            $this->move($item->product_id, $payload->warehouse_id ?: $warehouseId, $qty, 'goods_receiving', $payload->id, 'in', 'Penerimaan barang '.$payload->document_number, $userId, $at);
                            $stats['received_qty'] += $qty;
                        }
                    }
                    $stats['receivings']++;

                    return;
                }
                $customer = $byNip[(string) $payload['customer_code']] ?? $byName[$norm($payload['customer_name'])] ?? null;
                $this->importSale($payload, $customer, $products, $warehouseId, $userId, $stats);
            });
        }

        return $stats;
    }

    /** @param  array<string, mixed>  $sale */
    private function importSale(array $sale, ?Customer $customer, $products, int $warehouseId, int $userId, array &$stats): void
    {
        $at = Carbon::parse($sale['at']);
        $p = self::split($sale);
        $creditMethod = $customer?->employee_type ? PayrollReceivableService::POTONG_GAJI : 'pay_later';
        $debitMethod = str_contains(strtoupper($sale['bank']), 'MANDIRI') ? 'bank_transfer' : 'qris_manual';
        $tenders = array_values(array_filter([
            ['method' => $creditMethod, 'amount' => $p['credit']],
            ['method' => $debitMethod, 'amount' => $p['debit']],
            ['method' => 'card', 'amount' => $p['card']],
            ['method' => 'cash', 'amount' => $p['cash'], 'cash_received' => max($sale['cash_received'], $p['cash']), 'change' => max(0, $sale['cash_received'] - $p['cash'])],
        ], fn ($x) => $x['amount'] > 0));
        $grandTotal = $sale['total'] - $p['voucher'];
        $cash = $tenders ? collect($tenders)->firstWhere('method', 'cash') : null;

        $transaction = new Transaction([
            'cashier_id' => $userId,
            'warehouse_id' => $warehouseId,
            'customer_id' => $customer?->id,
            'invoice' => $sale['invoice'],
            'cash' => $cash['cash_received'] ?? 0,
            'change' => $cash['change'] ?? 0,
            'discount' => $sale['discount'],
            'customer_voucher_discount' => $p['voucher'],
            'customer_voucher_name' => $p['voucher'] ? 'Voucher SHU' : null,
            'grand_total' => $grandTotal,
            'payment_method' => count($tenders) > 1 ? 'split' : ($tenders[0]['method'] ?? 'cash'),
            'payment_status' => $p['credit'] > 0 ? 'unpaid' : 'paid',
            'order_type' => 'in_store',
            'note' => self::NOTE,
        ]);
        $transaction->created_at = $at;
        $transaction->updated_at = $at;
        $transaction->save();

        if (count($tenders) > 1) {
            foreach ($tenders as $tender) {
                $transaction->tenders()->create($tender + ['payment_status' => 'paid', 'paid_at' => $at]);
            }
        }
        if ($p['credit'] > 0) {
            Receivable::create(['customer_id' => $customer?->id, 'transaction_id' => $transaction->id, 'invoice' => $sale['invoice'], 'total' => $p['credit'],
                'paid' => 0, 'due_date' => $at->copy()->endOfMonth()->toDateString(), 'status' => 'unpaid',
                'source' => $creditMethod === PayrollReceivableService::POTONG_GAJI ? PayrollReceivableService::POTONG_GAJI : null]);
            $stats[$creditMethod === PayrollReceivableService::POTONG_GAJI ? 'potong_gaji' : 'pay_later']++;
        }
        $stats['voucher'] += $p['voucher'] > 0 ? 1 : 0;
        $stats['no_customer'] += ($p['credit'] > 0 && ! $customer) ? 1 : 0;

        $subtotal = max(1, array_sum(array_column($sale['lines'], 'total')));
        foreach ($sale['lines'] as $line) {
            $product = $products[(string) $line['code']] ?? null;
            if (! $product) {
                $stats['missing_product']++;

                continue;
            }
            $detail = $transaction->details()->create([
                'product_id' => $product->id,
                'unit_id' => $product->units->first()?->id,
                'conversion_factor' => $line['conversion'],
                'qty' => $line['qty'],
                'base_unit_price' => $line['price'],
                'unit_price' => $line['qty'] > 0 ? (int) round($line['total'] / $line['qty']) : $line['price'],
                'price' => $line['total'],
                'discount_total' => max(0, (int) round($line['price'] * $line['qty']) - $line['total']),
            ]);
            $detail->forceFill(['created_at' => $at, 'updated_at' => $at])->saveQuietly();
            $baseQty = (int) round($line['qty'] * $line['conversion']);
            $net = $line['total'] - (int) round($sale['discount'] * $line['total'] / $subtotal);
            $transaction->profits()->create(['total' => $net - ($detail->kantin_cost ?? (int) $product->buy_price * $baseQty)])->forceFill(['created_at' => $at, 'updated_at' => $at])->saveQuietly();
            if (! $product->is_kantin && $this->move($product->id, $warehouseId, -$baseQty, 'transaction', $transaction->id, 'out', "Penjualan {$sale['invoice']}", $userId, $at->format('Y-m-d H:i:s')) < 0) {
                $stats['negative_stock_lines']++;
            }
            $stats['lines']++;
        }
        $stats['sales']++;
        $stats['amount'] += $sale['total'];
    }

    /** Ubah stok gudang + total barang, catat mutasi bertanggal kejadian. Kembalikan stok gudang sesudahnya. */
    private function move(int $productId, int $warehouseId, int $delta, string $refType, int $refId, string $mutation, string $note, int $userId, string $at): int
    {
        $key = $productId.'|'.$warehouseId;
        if (! isset($this->stock[$key])) {
            $this->stock[$key] = (int) (ProductWarehouse::firstOrCreate(['product_id' => $productId, 'warehouse_id' => $warehouseId], ['stock' => 0])->stock);
        }
        $before = $this->stock[$key];
        $after = $before + $delta;
        ProductWarehouse::where(['product_id' => $productId, 'warehouse_id' => $warehouseId])->update(['stock' => $after]);
        Product::whereKey($productId)->increment('stock', $delta);
        $this->stock[$key] = $after;
        (new StockMutation)->forceFill([
            'product_id' => $productId, 'warehouse_id' => $warehouseId, 'reference_type' => $refType, 'reference_id' => $refId,
            'mutation_type' => $mutation, 'qty' => abs($delta), 'stock_before' => $before, 'stock_after' => $after, 'notes' => $note,
            'created_by' => $userId, 'created_at' => $at, 'updated_at' => $at,
        ])->save();

        return $after;
    }
}
