<?php

namespace App\Http\Controllers\Apps;

use App\Exports\ArrayExport;
use App\Exports\TransactionsExport;
use App\Http\Controllers\Controller;
use App\Models\Outlet;
use App\Models\Product;
use App\Services\Cooperative\ImportFileStore;
use App\Services\Inventory\ProductImportService;
use App\Services\OutletAccessService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Maatwebsite\Excel\Facades\Excel;
use RuntimeException;

class ImportExportController extends Controller
{
    public function __construct(
        private readonly OutletAccessService $outletAccessService,
        private readonly ProductImportService $products,
        private readonly ImportFileStore $files,
    ) {}

    public function exportTransactions(Request $request)
    {
        $warehouseIds = $request->user()->isSuperAdmin()
            ? null
            : $this->outletAccessService->warehousesFor($request->user())->pluck('id')->all();
        $includeLegacy = Outlet::active()->count() <= 1;

        return Excel::download(new TransactionsExport($request, $warehouseIds, $includeLegacy), 'transaksi.xlsx');
    }

    /** Mengikuti saringan halaman Produk; berkasnya bisa langsung diunggah lagi. */
    public function exportProducts(Request $request)
    {
        $rows = Product::listFilter($request->only(['search', 'category_id']))->with(['category:id,name', 'consignor:id,name'])
            ->withMin(['batches as nearest_expiry' => fn ($q) => $q->where('stock', '>', 0)], 'expired_at')
            ->orderBy('title')->get()->map(fn (Product $p) => ProductImportService::exportRow($p))->all();

        return Excel::download(new ArrayExport(ProductImportService::HEADINGS, $rows, ProductImportService::TEXT_COLUMNS), 'produk-'.now()->format('Ymd').'.xlsx');
    }

    public function productTemplate()
    {
        return Excel::download(new ArrayExport(ProductImportService::HEADINGS, [
            ['8990000000001', 'CONTOH-1', 'Contoh Barang', 'Minuman', 4000, 5000, 12, 2, 50, 'exclusive', 11, '', '', ''],
        ], ProductImportService::TEXT_COLUMNS), 'template-produk.xlsx');
    }

    public function productImport(Request $request)
    {
        $token = $request->query('token');
        $path = $this->files->path('products', $token);
        if ($token && ! $path) {
            return to_route('products.import')->with('error', 'File pratinjau sudah kedaluwarsa. Unggah ulang.');
        }
        $preview = null;
        if ($path) {
            try {
                $rows = array_values($this->products->classify($this->products->parse($path)));
            } catch (RuntimeException $e) {
                $this->files->forget('products', $token);

                return to_route('products.import')->with('error', $e->getMessage());
            }
            $preview = ['token' => $token, 'rows' => $rows, 'counts' => array_count_values(array_column($rows, 'status'))];
        }

        return Inertia::render('Dashboard/Products/Import', ['preview' => $preview, 'fieldLabels' => ProductImportService::FIELD_LABELS]);
    }

    public function previewProducts(Request $request)
    {
        $request->validate(['file' => ['required', 'file', 'mimes:xlsx,xls,csv', 'max:10240']]);

        return to_route('products.import', ['token' => $this->files->put($request->file('file'), 'products')]);
    }

    public function commitProducts(Request $request)
    {
        $validated = $request->validate([
            'token' => ['required', 'uuid'],
            'actions' => ['array'],
            'actions.*' => ['string', 'regex:/^(create|update|skip|update:\d+)$/'],
        ]);
        $path = $this->files->path('products', $validated['token']);
        if (! $path) {
            return to_route('products.import')->with('error', 'File pratinjau sudah kedaluwarsa. Unggah ulang.');
        }
        $summary = $this->products->commit(
            $this->products->classify($this->products->parse($path)),
            $validated['actions'] ?? [],
            $this->outletAccessService->warehousesFor($request->user())->first(),
            $request->user()->id,
        );
        $this->files->forget('products', $validated['token']);

        return to_route('products.index')->with('success', "Unggah produk selesai: {$summary['created']} baru, {$summary['updated']} diperbarui, {$summary['skipped']} dilewati.");
    }
}
