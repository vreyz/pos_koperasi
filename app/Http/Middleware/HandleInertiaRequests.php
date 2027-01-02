<?php

namespace App\Http\Middleware;

use App\Http\Controllers\Apps\MenuSettingController;
use App\Models\CashierShift;
use App\Models\DineOrder;
use App\Models\Outlet;
use App\Models\Payable;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\Receivable;
use App\Models\Setting;
use App\Models\Transaction;
use App\Services\CashierShiftService;
use App\Services\ListExport;
use App\Services\OutletAccessService;
use App\Services\PayableAgingService;
use App\Services\ReceivableService;
use App\Support\Letterhead;
use App\Support\ProductionSecurityBaseline;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';

    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    public function share(Request $request): array
    {
        // Dihitung sekali, dan hanya kalau halaman yang dikirim memang memintanya (simpan data dan
        // permintaan sebagian tidak perlu menghitung notifikasi, piutang, dan profil toko).
        $loaded = null;
        $data = function (string $key) use ($request, &$loaded) {
            $loaded ??= $this->userData($request);

            return $loaded[$key];
        };
        $shared = fn (string $key) => fn () => $data($key);

        return [
            ...parent::share($request),
            'auth' => fn () => [
                'user' => $request->user(),
                'permissions' => $request->user() ? $request->user()->getPermissions() : [],
                'super' => $request->user() ? $request->user()->isSuperAdmin() : false,
                'completedTours' => $request->user()?->completed_tours ?? [],
                'currentOutlet' => $data('activeOutlet')?->only(['id', 'code', 'name']),
                'outlets' => $data('availableOutlets')->map(fn (Outlet $outlet) => $outlet->only(['id', 'code', 'name']))->values(),
                'outletLocked' => (bool) $data('activeShift'),
            ],
            'flash' => fn () => [
                'success' => $request->hasSession() ? $request->session()->get('success') : null,
                'error' => $request->hasSession() ? $request->session()->get('error') : null,
            ],
            'canDownloadList' => fn () => ListExport::supports($request->route()?->getName()),
            'hiddenMenus' => fn () => $request->user() ? MenuSettingController::hidden() : [],
            'locale' => [
                'current' => app()->getLocale(),
                'available' => ['id', 'en'],
                'names' => [
                    'id' => 'Indonesia',
                    'en' => 'English',
                ],
            ],
            'lowStockNotifications' => $shared('lowStockNotifications'),
            'expiringBatchNotifications' => $shared('expiringBatchNotifications'),
            'expiryAlert' => $shared('expiryAlert'),
            'receivableNotifications' => $shared('receivableNotifications'),
            'payableNotifications' => $shared('payableNotifications'),
            'payableAgingSummary' => $shared('payableAgingSummary'),
            'receivableAgingSummary' => $shared('receivableAgingSummary'),
            'activeCashierShift' => $shared('activeCashierShift'),
            'storeProfile' => $shared('storeProfile'),
            'printerSettings' => $shared('printerSettings'),
            'pendingApprovalCount' => $shared('pendingApprovalCount'),
            'pendingDineOrdersCount' => $shared('pendingDineOrdersCount'),
            'appVersion' => config('app.version'),
            'security' => fn () => [
                'warnings' => $data('securityWarnings'),
                'publicRegistrationEnabled' => config('security.auth.public_registration'),
                'stepUpFreshUntil' => $data('stepUpFreshUntil'),
            ],
        ];
    }

    /** Data yang tampil di semua halaman: notifikasi, kasir yang buka, outlet, profil toko. */
    private function userData(Request $request): array
    {
        $lowStockNotifications = [];
        $expiringBatchNotifications = [];
        $expiryAlert = null;
        $receivableNotifications = [];
        $payableNotifications = [];
        $activeCashierShift = null;
        $securityWarnings = [];
        $stepUpFreshUntil = null;
        $payableAgingSummary = null;
        $receivableAgingSummary = null;
        $pendingApprovalCount = 0;
        $pendingDineOrdersCount = 0;
        $activeShift = null;
        $activeOutlet = null;
        $availableOutlets = collect();

        if ($request->user()) {
            $userId = $request->user()->id;
            $outletAccess = app(OutletAccessService::class);
            $warehouseIds = $outletAccess->warehousesFor($request->user())->pluck('id');
            $outletIds = $outletAccess->accessibleOutlets($request->user())->pluck('id');
            $includeLegacy = Outlet::active()->count() <= 1;

            if ($request->user()->can('discounts-approve')) {
                $pendingApprovalCount = Transaction::query()
                    ->where('discount_approval_status', 'pending')
                    ->where(function ($query) use ($warehouseIds, $includeLegacy) {
                        if ($warehouseIds->isEmpty()) {
                            $query->whereRaw('1 = 0');
                        } else {
                            $query->whereIn('warehouse_id', $warehouseIds);
                            if ($includeLegacy) {
                                $query->orWhereNull('warehouse_id');
                            }
                        }
                    })
                    ->count();
            }

            if ($request->user()->can('dine-orders-access')) {
                $pendingDineOrdersCount = DineOrder::query()
                    ->pending()
                    ->whereHas('table.area', function ($query) use ($outletIds) {
                        if ($outletIds->isEmpty()) {
                            $query->whereRaw('1 = 0');
                        } else {
                            $query->whereIn('outlet_id', $outletIds);
                        }
                    })
                    ->count();
            }

            $lowStockNotifications = Product::query()
                ->leftJoinSub(
                    DB::table('product_warehouse')
                        ->select('product_id', DB::raw('SUM(stock) as warehouse_stock'))
                        ->whereIn('warehouse_id', $warehouseIds)
                        ->groupBy('product_id'),
                    'warehouse_totals',
                    fn ($join) => $join->on('warehouse_totals.product_id', '=', 'products.id')
                )
                ->where('min_stock', '>', 0)
                ->where(function ($query) use ($includeLegacy) {
                    $query->whereColumn('warehouse_totals.warehouse_stock', '<=', 'min_stock');
                    if ($includeLegacy) {
                        $query->orWhere(function ($legacy) {
                            $legacy->whereNull('warehouse_totals.warehouse_stock')
                                ->whereColumn('stock', '<=', 'min_stock');
                        });
                    }
                })
                ->whereNotExists(function ($query) use ($userId) {
                    $query->selectRaw('1')
                        ->from('product_notification_reads as pr')
                        ->whereColumn('pr.product_id', 'products.id')
                        ->where('pr.user_id', $userId)
                        ->whereColumn('pr.updated_at', '>=', 'products.updated_at');
                })
                ->orderByDesc('updated_at')
                ->limit(10)
                ->get(['products.id', 'title', DB::raw('COALESCE(warehouse_totals.warehouse_stock, products.stock) as warehouse_stock'), 'updated_at'])
                ->map(function ($product) {
                    return [
                        'id' => $product->id,
                        'title' => $product->title,
                        'stock' => (int) $product->warehouse_stock,
                        'time' => optional($product->updated_at)->diffForHumans(),
                    ];
                });

            $expiringBatches = ProductBatch::with('product:id,title')
                ->whereHas('product', fn ($q) => $q->where('no_expiry', false))
                ->whereIn('warehouse_id', $warehouseIds)
                ->where('stock', '>', 0)
                ->whereNotNull('expired_at')
                ->whereDate('expired_at', '<=', today()->addDays(30))
                ->orderBy('expired_at')
                ->get();
            $expiryAlert = $this->expiryAlert($expiringBatches, $request->user()->canAny(['products-access', 'product-expiry-edit']));
            $expiringBatchNotifications = $expiringBatches->take(10)
                ->map(function ($batch) use ($request) {
                    return [
                        'id' => $batch->id,
                        'title' => $batch->product?->title,
                        'batch_number' => $batch->batch_number,
                        'expired' => $batch->expired_at->lt(today()),
                        'date' => $batch->expired_at->format('d/m/Y'),
                        'href' => $request->user()->canAny(['products-access', 'product-expiry-edit']) ? route('product-expiry.index', ['product' => $batch->product_id]) : null,
                        'stock' => (int) $batch->stock,
                        'time' => optional($batch->expired_at)->diffForHumans(),
                    ];
                });

            $payableAgingService = new PayableAgingService;
            $receivableService = new ReceivableService;

            $payableAgingSummary = $payableAgingService->getAgingSummary($warehouseIds);
            $receivableAgingSummary = $receivableService->getAgingSummary($warehouseIds);

            $receivableNotifications = $receivableService->scopeQuery(Receivable::query(), $warehouseIds)
                ->whereNot('status', 'paid')
                ->whereNotNull('due_date')
                ->whereDate('due_date', '<=', now()->addDays(3))
                ->orderBy('due_date')
                ->limit(5)
                ->get(['id', 'invoice', 'customer_id', 'due_date', 'total', 'paid', 'status'])
                ->map(function ($item) {
                    $remaining = max(0, ($item->total ?? 0) - ($item->paid ?? 0));

                    return [
                        'id' => $item->id,
                        'title' => "Piutang: {$item->invoice}",
                        'subtitle' => 'Sisa '.number_format($remaining, 0, ',', '.'),
                        'time' => optional($item->due_date)->diffForHumans(),
                        'status' => $item->status,
                        'aging_bucket' => $item->aging_bucket,
                    ];
                });

            $payableNotifications = $payableAgingService->scopeQuery(Payable::query(), $warehouseIds)
                ->whereNot('status', 'paid')
                ->whereNotNull('due_date')
                ->whereDate('due_date', '<=', now()->addDays(3))
                ->orderBy('due_date')
                ->limit(5)
                ->get(['id', 'document_number', 'due_date', 'total', 'paid', 'status'])
                ->map(function ($item) {
                    $remaining = max(0, ($item->total ?? 0) - ($item->paid ?? 0));

                    return [
                        'id' => $item->id,
                        'title' => "Hutang: {$item->document_number}",
                        'subtitle' => 'Sisa '.number_format($remaining, 0, ',', '.'),
                        'time' => optional($item->due_date)->diffForHumans(),
                        'status' => $item->status,
                        'aging_bucket' => $item->aging_bucket,
                    ];
                });

            $activeShift = CashierShift::query()
                ->with('user:id,name', 'warehouse:id,code,name,outlet_id', 'warehouse.outlet')
                ->open()
                ->where('user_id', $userId)
                ->latest('opened_at')
                ->first();

            $activeOutlet = $outletAccess->activeOutlet($request);
            $availableOutlets = $outletAccess->accessibleOutlets($request->user());

            if ($activeShift) {
                $activeCashierShift = app(CashierShiftService::class)->summarizeForDisplay($activeShift);
            }

            $securityWarnings = ProductionSecurityBaseline::issues();

            $confirmedAt = (int) $request->session()->get('auth.password_confirmed_at', 0);
            if ($confirmedAt > 0) {
                $stepUpFreshUntil = now()
                    ->setTimestamp($confirmedAt + (int) config('auth.password_timeout', 900))
                    ->toISOString();
            }
        }

        $storeProfile = [
            'name' => 'Toko Anda',
            'logo' => null,
            'address' => '',
            'phone' => '',
            'email' => '',
            'website' => '',
            'city' => '',
        ];
        $outlet = $activeShift?->warehouse?->outlet;
        if (! $outlet && $request->user()) {
            $outlet = app(OutletAccessService::class)->activeOutlet($request);
        }

        if (Schema::hasTable('settings')) {
            $logo = Setting::getForOutlet('store_logo', $outlet);
            if ($logo && ! str_starts_with($logo, 'http') && ! str_starts_with($logo, '/storage')) {
                $logo = asset('storage/'.ltrim($logo, '/'));
            }

            $storeProfile = [
                'name' => Setting::getForOutlet('store_name', $outlet, 'Toko Anda'),
                'logo' => $logo,
                'address' => Setting::getForOutlet('store_address', $outlet, ''),
                'phone' => Setting::getForOutlet('store_phone', $outlet, ''),
                'email' => Setting::getForOutlet('store_email', $outlet, ''),
                'website' => Setting::getForOutlet('store_website', $outlet, ''),
                'city' => Setting::getForOutlet('store_city', $outlet, ''),
                'letterhead' => Letterhead::data(),
            ];

            $printerSettings = [
                'autoPrint' => Setting::getBoolForOutlet('printer_auto_print', $outlet, false),
                'paperSize' => Setting::getForOutlet('printer_paper_size', $outlet, '80mm'),
            ];
        } else {
            $printerSettings = [
                'autoPrint' => false,
                'paperSize' => '80mm',
            ];
        }

        return compact(
            'lowStockNotifications', 'expiringBatchNotifications', 'expiryAlert', 'receivableNotifications', 'payableNotifications',
            'payableAgingSummary', 'receivableAgingSummary', 'activeCashierShift', 'activeShift', 'activeOutlet', 'availableOutlets',
            'securityWarnings', 'stepUpFreshUntil', 'pendingApprovalCount', 'pendingDineOrdersCount', 'storeProfile', 'printerSettings',
        );
    }

    /** Peringatan besar di header, dihitung per barang (satu barang bisa punya beberapa tanggal). */
    private function expiryAlert(Collection $batches, bool $canOpen): ?array
    {
        if ($batches->isEmpty()) {
            return null;
        }
        $products = $batches->groupBy('product_id')->map(fn (Collection $rows) => [
            'title' => $rows[0]->product->title,
            'date' => $rows[0]->expired_at->format('d/m/Y'),
            'days' => (int) today()->diffInDays($rows[0]->expired_at),
            'stock' => (int) $rows->sum('stock'),
        ])->values();

        return [
            'expired' => $products->where('days', '<', 0)->count(),
            'soon' => $products->where('days', '>=', 0)->count(),
            'items' => $products->take(4)->all(),
            'href' => $canOpen ? route('product-expiry.index') : null,
        ];
    }
}
