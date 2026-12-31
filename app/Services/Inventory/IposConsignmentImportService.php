<?php

namespace App\Services\Inventory;

use App\Models\ConsignmentMovement;
use App\Models\ConsignmentPayment;
use App\Models\Consignor;
use App\Models\Product;
use App\Models\StockMutation;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Barang titipan iPos: titip masuk (KI), retur ke penitip (RKI), dan bayar hutang konsinyasi (BHKI).
 *
 * - Penitip diambil dari dokumen KI/RKI; barangnya ditandai titipan penitip itu.
 * - Harga titip = nilai bersih baris KI. Penjualan iPos memakai harga titip yang berlaku saat barang terjual.
 * - Stok barang yang tersentuh dihitung ulang; bila ada hasil stock opname, tetap jadi patokan (OpnameAnchorService).
 * - Aman diulang: dokumen yang sudah masuk dilewati.
 */
class IposConsignmentImportService
{
    public const NOTE = 'iPos ';

    public function __construct(private readonly OpnameAnchorService $anchor) {}

    /**
     * @return array{moves: list<array<string, mixed>>, payments: list<array<string, mixed>>, flagged: list<string>}
     */
    public function load(string $dumpPath, int $year): array
    {
        $t = IposDump::read($dumpPath, ['tbl_item', 'tbl_imhd', 'tbl_imdt', 'tbl_supel', 'tbl_itemsatuanjml', 'tbl_byrhutanghd', 'tbl_byrhutangitem']);
        $names = array_map(fn ($n) => trim((string) $n), array_column($t['tbl_supel'], 'nama', 'kode'));
        $supplier = fn ($code) => ['code' => (string) $code, 'name' => ($names[$code] ?? '') ?: (string) $code];
        $conv = [];
        foreach ($t['tbl_itemsatuanjml'] as $r) {
            $conv[$r['kodeitem'].'|'.$r['satuan']] = (float) $r['jumlahkonv'];
        }
        $heads = [];
        foreach ($t['tbl_imhd'] as $h) {
            if (in_array($h['tipe'], ['KI', 'RKI'], true) && str_starts_with((string) $h['tanggal'], (string) $year)) {
                $heads[$h['notransaksi']] = $h;
            }
        }

        $moves = [];
        $lines = [];
        foreach ($t['tbl_imdt'] as $r) {
            $h = $heads[$r['notransaksi']] ?? null;
            $qty = (int) round((float) $r['jumlah'] * ($conv[$r['kodeitem'].'|'.$r['satuan']] ?? 1));
            if (! $h || $qty <= 0) {
                continue;
            }
            $lines[$r['iddetail']] = ['code' => (string) $r['kodeitem'], 'price' => (float) $r['total'] / $qty, 'at' => substr((string) $h['tanggal'], 0, 19)];
            $key = $r['notransaksi'].'|'.$r['kodeitem'];
            $moves[$key] ??= ['number' => $r['notransaksi'], 'type' => $h['tipe'] === 'KI' ? 'in' : 'out', 'at' => substr((string) $h['tanggal'], 0, 19),
                'supplier' => $supplier($h['kodesupel']), 'code' => (string) $r['kodeitem'], 'qty' => 0, 'value' => 0.0];
            $moves[$key]['qty'] += $qty;
            $moves[$key]['value'] += (float) $r['total'];
        }
        usort($moves, fn ($a, $b) => [$a['at'], $a['number']] <=> [$b['at'], $b['number']]);

        $payments = [];
        foreach ($t['tbl_byrhutanghd'] as $h) {
            if ($h['tipe'] === 'BHKI' && str_starts_with((string) $h['tanggal'], (string) $year)) {
                $payments[$h['notransaksi']] = ['number' => $h['notransaksi'], 'date' => substr((string) $h['tanggal'], 0, 10), 'supplier' => $supplier($h['kodesupel']),
                    'total' => (int) round((float) $h['totalbayar']), 'cash' => $h['carabayar'] === 'TN', 'items' => [], 'from' => null];
            }
        }
        foreach ($t['tbl_byrhutangitem'] as $r) {
            $line = $lines[$r['iddetailitem']] ?? null;
            if (! $line || ! isset($payments[$r['notransaksi']])) {
                continue;
            }
            $p = &$payments[$r['notransaksi']];
            $p['from'] = min($p['from'] ?? '9999', substr($line['at'], 0, 10));
            if ((float) $r['jmllaku'] > 0) {
                $p['items'][] = ['code' => $line['code'], 'qty' => (float) $r['jmllaku'], 'price' => (int) round($line['price'])];
            }
            unset($p);
        }

        return ['moves' => $moves, 'payments' => array_values($payments),
            'flagged' => array_values(array_map(fn ($i) => (string) $i['kodeitem'], array_filter($t['tbl_item'], fn ($i) => $i['konsinyasi'] === 'Y')))];
    }

    /**
     * @param  array<string, int>  $owners  kode item => ID penitip, untuk barang tanpa dokumen KI/RKI
     * @param  array{date: ?string, counts: array<string, int>}|null  $opname  hasil OpnameAnchorService::read
     * @return array{stats: array<string, int>, unowned: list<string>}
     */
    public function run(array $data, int $warehouseId, ?int $userId, array $owners, ?array $opname, bool $apply): array
    {
        DB::beginTransaction();
        try {
            $result = $this->process($data, $warehouseId, $userId, $owners, $opname);
            // Pratinjau = proses sungguhan yang dibatalkan, jadi angkanya persis sama.
            $apply ? DB::commit() : DB::rollBack();
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        return $result;
    }

    private function process(array $data, int $warehouseId, ?int $userId, array $owners, ?array $opname): array
    {
        $products = Product::whereIn('sku', array_merge($data['flagged'], array_column($data['moves'], 'code'), array_map('strval', array_keys($owners))))
            ->get()->keyBy(fn ($p) => (string) $p->sku);
        $stats = ['consignors_new' => 0, 'marked' => 0, 'moves_in' => 0, 'qty_in' => 0, 'moves_out' => 0, 'qty_out' => 0, 'moves_skipped' => 0,
            'missing_product' => 0, 'owner_conflict' => 0, 'payments' => 0, 'payments_total' => 0, 'payments_skipped' => 0];
        $touched = [];

        $consignors = Consignor::all()->keyBy(fn ($c) => mb_strtolower(trim($c->name)));
        $consignor = function (array $s) use (&$consignors, &$stats) {
            $found = $consignors[mb_strtolower($s['name'])] ?? $consignors[mb_strtolower(trim($s['code']))] ?? null;
            if (! $found) {
                $found = $consignors[mb_strtolower($s['name'])] = Consignor::create(['name' => mb_substr($s['name'], 0, 150)]);
                $stats['consignors_new']++;
            }

            return $found;
        };
        $mark = function (Product $p, int $consignorId) use (&$stats, &$touched) {
            if ($p->is_kantin) {
                return false;
            }
            $touched[$p->id] = $p;
            if ($p->consignor_id) {
                return (int) $p->consignor_id === $consignorId;
            }
            $p->update(['consignor_id' => $consignorId]);
            $stats['marked']++;

            return true;
        };

        foreach ($owners as $code => $consignorId) {
            $p = $products[(string) $code] ?? throw new RuntimeException("Barang {$code} tidak ada di aplikasi.");
            if (! $mark($p, Consignor::findOrFail($consignorId)->id)) {
                throw new RuntimeException("Barang {$code} sudah titipan penitip lain atau barang kantin.");
            }
        }

        $done = ConsignmentMovement::where('note', 'like', self::NOTE.'%')->get(['note', 'product_id'])->mapWithKeys(fn ($m) => [$m->note.'|'.$m->product_id => true]);
        $prices = [];
        foreach ($data['moves'] as $m) {
            $p = $products[$m['code']] ?? null;
            if (! $p) {
                $stats['missing_product']++;

                continue;
            }
            $owner = $consignor($m['supplier']);
            if (! $mark($p, $owner->id)) {
                $stats['owner_conflict']++;

                continue;
            }
            if ($m['type'] === 'in') {
                $prices[$p->id][] = [$m['at'], (int) round($m['value'] / $m['qty'])];
            }
            $note = self::NOTE.$m['number'];
            if (isset($done[$note.'|'.$p->id])) {
                $stats['moves_skipped']++;

                continue;
            }
            $movement = ConsignmentMovement::create(['consignor_id' => $owner->id, 'product_id' => $p->id, 'warehouse_id' => $warehouseId, 'type' => $m['type'],
                'qty' => $m['qty'], 'date' => substr($m['at'], 0, 10), 'note' => $note, 'created_by' => $userId]);
            (new StockMutation)->forceFill(['product_id' => $p->id, 'warehouse_id' => $warehouseId, 'reference_type' => 'consignment', 'reference_id' => $movement->id,
                'mutation_type' => $m['type'], 'qty' => $m['qty'], 'stock_before' => 0, 'stock_after' => 0, 'created_by' => $userId,
                'notes' => ($m['type'] === 'in' ? 'Titip masuk konsinyasi: ' : 'Ditarik penitip: ').$note, 'created_at' => $m['at'], 'updated_at' => $m['at']])->save();
            $stats['moves_'.$m['type']]++;
            $stats['qty_'.$m['type']] += $m['qty'];
        }

        $stats += $this->restock($touched, $warehouseId, $userId, $opname);
        $stats += $this->recost($touched, $prices);
        foreach ($data['payments'] as $pay) {
            $this->payment($pay, $consignor($pay['supplier']), $products, $userId, $stats);
        }

        $unowned = Product::whereIn('sku', $data['flagged'])->whereNull('consignor_id')->where('is_kantin', false)->orderBy('title')->pluck('title')->all();

        return ['stats' => $stats, 'unowned' => $unowned];
    }

    /** @param  array<int, Product>  $touched */
    private function restock(array $touched, int $warehouseId, ?int $userId, ?array $opname): array
    {
        $ids = array_keys($touched);
        $out = ['negative_before' => Product::whereKey($ids)->where('stock', '<', 0)->count(), 'stock_before' => (int) Product::whereKey($ids)->sum('stock')];
        $counts = [];
        foreach ($touched as $p) {
            isset($opname['counts'][(string) $p->sku])
                ? $counts[(string) $p->sku] = $opname['counts'][(string) $p->sku]
                : $this->anchor->rebuild($p->id, $warehouseId);
        }
        if ($counts) {
            $this->anchor->anchor($counts, $opname['date'], $warehouseId, true, $userId);
        }

        return $out + ['negative_after' => Product::whereKey($ids)->where('stock', '<', 0)->count(), 'stock_after' => (int) Product::whereKey($ids)->sum('stock')];
    }

    /**
     * Penjualan iPos barang titipan: catat penitip + bagian penitip (harga titip saat terjual), dan sesuaikan laba barisnya.
     *
     * @param  array<int, Product>  $touched
     * @param  array<int, list<array{0: string, 1: int}>>  $prices
     */
    private function recost(array $touched, array $prices): array
    {
        $out = ['sales_lines' => 0, 'sales_amount' => 0, 'sales_cost' => 0, 'profit_unmatched' => 0];
        $sales = DB::table('transaction_details as d')->join('transactions as t', 't.id', '=', 'd.transaction_id')
            ->where('t.note', IposSalesImportService::NOTE)->whereIn('d.product_id', array_keys($touched))->distinct()->get(['t.id', 't.created_at', 't.discount']);
        foreach ($sales as $t) {
            $details = DB::table('transaction_details')->where('transaction_id', $t->id)->orderBy('id')->get();
            // Impor penjualan membuat satu baris laba per baris barang, berurutan.
            $profits = DB::table('profits')->where('transaction_id', $t->id)->orderBy('id')->pluck('id');
            $subtotal = max(1, (int) $details->sum('price'));
            foreach ($details as $i => $d) {
                $p = $touched[$d->product_id] ?? null;
                if (! $p) {
                    continue;
                }
                $price = $prices[$p->id][0][1] ?? (int) $p->buy_price;
                foreach ($prices[$p->id] ?? [] as [$at, $value]) {
                    $price = $at <= $t->created_at ? $value : $price;
                }
                $cost = (int) round((float) $d->qty * (float) ($d->conversion_factor ?? 1) * $price);
                DB::table('transaction_details')->where('id', $d->id)->update(['consignor_id' => $p->consignor_id, 'consignment_cost' => $cost]);
                $profits->count() === $details->count()
                    ? DB::table('profits')->where('id', $profits[$i])->update(['total' => (int) $d->price - (int) round($t->discount * $d->price / $subtotal) - $cost])
                    : $out['profit_unmatched']++;
                $out['sales_lines']++;
                $out['sales_amount'] += (int) $d->price;
                $out['sales_cost'] += $cost;
            }
        }

        return $out;
    }

    private function payment(array $pay, Consignor $consignor, $products, ?int $userId, array &$stats): void
    {
        if (ConsignmentPayment::where('number', $pay['number'])->exists()) {
            $stats['payments_skipped']++;

            return;
        }
        $from = $pay['from'] ?? $pay['date'];
        $items = [];
        foreach ($pay['items'] as $i) {
            $p = $products[$i['code']] ?? null;
            $row = &$items[$i['code'].'|'.$i['price']];
            $qty = ($row['qty'] ?? 0) + $i['qty'];
            $sell = $p ? (int) round((float) DB::table('transaction_details')->where('product_id', $p->id)
                ->whereBetween('created_at', [Carbon::parse($from)->startOfDay(), Carbon::parse($pay['date'])->endOfDay()])->avg('unit_price')) : 0;
            $sell = $sell ?: (int) $p?->sell_price;
            $row = ['product_id' => $p?->id, 'title' => $p?->title ?? '(barang dihapus)', 'unit' => 'PCS', 'qty' => $qty == (int) $qty ? (int) $qty : $qty, 'stock' => 0,
                'consign_price' => $i['price'], 'sell_price' => $sell, 'sales' => (int) round($qty * $sell), 'payment' => (int) round($qty * $i['price'])];
            unset($row);
        }
        // seq 0: nomor iPos tidak ikut urutan nomor Instruksi Pembayaran koperasi (NN/IP-NAP/...).
        ConsignmentPayment::create(['number' => $pay['number'], 'year' => (int) substr($pay['date'], 0, 4), 'seq' => 0, 'consignor_id' => $consignor->id, 'date' => $pay['date'],
            'period_from' => $from, 'period_to' => $pay['date'], 'items' => array_values($items), 'total' => $pay['total'], 'sales_total' => array_sum(array_column($items, 'sales')),
            'status' => 'paid', 'paid_at' => $pay['date'], 'cash_account' => $pay['cash'] ? '11104' : '11102', 'created_by' => $userId]);
        $stats['payments']++;
        $stats['payments_total'] += $pay['total'];
    }
}
