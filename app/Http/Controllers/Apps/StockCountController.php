<?php

namespace App\Http\Controllers\Apps;

use App\Exports\ArrayExport;
use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\StockOpname;
use App\Models\Warehouse;
use App\Services\Cooperative\ImportFileStore;
use App\Services\Inventory\StockCountService;
use App\Services\OutletAccessService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Maatwebsite\Excel\Facades\Excel;
use RuntimeException;

/** Stock opname lewat Excel: unduh lembar hitung per tanggal → isi → unggah → periksa selisih & penjelasan → jadi draf. */
class StockCountController extends Controller
{
    public function __construct(
        private readonly StockCountService $counts,
        private readonly ImportFileStore $files,
        private readonly OutletAccessService $access,
    ) {}

    public function index(Request $request)
    {
        $token = $request->query('token');
        $preview = null;
        $path = $this->files->path('stock-count', $token);
        if ($token && ! $path) {
            return to_route('stock-opnames.count')->with('error', 'File pratinjau sudah kedaluwarsa. Unggah ulang.');
        }
        if ($path) {
            $warehouse = $this->warehouse($request);
            try {
                $read = $this->counts->read($path, $warehouse->id);
            } catch (RuntimeException $e) {
                $this->files->forget('stock-count', $token);

                return to_route('stock-opnames.count')->with('error', $e->getMessage());
            }
            $preview = [
                'token' => $token, 'rows' => $read['rows'], 'at' => $read['at']->toIso8601String(),
                'warehouse' => $warehouse->only(['id', 'name']), 'draft' => $this->counts->draftFor($read['at'], $warehouse->id)?->code,
            ];
        }

        return Inertia::render('Dashboard/StockOpnames/Count', [
            'preview' => $preview,
            'warehouses' => $this->access->warehousesFor($request->user())->map->only(['id', 'code', 'name'])->values(),
            'categories' => Category::orderBy('name')->get(['id', 'name']),
            'today' => now()->toDateString(),
        ]);
    }

    public function sheet(Request $request)
    {
        $filters = $request->validate([
            'date' => ['required', 'date', 'before_or_equal:today'],
            'warehouse_id' => ['required', 'integer'],
            'category_id' => ['nullable', 'integer'],
            'search' => ['nullable', 'string', 'max:100'],
        ]);
        $warehouse = $this->warehouse($request);
        $at = StockCountService::moment($filters['date']);
        $stock = $this->counts->stockAt($at, $warehouse->id);
        $rows = $this->counts->products($filters)->values()->map(fn ($p, $i) => [
            $p->barcode, $p->sku, $p->title, $p->category?->name, (int) ($stock[$p->id] ?? 0), null,
            sprintf('=IF(F%1$d="","",F%1$d-E%1$d)', $i + 2), null, $at->format('Y-m-d H:i:s'),
        ])->all();

        return Excel::download(
            new ArrayExport(StockCountService::HEADINGS, $rows, ['A' => '@', 'B' => '@', 'I' => '@'], ['G']),
            'stock-opname-'.$at->format('Ymd').'.xlsx',
        );
    }

    public function preview(Request $request)
    {
        $request->validate(['file' => ['required', 'file', 'mimes:xlsx,xls,csv', 'max:10240'], 'warehouse_id' => ['required', 'integer']]);
        $warehouse = $this->warehouse($request);

        return to_route('stock-opnames.count', ['token' => $this->files->put($request->file('file'), 'stock-count'), 'warehouse_id' => $warehouse->id]);
    }

    public function commit(Request $request)
    {
        $data = $request->validate([
            'token' => ['required', 'uuid'],
            'warehouse_id' => ['required', 'integer'],
            'reasons' => ['array'],
            'reasons.*' => ['nullable', 'string', 'max:255'],
        ]);
        $warehouse = $this->warehouse($request);
        $path = $this->files->path('stock-count', $data['token']);
        if (! $path) {
            return to_route('stock-opnames.count')->with('error', 'File pratinjau sudah kedaluwarsa. Unggah ulang.');
        }

        $read = $this->counts->read($path, $warehouse->id);
        $rows = [];
        $missing = [];
        foreach ($read['rows'] as $row) {
            if ($row['error']) {
                continue;
            }
            $row['reason'] = trim((string) ($data['reasons'][$row['row']] ?? $row['reason']));
            if ($row['difference'] !== 0 && $row['reason'] === '') {
                $missing["reasons.{$row['row']}"] = 'Penjelasan selisih wajib diisi.';
            }
            $rows[] = $row;
        }
        if ($missing !== []) {
            throw ValidationException::withMessages($missing + ['reasons' => count($missing).' barang berselisih belum ada penjelasannya.']);
        }
        if ($rows === []) {
            return back()->with('error', 'Tidak ada baris yang bisa disimpan. Isi kolom Stok Fisik di Excel lebih dulu.');
        }

        $opname = DB::transaction(function () use ($read, $rows, $warehouse, $request) {
            $opname = $this->counts->draftFor($read['at'], $warehouse->id) ?? StockOpname::create([
                'code' => StockOpname::newCode(), 'warehouse_id' => $warehouse->id, 'count_at' => $read['at'], 'status' => 'draft',
                'notes' => 'Lembar hitung Excel', 'created_by' => $request->user()->id,
            ]);
            foreach ($rows as $row) {
                $opname->items()->updateOrCreate(['product_id' => $row['product_id']], [
                    'system_stock' => $row['system'], 'physical_stock' => $row['physical'], 'difference' => $row['difference'],
                    'adjustment_reason' => $row['difference'] === 0 ? null : $row['reason'],
                ]);
            }

            return $opname;
        });
        $this->files->forget('stock-count', $data['token']);

        return to_route('stock-opnames.show', $opname)->with('success', count($rows).' barang masuk ke draf '.$opname->code.'. Stok baru berubah setelah difinalkan.');
    }

    private function warehouse(Request $request): Warehouse
    {
        $warehouse = Warehouse::findOrFail($request->integer('warehouse_id'));
        abort_unless($this->access->canUseWarehouse($request->user(), $warehouse), 403);

        return $warehouse;
    }
}
