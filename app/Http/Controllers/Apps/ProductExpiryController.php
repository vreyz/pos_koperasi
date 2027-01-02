<?php

namespace App\Http\Controllers\Apps;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\ProductWarehouse;
use App\Models\Warehouse;
use App\Services\BatchService;
use App\Services\OutletAccessService;
use Illuminate\Http\Request;
use Inertia\Inertia;

/** Menu Kedaluwarsa Barang: tanggal kedaluwarsa per barang, peringatan, dan pengeluaran dari stok. */
class ProductExpiryController extends Controller
{
    public function __construct(private readonly BatchService $batches, private readonly OutletAccessService $access) {}

    public function index(Request $request)
    {
        $warehouses = $this->access->warehousesFor($request->user())->pluck('name', 'id');
        $batches = ProductBatch::with('product:id,title,barcode,buy_price,consignor_id')->whereIn('warehouse_id', $warehouses->keys())
            ->where('stock', '>', 0)->whereNotNull('expired_at')->orderBy('expired_at')->get();
        $dated = ProductBatch::whereIn('warehouse_id', $warehouses->keys())->where('stock', '>', 0)->whereNotNull('expired_at')
            ->groupBy('product_id', 'warehouse_id')->selectRaw('product_id, warehouse_id, SUM(stock) as qty')->get()
            ->keyBy(fn ($r) => "{$r->product_id}-{$r->warehouse_id}");
        $stocks = ProductWarehouse::query()->join('products', 'products.id', '=', 'product_warehouse.product_id')
            ->whereIn('product_warehouse.warehouse_id', $warehouses->keys())->where('products.is_composite', false)->orderBy('products.title')
            ->get(['products.id as product_id', 'products.title', 'products.barcode', 'products.no_expiry', 'product_warehouse.warehouse_id', 'product_warehouse.stock'])
            ->map(function ($r) use ($dated, $warehouses) {
                $qty = (int) ($dated["{$r->product_id}-{$r->warehouse_id}"]->qty ?? 0);

                return ['product_id' => (int) $r->product_id, 'warehouse_id' => (int) $r->warehouse_id, 'title' => $r->title, 'barcode' => $r->barcode,
                    'warehouse' => $warehouses[$r->warehouse_id], 'stock' => (int) $r->stock, 'dated' => $qty,
                    'undated' => max(0, (int) $r->stock - $qty), 'no_expiry' => (bool) $r->no_expiry];
            });

        return Inertia::render('Dashboard/ProductExpiry/Index', [
            'batches' => $batches->map(fn ($b) => [
                'id' => $b->id, 'product_id' => $b->product_id, 'title' => $b->product?->title, 'barcode' => $b->product?->barcode,
                'warehouse' => $warehouses[$b->warehouse_id], 'batch_number' => $b->batch_number, 'expired_at' => $b->expired_at->toDateString(),
                'days_left' => (int) today()->diffInDays($b->expired_at), 'stock' => (int) $b->stock,
                'value' => (int) round($b->stock * ($b->unit_cost ?? (float) $b->product?->buy_price)), 'consigned' => (bool) $b->product?->consignor_id,
            ]),
            'undated' => $stocks->filter(fn ($r) => $r['undated'] > 0 && ! $r['no_expiry'])->values(),
            'over' => $stocks->filter(fn ($r) => $r['dated'] > 0 && $r['dated'] > $r['stock'])->values(),
            'exempt' => $stocks->filter(fn ($r) => $r['no_expiry'])->unique('product_id')->values(),
            'focus' => $request->integer('product') ? Product::find($request->integer('product'), ['id', 'title', 'no_expiry']) : null,
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'product_id' => ['required', 'integer', 'exists:products,id'],
            'warehouse_id' => ['required', 'integer', 'exists:warehouses,id'],
            'expired_at' => ['required', 'date', 'after:2000-01-01'],
            'qty' => ['required', 'integer', 'min:1'],
            'batch_number' => ['nullable', 'string', 'max:100'],
        ]);
        $this->authorizeWarehouse($request, (int) $data['warehouse_id']);
        $this->batches->assign((int) $data['product_id'], (int) $data['warehouse_id'], (int) $data['qty'], $data['expired_at'], $data['batch_number'] ?? null);

        return back()->with('success', 'Tanggal kedaluwarsa dicatat.');
    }

    public function update(Request $request, ProductBatch $batch)
    {
        $this->authorizeWarehouse($request, $batch->warehouse_id);
        $data = $request->validate(['expired_at' => ['required', 'date', 'after:2000-01-01'], 'qty' => ['required', 'integer', 'min:1']]);
        $this->batches->correct($batch, $data['expired_at'], (int) $data['qty']);

        return back()->with('success', 'Tanggal kedaluwarsa diperbaiki.');
    }

    public function destroy(Request $request, ProductBatch $batch)
    {
        $this->authorizeWarehouse($request, $batch->warehouse_id);
        $this->batches->forget($batch);

        return back()->with('success', 'Catatan tanggal dihapus. Stok barang tidak berubah.');
    }

    public function dispose(Request $request, ProductBatch $batch)
    {
        $this->authorizeWarehouse($request, $batch->warehouse_id);
        $data = $request->validate(['qty' => ['required', 'integer', 'min:1'], 'note' => ['nullable', 'string', 'max:150']]);
        $this->batches->dispose($batch, (int) $data['qty'], $data['note'] ?? null, $request->user()?->id);

        return back()->with('success', $data['qty'].' unit kedaluwarsa dikeluarkan dari stok.');
    }

    /** Tandai/batalkan "tidak punya kedaluwarsa" untuk beberapa barang sekaligus. */
    public function exempt(Request $request)
    {
        $data = $request->validate(['product_ids' => ['required', 'array', 'min:1'], 'product_ids.*' => ['integer', 'exists:products,id'], 'no_expiry' => ['required', 'boolean']]);
        $n = Product::whereKey($data['product_ids'])->update(['no_expiry' => $data['no_expiry']]);

        return back()->with('success', $data['no_expiry'] ? "{$n} barang ditandai tidak punya kedaluwarsa." : "{$n} barang kembali perlu tanggal.");
    }

    private function authorizeWarehouse(Request $request, int $warehouseId): void
    {
        abort_unless($this->access->canUseWarehouse($request->user(), Warehouse::findOrFail($warehouseId)), 403);
    }
}
