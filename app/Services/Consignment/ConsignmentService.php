<?php

namespace App\Services\Consignment;

use App\Models\Consignor;
use App\Models\ConsignmentMovement;
use App\Models\ConsignmentPayment;
use App\Models\Product;
use App\Models\ProductWarehouse;
use App\Models\SalesReturnItem;
use App\Services\Accounting\AutoJournalService;
use App\Services\StockMutationService;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Konsinyasi: penitip menaruh barang, koperasi menjual, tiap periode koperasi membayar
 * bagian penitip (harga titip x terjual) lewat Instruksi Pembayaran. Barang bukan milik
 * koperasi, jadi titip/tarik hanya mengubah stok (tanpa jurnal persediaan).
 */
class ConsignmentService
{
    public function __construct(private readonly StockMutationService $mutations) {}

    /** Titip masuk (in) atau tarik keluar (out). */
    public function move(Consignor $consignor, Product $product, ?int $warehouseId, string $type, int $qty, string $date, ?string $note, ?int $userId): ConsignmentMovement
    {
        if ((int) $product->consignor_id !== (int) $consignor->id) {
            throw ValidationException::withMessages(['product_id' => 'Barang ini bukan titipan penitip tersebut.']);
        }
        if ($qty <= 0) {
            throw ValidationException::withMessages(['qty' => 'Jumlah harus lebih dari 0.']);
        }

        return DB::transaction(function () use ($consignor, $product, $warehouseId, $type, $qty, $date, $note, $userId) {
            $product = Product::whereKey($product->id)->lockForUpdate()->first();
            $pivot = $warehouseId ? ProductWarehouse::firstOrCreate(['product_id' => $product->id, 'warehouse_id' => $warehouseId], ['stock' => 0]) : null;
            if ($pivot) {
                $pivot = ProductWarehouse::whereKey($pivot->id)->lockForUpdate()->first();
            }
            $available = $pivot ? (int) $pivot->stock : (int) $product->stock;
            if ($type === 'out' && $qty > $available) {
                throw ValidationException::withMessages(['qty' => "Stok titipan di gudang ini tinggal {$available}."]);
            }
            $delta = $type === 'in' ? $qty : -$qty;
            $before = (int) $product->stock;
            $product->increment('stock', $delta);
            $pivot?->increment('stock', $delta);

            $movement = ConsignmentMovement::create([
                'consignor_id' => $consignor->id, 'product_id' => $product->id, 'warehouse_id' => $warehouseId, 'type' => $type,
                'qty' => $qty, 'date' => $date, 'note' => $note, 'created_by' => $userId,
            ]);
            $this->mutations->recordMutation($product, $warehouseId, 'consignment', $movement->id, $type, $qty, $before, $before + $delta,
                ($type === 'in' ? 'Titip masuk konsinyasi' : 'Ditarik penitip').($note ? ': '.$note : ''), $userId);

            return $movement;
        });
    }

    /**
     * Barang titipan yang dikembalikan pembeli (retur selesai), dihitung di tanggal returnya.
     *
     * @return Collection<int, object{consignor_id:int,product_id:int,qty:float,sales:int,cost:int}>
     */
    private function returned(?int $consignorId = null, ?array $range = null): Collection
    {
        return DB::table('sales_return_items as i')->join('sales_returns as r', 'r.id', '=', 'i.sales_return_id')->join('transaction_details as d', 'd.id', '=', 'i.transaction_detail_id')
            ->whereNotNull('d.consignor_id')->where('r.status', 'completed')
            ->when($consignorId, fn ($q) => $q->where('d.consignor_id', $consignorId))->when($range, fn ($q) => $q->whereBetween('r.completed_at', $range))
            ->get(['d.consignor_id', 'd.product_id', 'd.qty as sold', 'd.conversion_factor', 'd.consignment_cost', 'i.qty_return', 'i.subtotal'])
            ->map(fn ($r) => (object) ['consignor_id' => (int) $r->consignor_id, 'product_id' => (int) $r->product_id, 'qty' => $r->qty_return * (float) ($r->conversion_factor ?? 1),
                'sales' => (int) $r->subtotal, 'cost' => SalesReturnItem::consignorPart((int) $r->consignment_cost, $r->sold, $r->qty_return)]);
    }

    /**
     * Rincian barang titipan yang terjual dalam periode (dari kasir) dikurangi retur di periode itu, per barang.
     *
     * @return list<array{product_id:int,title:string,unit:string,qty:float,returned:float,stock:int,consign_price:int,sell_price:int,sales:int,payment:int}>
     */
    public function salesRows(Consignor $consignor, string $from, string $to): array
    {
        $range = [Carbon::parse($from)->startOfDay(), Carbon::parse($to)->endOfDay()];
        $rows = DB::table('transaction_details as d')
            ->join('transactions as t', 't.id', '=', 'd.transaction_id')
            ->where('d.consignor_id', $consignor->id)
            ->whereBetween('t.created_at', $range)
            ->groupBy('d.product_id')
            ->selectRaw('d.product_id, SUM(d.qty * COALESCE(d.conversion_factor, 1)) as qty, SUM(d.price) as sales, SUM(d.consignment_cost) as cost')
            ->get()->keyBy('product_id');
        $returns = $this->returned($consignor->id, $range)->groupBy('product_id');
        // Retur atas penjualan periode lalu tetap mengurangi pembayaran periode ini.
        $rows = $rows->keys()->merge($returns->keys())->unique()->map(function ($id) use ($rows, $returns) {
            $back = $returns[$id] ?? collect();

            return (object) ['product_id' => $id, 'returned' => (float) $back->sum('qty'), 'qty' => (float) ($rows[$id]->qty ?? 0) - $back->sum('qty'),
                'sales' => (int) ($rows[$id]->sales ?? 0) - $back->sum('sales'), 'cost' => (int) ($rows[$id]->cost ?? 0) - $back->sum('cost')];
        })->reject(fn ($r) => $r->returned && ! $r->qty && ! $r->sales && ! $r->cost)->values();
        $products = Product::with('units')->whereIn('id', $rows->pluck('product_id'))->get()->keyBy('id');

        return $rows->map(function ($r) use ($products) {
            $p = $products[$r->product_id] ?? null;
            $qty = (float) $r->qty;

            return [
                'product_id' => (int) $r->product_id,
                'title' => $p?->title ?? '(barang dihapus)',
                'unit' => strtoupper((string) ($p?->units->firstWhere('pivot.is_base', true)?->name ?? 'PCS')),
                'qty' => $qty == (int) $qty ? (int) $qty : round($qty, 2),
                'returned' => $r->returned == (int) $r->returned ? (int) $r->returned : round($r->returned, 2),
                'stock' => (int) ($p?->stock ?? 0),
                'consign_price' => $qty ? (int) round($r->cost / $qty) : (int) ($p?->buy_price ?? 0),
                'sell_price' => (int) ($p?->sell_price ?? 0),
                'sales' => (int) $r->sales,
                'payment' => (int) $r->cost,
            ];
        })->sortBy('title')->values()->all();
    }

    /** Awal periode berikutnya: sehari sesudah IP terakhir, atau awal bulan ini. */
    public function nextPeriodFrom(Consignor $consignor): string
    {
        $last = $consignor->payments()->max('period_to');

        return $last ? Carbon::parse($last)->addDay()->toDateString() : now()->startOfMonth()->toDateString();
    }

    /**
     * Ke mana stok titipan berkurang, per barang: terjual (jadi hutang ke penitip) atau ditarik (kembali ke penitip).
     * `adjust` = selisih lain (stock opname, retur, dsb.), jadi masuk - terjual - ditarik + adjust = stok.
     *
     * @return Collection<int, array{consignor_id:int,stock:int,in:int,sold:int,out:int,adjust:int}>
     */
    public function flows(?int $consignorId = null): Collection
    {
        $moved = DB::table('consignment_movements as m')->join('products as p', fn ($j) => $j->on('p.id', '=', 'm.product_id')->on('p.consignor_id', '=', 'm.consignor_id'))
            ->groupBy('m.product_id')
            ->selectRaw("m.product_id, SUM(CASE WHEN m.type = 'in' THEN m.qty ELSE 0 END) as qty_in, SUM(CASE WHEN m.type = 'out' THEN m.qty ELSE 0 END) as qty_out")
            ->get()->keyBy('product_id');
        $sold = DB::table('transaction_details as d')->join('products as p', fn ($j) => $j->on('p.id', '=', 'd.product_id')->on('p.consignor_id', '=', 'd.consignor_id'))
            ->groupBy('d.product_id')->selectRaw('d.product_id, SUM(d.qty * COALESCE(d.conversion_factor, 1)) as qty')->pluck('qty', 'product_id');

        return Product::whereNotNull('consignor_id')->when($consignorId, fn ($q) => $q->where('consignor_id', $consignorId))
            ->get(['id', 'consignor_id', 'stock'])->mapWithKeys(function ($p) use ($moved, $sold) {
                $in = (int) ($moved[$p->id]->qty_in ?? 0);
                $out = (int) ($moved[$p->id]->qty_out ?? 0);
                $qty = (int) round((float) ($sold[$p->id] ?? 0));

                return [$p->id => ['consignor_id' => (int) $p->consignor_id, 'stock' => (int) $p->stock, 'in' => $in, 'sold' => $qty, 'out' => $out,
                    'adjust' => (int) $p->stock - ($in - $qty - $out)]];
            });
    }

    /** Riwayat stok titipan satu penitip: titip masuk (in), terjual (sold), ditarik (out), penyesuaian (adjust). */
    public function history(Consignor $consignor, ?string $search = null, ?string $month = null): Builder
    {
        $moves = DB::table('consignment_movements')->where('consignor_id', $consignor->id)
            ->selectRaw('type as kind, id as row_id, product_id, warehouse_id, qty, date as happened_at, note, NULL as sales, NULL as cost');
        $sales = DB::table('transaction_details as d')->join('transactions as t', 't.id', '=', 'd.transaction_id')->where('d.consignor_id', $consignor->id)
            ->selectRaw("'sold' as kind, d.id as row_id, d.product_id, t.warehouse_id, d.qty * COALESCE(d.conversion_factor, 1) as qty, t.created_at as happened_at, t.invoice as note, d.price as sales, d.consignment_cost as cost");
        // Gerakan titip/tarik dan penjualan sudah ada di atas; sisanya opname, retur, penerimaan, dsb.
        $adjusts = DB::table('stock_mutations')->whereIn('product_id', $consignor->products()->select('id'))
            ->whereNotIn('reference_type', ['consignment', 'transaction', 'dine_order'])
            ->selectRaw("'adjust' as kind, id as row_id, product_id, warehouse_id, CASE mutation_type WHEN 'in' THEN qty WHEN 'out' THEN -qty ELSE stock_after - stock_before END as qty, created_at as happened_at, notes as note, NULL as sales, NULL as cost");

        return DB::query()->fromSub($moves->unionAll($sales)->unionAll($adjusts), 'h')
            ->leftJoin('products as p', 'p.id', '=', 'h.product_id')->leftJoin('warehouses as w', 'w.id', '=', 'h.warehouse_id')
            ->when($search, fn ($q) => $q->where('p.title', 'like', "%{$search}%"))
            ->when($month, fn ($q) => $q->whereBetween('h.happened_at', [Carbon::parse($month.'-01')->startOfMonth(), Carbon::parse($month.'-01')->endOfMonth()]));
    }

    /** Ringkasan hutang ke penitip: total bagian penitip dari penjualan − retur − yang sudah dibayar. */
    public function balances(): array
    {
        $owed = DB::table('transaction_details')->whereNotNull('consignor_id')->groupBy('consignor_id')
            ->selectRaw('consignor_id, SUM(consignment_cost) as cost, SUM(price) as sales')->get()->keyBy('consignor_id');
        $returns = $this->returned()->groupBy('consignor_id');
        $paid = ConsignmentPayment::where('status', 'paid')->groupBy('consignor_id')->selectRaw('consignor_id, SUM(total) as t')->pluck('t', 'consignor_id');
        $billed = ConsignmentPayment::groupBy('consignor_id')->selectRaw('consignor_id, SUM(total) as t')->pluck('t', 'consignor_id');
        $stock = Product::whereNotNull('consignor_id')->groupBy('consignor_id')
            ->selectRaw('consignor_id, COUNT(*) as items, SUM(stock) as qty, SUM(stock * sell_price) as value')->get()->keyBy('consignor_id');
        $flows = $this->flows()->groupBy('consignor_id');
        $out = [];
        foreach (Consignor::pluck('id') as $id) {
            $back = $returns[$id] ?? collect();
            $cost = (int) ($owed[$id]->cost ?? 0) - $back->sum('cost');
            $out[$id] = [
                'sales' => (int) ($owed[$id]->sales ?? 0) - $back->sum('sales'), 'owed' => $cost, 'paid' => (int) ($paid[$id] ?? 0),
                'unbilled' => $cost - (int) ($billed[$id] ?? 0), 'balance' => $cost - (int) ($paid[$id] ?? 0),
                'items' => (int) ($stock[$id]->items ?? 0), 'stock' => (int) ($stock[$id]->qty ?? 0), 'stock_value' => (int) ($stock[$id]->value ?? 0),
            ] + collect(['in', 'sold', 'out', 'adjust'])->mapWithKeys(fn ($k) => [$k => (int) ($flows[$id] ?? collect())->sum($k)])->all();
        }

        return $out;
    }

    public function createPayment(Consignor $consignor, array $data, ?int $userId): ConsignmentPayment
    {
        $items = $this->salesRows($consignor, $data['period_from'], $data['period_to']);
        if (! $items) {
            throw ValidationException::withMessages(['period_from' => 'Tidak ada barang titipan yang terjual di periode ini.']);
        }
        $total = array_sum(array_column($items, 'payment'));
        if ($total < 0) {
            throw ValidationException::withMessages(['period_from' => 'Retur di periode ini lebih besar dari penjualannya. Perpanjang periodenya supaya retur terpotong dari penjualan berikutnya.']);
        }
        $number = trim($data['number'] ?? '') ?: DocumentNumber::next('consignment', $data['date']);
        $seq = DocumentNumber::parseSeq($number) ?? DocumentNumber::nextSeq('consignment', $data['date']);
        if (ConsignmentPayment::where('number', $number)->exists()) {
            throw ValidationException::withMessages(['number' => "Nomor {$number} sudah dipakai."]);
        }

        return ConsignmentPayment::create([
            'number' => $number, 'year' => Carbon::parse($data['date'])->year, 'seq' => $seq, 'consignor_id' => $consignor->id,
            'date' => $data['date'], 'period_from' => $data['period_from'], 'period_to' => $data['period_to'], 'items' => $items,
            'total' => $total, 'sales_total' => array_sum(array_column($items, 'sales')),
            'signer' => $data['signer'] ?? null, 'created_by' => $userId,
        ]);
    }

    public function markPaid(ConsignmentPayment $payment, string $date, string $cashAccount): void
    {
        $payment->update(['status' => 'paid', 'paid_at' => $date, 'cash_account' => $cashAccount]);
        AutoJournalService::markDirty('consignment_payment', (string) $payment->id);
    }
}
