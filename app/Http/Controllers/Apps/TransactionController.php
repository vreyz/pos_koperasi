<?php

namespace App\Http\Controllers\Apps;

use App\Exceptions\PaymentGatewayException;
use App\Http\Controllers\Controller;
use App\Models\BankAccount;
use App\Models\Cart;
use App\Models\Customer;
use App\Models\CustomerVoucher;
use App\Models\DiscountApprovalLog;
use App\Models\Outlet;
use App\Models\PaymentSetting;
use App\Models\Product;
use App\Models\Transaction;
use App\Models\TransactionTender;
use App\Models\Warehouse;
use App\Services\AuditLogService;
use App\Services\BatchService;
use App\Services\CashierShiftService;
use App\Services\CheckoutService;
use App\Services\Cooperative\PayrollReceivableService;
use App\Services\Cooperative\ShuVoucherService;
use App\Services\LoyaltyService;
use App\Services\OutletAccessService;
use App\Services\Payments\PaymentGatewayManager;
use App\Services\PriceListService;
use App\Services\PricingService;
use App\Services\TransactionMessage;
use App\Services\TransactionTenderService;
use App\Services\UnitConversionService;
use App\Support\Checkout\CheckoutContext;
use App\Support\Phone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Inertia;
use SimpleSoftwareIO\QrCode\Facades\QrCode;

class TransactionController extends Controller
{
    public function __construct(
        private readonly CashierShiftService $cashierShiftService,
        private readonly AuditLogService $auditLogService,
        private readonly PricingService $pricingService,
        private readonly LoyaltyService $loyaltyService,
        private readonly PriceListService $priceListService,
        private readonly BatchService $batchService,
        private readonly TransactionTenderService $tenderService,
        private readonly OutletAccessService $outletAccessService,
        private readonly CheckoutService $checkoutService,
    ) {}

    /**
     * index
     *
     * @return void
     */
    public function index()
    {
        $userId = auth()->user()->id;
        $activeShift = $this->cashierShiftService->getActiveShiftForUser($userId);
        $activeShift?->load('warehouse.outlet');
        $warehouseId = $activeShift?->warehouse_id;
        $outlet = $activeShift?->warehouse?->outlet;

        $cart = $this->cartState(request(), $outlet);

        // Hanya kolom yang dipakai layar kasir; kolom lain (NIP, alamat, dll.) tidak perlu ikut terkirim.
        $customers = Customer::latest()
            ->get(['id', 'name', 'no_telp', 'member_code', 'is_loyalty_member', 'loyalty_tier', 'loyalty_points']);

        // get products with stock > 0 in active warehouse (barang kantin selalu ada)
        $products = Product::with(['units', 'category:id,name'])
            ->select('id', 'category_id', 'image', 'barcode', 'title', 'sell_price', 'stock', 'is_kantin', 'open_price')
            ->sellable($warehouseId)
            ->orderBy('title')
            ->get();
        $pricingBadges = $this->pricingService->previewProducts($products, null, null, $outlet);
        $products = $products->map(function (Product $product) use ($pricingBadges) {
            $pricing = $pricingBadges->get($product->id);

            return [
                ...$product->only(['id', 'image', 'barcode', 'title', 'sell_price', 'stock', 'is_kantin', 'open_price']),
                'category' => $product->category?->name,
                'units' => $product->units->map(fn ($u) => [
                    'unit_id' => $u->id,
                    'code' => $u->code,
                    'is_base' => (bool) $u->pivot->is_base,
                    'conversion_factor' => (float) $u->pivot->conversion_factor,
                    'sell_price' => (int) $u->pivot->sell_price,
                    'barcode' => $u->pivot->barcode,
                ]),
                'pricing_badge' => $pricing && ! empty($pricing['pricing_rule']) ? [
                    'label' => $pricing['pricing_rule']['label'],
                    'promo_price' => $pricing['pricing_rule']['price_context']
                        ? $pricing['effective_unit_price']
                        : null,
                    'base_price' => $pricing['base_unit_price'],
                    'kind' => $pricing['pricing_rule']['kind'],
                ] : null,
            ];
        });

        $paymentSetting = PaymentSetting::forOutlet($outlet);

        $defaultGateway = $paymentSetting?->default_gateway ?? 'cash';
        if (
            $defaultGateway !== 'cash'
            && (! $paymentSetting || ! $paymentSetting->isGatewayReady($defaultGateway))
        ) {
            $defaultGateway = 'cash';
        }

        // Get active bank accounts for bank transfer
        $bankAccounts = BankAccount::active()->forOutlet($outlet)->ordered()->get();

        return Inertia::render('Dashboard/Transactions/Index', [
            'cart' => $cart,
            'customers' => $customers,
            'shu' => app(ShuVoucherService::class)->balances(),
            'products' => $products,
            'paymentGateways' => $paymentSetting?->enabledGateways($outlet) ?? [],
            'defaultPaymentGateway' => $defaultGateway,
            'bankAccounts' => $bankAccounts,
            'warehouses' => $this->outletAccessService->salesWarehousesFor(auth()->user())->values(),
            'shiftSummary' => $this->cashierShiftService->summarizeForDisplay($activeShift),
            'lastClosing' => $activeShift ? null : $this->cashierShiftService->lastClosing(auth()->user()),
            'loyaltyTierOptions' => $this->loyaltyService->tierOptions(),
        ]);
    }

    /**
     * searchProduct
     *
     * @param  mixed  $request
     * @return void
     */
    public function searchProduct(Request $request)
    {
        $activeShift = $this->cashierShiftService->getActiveShiftForUser(auth()->user()->id);
        $warehouseId = $activeShift?->warehouse_id;

        $product = Product::where('barcode', $request->barcode)
            ->whereHas('warehouses', fn ($q) => $q->where('product_warehouse.warehouse_id', $warehouseId))
            ->first();

        if ($product) {
            $pivotStock = $product->warehouses()->where('warehouse_id', $warehouseId)->first()?->pivot->stock ?? 0;

            return response()->json([
                'success' => true,
                'data' => [
                    ...$product->toArray(),
                    'stock' => $pivotStock,
                ],
            ]);
        }

        return response()->json([
            'success' => false,
            'data' => null,
        ]);
    }

    public function previewPricing(Request $request): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->cartState($request)['pricing'],
        ]);
    }

    /** Jawaban aksi keranjang. Layar kasir langsung menerima isi keranjang dan totalnya, jadi halaman tidak dimuat ulang. */
    private function cartResponse(Request $request, string $message): JsonResponse|RedirectResponse
    {
        return $request->wantsJson()
            ? response()->json(['success' => true, 'message' => $message, 'data' => $this->cartState($request)])
            : back()->with('success', $message);
    }

    private function cartError(Request $request, string $message): JsonResponse|RedirectResponse
    {
        return $request->wantsJson()
            ? response()->json(['success' => false, 'message' => $message], 422)
            : back()->with('error', $message);
    }

    /** @return array{items: Collection, held: Collection, pricing: array<string, mixed>} */
    private function cartState(Request $request, ?Outlet $outlet = null): array
    {
        $validated = $request->validate([
            'customer_id' => ['nullable', 'exists:customers,id'],
            'discount' => ['nullable', 'integer', 'min:0'],
            'shipping_cost' => ['nullable', 'integer', 'min:0'],
            'redeem_points' => ['nullable', 'integer', 'min:0'],
            'customer_voucher_id' => ['nullable', 'integer', 'exists:customer_vouchers,id'],
        ]);

        $customer = isset($validated['customer_id'])
            ? Customer::find($validated['customer_id'])
            : null;
        $voucher = isset($validated['customer_voucher_id'])
            ? CustomerVoucher::find($validated['customer_voucher_id'])
            : null;
        $outlet ??= $this->cashierShiftService->getActiveShiftForUser($request->user()->id)
            ?->loadMissing('warehouse.outlet')->warehouse?->outlet;

        $carts = Cart::with(['product.category', 'unit:id,code'])
            ->where('cashier_id', $request->user()->id)
            ->active()
            ->latest()
            ->get();

        $pricing = $this->loyaltyService->previewCheckout(
            $this->pricingService->previewCart($carts, $customer, null, $outlet),
            $customer,
            [
                'manual_discount' => (int) ($validated['discount'] ?? 0),
                'shipping_cost' => (int) ($validated['shipping_cost'] ?? 0),
                'redeem_points' => (int) ($validated['redeem_points'] ?? 0),
                'voucher' => $voucher,
            ],
            null,
            $outlet,
        );

        return [
            'items' => $carts->sortBy('id')->map(fn (Cart $cart) => [
                'id' => $cart->id,
                // Input Manual: setiap nama dan harga satu baris, jadi dikenali dari barang, harga, dan namanya.
                'key' => $cart->custom_price === null ? $cart->product_id : "{$cart->product_id}@{$cart->custom_price}@{$cart->item_name}",
                'custom_price' => $cart->custom_price,
                'item_name' => $cart->item_name,
                'product_id' => $cart->product_id,
                'unit_id' => $cart->unit_id,
                'unit_code' => $cart->unit?->code,
                'title' => $cart->product?->title,
                'qty' => (float) $cart->qty,
                'price' => (int) $cart->price,
            ])->values(),
            'held' => $this->heldCarts($request->user()->id),
            'pricing' => $pricing,
        ];
    }

    private function heldCarts(int $userId): Collection
    {
        return Cart::where('cashier_id', $userId)
            ->held()
            ->get()
            ->groupBy('hold_id')
            ->map(fn ($items, $holdId) => [
                'hold_id' => $holdId,
                'label' => $items->first()->hold_label,
                'held_at' => $items->first()->held_at?->toISOString(),
                'items_count' => $items->sum('qty'),
                'total' => $items->sum('price'),
            ])
            ->values();
    }

    /**
     * addToCart
     *
     * @param  mixed  $request
     * @return void
     */
    public function addToCart(Request $request)
    {
        $validated = $request->validate([
            'product_id' => ['required', 'integer', 'exists:products,id'],
            'qty' => ['required', 'numeric', 'min:0.01'],
            'unit_id' => ['nullable', 'integer'],
            'custom_price' => ['nullable', 'integer', 'min:1', 'max:'.Product::MAX_OPEN_PRICE],
            'item_name' => ['nullable', 'string', 'max:60'],
        ]);

        $activeShift = $this->cashierShiftService->getActiveShiftForUser(auth()->user()->id);
        $warehouseId = $activeShift?->warehouse_id;

        $product = Product::whereId($validated['product_id'])->first();

        if (! $product) {
            return $this->cartError($request, 'Barang tidak ditemukan.');
        }

        // Hanya barang harga bebas yang harganya boleh dikirim kasir; barang lain selalu memakai harga barang.
        $customPrice = $product->open_price ? ($validated['custom_price'] ?? null) : null;
        if ($product->open_price && ! $customPrice) {
            return $this->cartError($request, "Isi harga {$product->title} dulu.");
        }
        $itemName = $product->open_price ? Cart::cleanItemName($validated['item_name'] ?? null) : null;
        if ($product->open_price && ! $itemName) {
            return $this->cartError($request, 'Isi nama barang dulu. Bila kolom nama belum ada, muat ulang halaman kasir.');
        }

        $cart = Cart::where('product_id', $validated['product_id'])
            ->where('custom_price', $customPrice)
            ->where('item_name', $itemName)
            ->where('cashier_id', auth()->user()->id)
            ->active()
            ->first();
        $qty = $validated['qty'] + (float) ($cart?->qty ?? 0); // termasuk yang sudah di keranjang

        // ponytail: composite branch skips unit logic; null unit_id is fine for composite carts
        $unitId = null;

        // Composite: check component stock
        if ($product->is_composite) {
            $product->load('components');
            foreach ($product->components as $component) {
                $needed = (float) $component->pivot->qty * $qty;
                $whProduct = $component->warehouses()->where('warehouse_id', $warehouseId)->first();
                $avail = $whProduct?->pivot->stock ?? 0;
                if ($avail < $needed) {
                    return $this->cartError($request, "Stok {$component->title} tidak mencukupi.");
                }
            }
            // Composite price = sum component prices
            $sellPrice = (int) $product->components->sum(fn ($c) => $c->sell_price * (float) $c->pivot->qty);
        } else {
            $unitId = (int) (($validated['unit_id'] ?? null) ?: $product->baseUnit()?->id ?: 1);

            // Reject an explicitly provided unit that does not belong to this product
            if (! empty($validated['unit_id'] ?? null) && ! $product->units()->whereKey($unitId)->exists()) {
                return $this->cartError($request, 'Satuan tidak valid untuk produk ini.');
            }

            $unitConversion = app(UnitConversionService::class);
            $baseQty = $unitConversion->toBaseUnit($product, $unitId, $qty);

            $availableStock = $warehouseId
                ? (int) ($product->warehouses()->where('warehouse_id', $warehouseId)->first()?->pivot->stock ?? 0)
                : (int) $product->stock;

            if (! $product->is_kantin && $availableStock < $baseQty) {
                return $this->cartError($request, 'Stok tidak mencukupi. Tersedia: '.$availableStock);
            }

            $sellPrice = $customPrice ?? $unitConversion->getSellPrice($product, $unitId);
            $pu = $product->units()->where('unit_id', $unitId)->first();
            $conversionFactor = $pu?->pivot->conversion_factor ?? 1;
        }
        if (! isset($conversionFactor)) {
            $conversionFactor = 1;
        }

        if ($cart) {
            $cart->increment('qty', $validated['qty']);
            $cart->price = $sellPrice * $cart->qty;
            $cart->save();
        } else {
            Cart::create([
                'cashier_id' => auth()->user()->id,
                'warehouse_id' => $warehouseId,
                'product_id' => $validated['product_id'],
                'unit_id' => $unitId,
                'conversion_factor' => $conversionFactor,
                'qty' => $validated['qty'],
                'price' => $sellPrice * $validated['qty'],
                'custom_price' => $customPrice,
                'item_name' => $itemName,
            ]);
        }

        return $request->wantsJson()
            ? $this->cartResponse($request, 'Barang ditambahkan')
            : redirect()->route('transactions.index')->with('success', 'Barang ditambahkan');
    }

    /**
     * destroyCart
     *
     * @param  mixed  $request
     * @return void
     */
    public function destroyCart(Request $request, $cart_id)
    {
        $cart = Cart::with('product')
            ->whereId($cart_id)
            ->where('cashier_id', auth()->user()->id)
            ->active()
            ->first();

        if ($cart) {
            $cart->delete();

            return $this->cartResponse($request, 'Barang dihapus');
        }

        return $request->wantsJson()
            ? $this->cartError($request, 'Barang sudah tidak ada di keranjang')
            : back()->withErrors(['message' => 'Cart not found']);

    }

    /**
     * updateCart - Update cart item quantity
     *
     * @param  mixed  $request
     * @param  int  $cart_id
     * @return void
     */
    public function updateCart(Request $request, $cart_id)
    {
        $request->validate([
            'qty' => 'required|integer|min:1',
        ]);

        $activeShift = $this->cashierShiftService->getActiveShiftForUser(auth()->user()->id);
        $warehouseId = $activeShift?->warehouse_id;

        $cart = Cart::with('product')->whereId($cart_id)
            ->where('cashier_id', auth()->user()->id)
            ->first();

        if (! $cart) {
            return response()->json([
                'success' => false,
                'message' => 'Cart item not found',
            ], 404);
        }

        $product = $cart->product;

        if (! $product) {
            return response()->json([
                'success' => false,
                'message' => 'Produk tidak ditemukan',
            ], 404);
        }

        if ($product->is_composite) {
            $product->load('components');
        }

        // Check stock availability (convert display qty to base qty for the cart's unit)
        $unitConversion = app(UnitConversionService::class);
        $baseQty = $product->is_composite
            ? (int) $request->qty
            : $unitConversion->toBaseUnit($product, (int) $cart->unit_id, $request->qty);

        $availableStock = $warehouseId
            ? (int) ($product->warehouses()->where('warehouse_id', $warehouseId)->first()?->pivot->stock ?? 0)
            : (int) $product->stock;

        if (! $product->is_kantin && $availableStock < $baseQty) {
            return response()->json([
                'success' => false,
                'message' => 'Stok tidak mencukupi. Tersedia: '.$availableStock,
            ], 422);
        }

        // Update quantity and price (derive price from DB, not from request/global sell_price)
        $cart->qty = $request->qty;
        $cart->price = $product->is_composite
            ? (int) $product->components->sum(fn ($c) => $c->sell_price * (float) $c->pivot->qty) * $request->qty
            : ($cart->custom_price ?? $unitConversion->getSellPrice($product, (int) $cart->unit_id)) * $request->qty;
        $cart->save();

        return $this->cartResponse($request, 'Jumlah diubah');
    }

    /**
     * holdCart - Hold current cart items for later
     *
     * @return JsonResponse
     */
    public function holdCart(Request $request)
    {
        $request->validate([
            'label' => 'nullable|string|max:50',
        ]);

        $userId = auth()->user()->id;

        // Get active cart items
        $activeCarts = Cart::where('cashier_id', $userId)
            ->active()
            ->get();

        if ($activeCarts->isEmpty()) {
            return response()->json([
                'success' => false,
                'message' => 'Keranjang kosong, tidak ada yang bisa ditahan',
            ], 422);
        }

        // Generate unique hold ID
        $holdId = 'HOLD-'.strtoupper(uniqid());
        $label = $request->label ?: 'Transaksi '.now()->format('H:i');

        // Mark all active cart items as held
        Cart::where('cashier_id', $userId)
            ->active()
            ->update([
                'hold_id' => $holdId,
                'hold_label' => $label,
                'held_at' => now(),
            ]);

        return $this->cartResponse($request, 'Transaksi ditahan: '.$label);
    }

    /**
     * resumeCart - Resume a held cart
     *
     * @param  string  $holdId
     * @return JsonResponse
     */
    public function resumeCart(Request $request, $holdId)
    {
        $userId = auth()->user()->id;

        // Check if there are any active carts (not held)
        $activeCarts = Cart::where('cashier_id', $userId)
            ->active()
            ->count();

        if ($activeCarts > 0) {
            return response()->json([
                'success' => false,
                'message' => 'Selesaikan atau tahan transaksi aktif terlebih dahulu',
            ], 422);
        }

        // Get held carts
        $heldCarts = Cart::where('cashier_id', $userId)
            ->forHold($holdId)
            ->get();

        if ($heldCarts->isEmpty()) {
            return response()->json([
                'success' => false,
                'message' => 'Transaksi ditahan tidak ditemukan',
            ], 404);
        }

        // Resume by clearing hold info
        Cart::where('cashier_id', $userId)
            ->forHold($holdId)
            ->update([
                'hold_id' => null,
                'hold_label' => null,
                'held_at' => null,
            ]);

        return $this->cartResponse($request, 'Transaksi dilanjutkan');
    }

    /**
     * clearHold - Delete a held cart
     *
     * @param  string  $holdId
     * @return JsonResponse
     */
    public function clearHold($holdId)
    {
        $userId = auth()->user()->id;

        $deleted = Cart::where('cashier_id', $userId)
            ->forHold($holdId)
            ->delete();

        if ($deleted === 0) {
            return request()->wantsJson()
                ? response()->json([
                    'success' => false,
                    'message' => 'Transaksi ditahan tidak ditemukan',
                ], 404)
                : back()->with('error', 'Transaksi ditahan tidak ditemukan');
        }

        return $this->cartResponse(request(), 'Transaksi ditahan berhasil dihapus');
    }

    /**
     * getHeldCarts - Get all held carts for current user
     *
     * @return JsonResponse
     */
    public function getHeldCarts()
    {
        $userId = auth()->user()->id;

        $heldCarts = Cart::with('product:id,title,sell_price,image')
            ->where('cashier_id', $userId)
            ->held()
            ->get()
            ->groupBy('hold_id')
            ->map(function ($items, $holdId) {
                $first = $items->first();

                return [
                    'hold_id' => $holdId,
                    'label' => $first->hold_label,
                    'held_at' => $first->held_at,
                    'items_count' => $items->sum('qty'),
                    'total' => $items->sum('price'),
                    'items' => $items->map(fn ($item) => [
                        'id' => $item->id,
                        'product' => $item->product,
                        'qty' => $item->qty,
                        'price' => $item->price,
                    ]),
                ];
            })
            ->values();

        return response()->json([
            'success' => true,
            'held_carts' => $heldCarts,
        ]);
    }

    /**
     * store
     *
     * @param  mixed  $request
     * @return void
     */
    public function store(Request $request, PaymentGatewayManager $paymentGatewayManager)
    {
        // Koperasi: Potong Gaji = piutang pegawai (jatuh tempo akhir bulan), Kartu / QRIS manual = langsung lunas.
        $requestedMethod = strtolower((string) $request->input('payment_gateway'));
        $isPayroll = ! $request->boolean('pay_later') && $requestedMethod === PayrollReceivableService::POTONG_GAJI;
        $isManualPaid = in_array($requestedMethod, PayrollReceivableService::MANUAL_PAID, true);
        if ($isPayroll) {
            app(PayrollReceivableService::class)->ensureEmployee($request->filled('customer_id') ? Customer::find($request->integer('customer_id')) : null);
            $request->merge(['due_date' => now()->endOfMonth()->toDateString()]);
        }
        $isPayLater = $request->boolean('pay_later') || $isPayroll;
        $paymentGateway = $isPayLater || $isManualPaid ? null : $request->input('payment_gateway');
        if ($paymentGateway) {
            $paymentGateway = strtolower($paymentGateway);
        }
        $activeShift = $this->cashierShiftService->getActiveShiftForUser($request->user()->id);
        $activeShift?->load('warehouse.outlet');
        $outlet = $activeShift?->warehouse?->outlet;
        $orderType = in_array($request->input('order_type'), ['in_store', 'takeaway', 'delivery'])
            ? $request->input('order_type')
            : null;
        $note = trim((string) $request->input('note', '')) ?: null;

        if ($isPayLater && ! $request->filled('due_date')) {
            return redirect()
                ->route('transactions.index')
                ->with('error', 'Tanggal jatuh tempo wajib diisi untuk nota barang.');
        }

        // ponytail: piutang wajib punya customer; walk-in (null) sah untuk transaksi biasa
        if ($isPayLater && ! $request->filled('customer_id')) {
            return redirect()
                ->route('transactions.index')
                ->with('error', 'Nota barang memerlukan pelanggan.');
        }

        $paymentSetting = null;
        if ($paymentGateway) {
            $paymentSetting = PaymentSetting::forOutlet($outlet);

            $gatewayReady = $paymentSetting && ($paymentGateway === 'qris'
                ? $paymentSetting->isGatewayReady(PaymentSetting::GATEWAY_MIDTRANS)
                    || $paymentSetting->isGatewayReady(PaymentSetting::GATEWAY_XENDIT)
                : $paymentSetting->isGatewayReady($paymentGateway));

            if (! $gatewayReady) {
                return redirect()
                    ->route('transactions.index')
                    ->with('error', 'Gateway pembayaran belum dikonfigurasi.');
            }
        }

        $tenderInput = is_array($request->input('tenders')) ? $request->input('tenders') : [];
        $useTenders = ! $isPayLater && $tenderInput !== [];
        // ponytail: legacy single-method path kept — split tenders only activate when payload has tenders[]
        $isCashPayment = empty($paymentGateway) && ! $isPayLater && ! $useTenders && ! $isManualPaid;
        $cashAmount = $isCashPayment ? max(0, (int) $request->cash) : 0;

        $context = new CheckoutContext(
            userId: $request->user()->id,
            customer: $request->filled('customer_id') ? Customer::find($request->integer('customer_id')) : null,
            voucher: $request->filled('customer_voucher_id') ? CustomerVoucher::find($request->integer('customer_voucher_id')) : null,
            manualDiscount: max(0, (int) $request->input('discount', 0)),
            shippingCost: max(0, (int) $request->input('shipping_cost', 0)),
            requestedRedeemPoints: max(0, (int) $request->input('redeem_points', 0)),
            isPayLater: $isPayLater,
            dueDate: $request->input('due_date'),
            orderType: $orderType,
            note: $note,
            customerNpwp: $request->input('customer_npwp'),
            isCashPayment: $isCashPayment,
            cashAmount: $cashAmount,
            paymentGateway: $paymentGateway,
            useTenders: $useTenders,
            tenderInput: $tenderInput,
            outlet: $outlet,
            bankAccountId: $request->input('bank_account_id'),
            isManualPaid: $isManualPaid && ! $useTenders,
            payLaterMethod: $isPayroll ? PayrollReceivableService::POTONG_GAJI : 'pay_later',
        );
        if ($isManualPaid && ! $useTenders) {
            // paymentGateway null agar tidak memanggil gateway; metode tetap tercatat (card / qris_manual).
            $context = new CheckoutContext(...array_merge(get_object_vars($context), ['paymentGateway' => $requestedMethod]));
        }

        $result = $this->checkoutService->execute($context);

        if ($result->needsDiscountApproval) {
            $result->transaction->update([
                'discount_approval_status' => 'pending',
                'payment_status' => 'pending_approval',
            ]);

            DiscountApprovalLog::create([
                'transaction_id' => $result->transaction->id,
                'cashier_id' => $request->user()->id,
                'requested_discount' => $result->appliedManualDiscount,
                'status' => 'pending',
            ]);

            return redirect()
                ->route('transactions.print', $result->transaction->invoice)
                ->with('info', 'Transaksi menunggu approval supervisor.');
        }

        if ($useTenders) {
            $gatewayTenders = $result->transaction->tenders()
                ->whereIn('method', [TransactionTender::METHOD_MIDTRANS, TransactionTender::METHOD_XENDIT, TransactionTender::METHOD_QRIS])
                ->where('payment_status', TransactionTender::STATUS_PENDING)
                ->get();

            try {
                foreach ($gatewayTenders as $tender) {
                    $response = $paymentGatewayManager->createTenderPayment(
                        $result->transaction,
                        $tender,
                        $paymentSetting ?? PaymentSetting::forOutlet($outlet),
                    );

                    $tender->update([
                        'payment_reference' => $response['reference'] ?? null,
                        'payment_url' => $response['payment_url'] ?? null,
                        'qr_string' => $response['qr_string'] ?? null,
                    ]);
                }

                if ($gatewayTenders->count() === 1) {
                    $result->transaction->update($gatewayTenders->first()->only(['payment_reference', 'payment_url', 'qr_string']));
                }
            } catch (PaymentGatewayException $exception) {
                return redirect()
                    ->route('transactions.print', $result->transaction->invoice)
                    ->with('error', $exception->getMessage());
            }
        } elseif ($paymentGateway) {
            try {
                $paymentResponse = $paymentGateway === 'qris'
                    ? $paymentGatewayManager->createQrisPayment($result->transaction, $paymentSetting)
                    : $paymentGatewayManager->createPayment($result->transaction, $paymentGateway, $paymentSetting);

                $result->transaction->update([
                    'payment_reference' => $paymentResponse['reference'] ?? null,
                    'payment_url' => $paymentResponse['payment_url'] ?? null,
                    'qr_string' => $paymentResponse['qr_string'] ?? null,
                ]);
            } catch (PaymentGatewayException $exception) {
                return redirect()
                    ->route('transactions.print', $result->transaction->invoice)
                    ->with('error', $exception->getMessage());
            }
        }

        return to_route('transactions.print', $result->transaction->invoice);
    }

    public function print(Request $request, $invoice)
    {
        // get transaction
        $transaction = Transaction::with('details.product', 'details.pricingRule', 'cashier', 'customer', 'receivable', 'bankAccount', 'tenders')
            ->where('invoice', $invoice)
            ->firstOrFail();
        $this->ensureTransactionAccess($request, $transaction);

        return Inertia::render('Dashboard/Transactions/Print', [
            'transaction' => $transaction,
        ]);
    }

    public function status(Request $request, $invoice)
    {
        $transaction = Transaction::where('invoice', $invoice)
            ->firstOrFail();
        $this->ensureTransactionAccess($request, $transaction);

        return response()->json([
            'payment_status' => $transaction->payment_status,
        ]);
    }

    public function qrisImage(Request $request, $invoice)
    {
        $transaction = Transaction::where('invoice', $invoice)
            ->firstOrFail();
        $this->ensureTransactionAccess($request, $transaction);

        abort_unless(filled($transaction->qr_string), 404);

        $svg = QrCode::format('svg')->size(300)->margin(2)->generate($transaction->qr_string);

        return response($svg, 200, ['Content-Type' => 'image/svg+xml']);
    }

    /**
     * Display transaction history.
     */
    public function history(Request $request)
    {
        $salesReturnTablesReady = Schema::hasTable('sales_returns') && Schema::hasTable('sales_return_items');

        $filters = [
            'invoice' => $request->input('invoice'),
            'start_date' => $request->input('start_date'),
            'end_date' => $request->input('end_date'),
            'warehouse_id' => $request->input('warehouse_id'),
        ];

        $query = Transaction::query()
            ->with([
                'cashier:id,name',
                'warehouse:id,code,name',
                'cashierShift:id,opened_at,status',
                'customer:id,name,no_telp',
                'receivable',
            ])
            ->withSum('details as total_items', 'qty')
            ->withSum('profits as total_profit', 'total')
            ->orderByDesc('created_at');

        $warehouseIds = $this->outletAccessService->warehousesFor($request->user())->pluck('id');
        $query->where(function (Builder $builder) use ($warehouseIds) {
            $builder->whereIn('warehouse_id', $warehouseIds);

            if (Outlet::active()->count() <= 1) {
                $builder->orWhereNull('warehouse_id');
            }
        });

        if ($salesReturnTablesReady) {
            $query->with('details.salesReturnItems.salesReturn:id,status');
        }

        if (! $request->user()->isSuperAdmin()) {
            $query->where('cashier_id', $request->user()->id);
        }

        $query
            ->when($filters['invoice'], function (Builder $builder, $invoice) {
                $builder->where('invoice', 'like', '%'.$invoice.'%');
            })
            ->when($filters['start_date'], function (Builder $builder, $date) {
                $builder->whereDate('created_at', '>=', $date);
            })
            ->when($filters['end_date'], function (Builder $builder, $date) {
                $builder->whereDate('created_at', '<=', $date);
            })
            ->when($filters['warehouse_id'], function (Builder $builder, $warehouseId) {
                $builder->where('warehouse_id', $warehouseId);
            });

        $transactions = $query->tap(fn ($q) => $this->sorted($q, ['invoice', 'created_at', 'cashier.name', 'customer.name', 'total_items', 'grand_total', 'payment_status']))->paginate($this->perPage())->withQueryString();
        $warehouses = $this->outletAccessService->warehousesFor($request->user());
        $transactions->through(function (Transaction $transaction) use ($salesReturnTablesReady) {
            $canCreateSalesReturn = false;

            if ($salesReturnTablesReady) {
                $allReturned = true;

                foreach ($transaction->details as $detail) {
                    $returnedQty = (int) $detail->salesReturnItems
                        ->filter(fn ($item) => $item->salesReturn?->status === 'completed')
                        ->sum('qty_return');

                    if ($returnedQty < (int) $detail->qty) {
                        $allReturned = false;
                        break;
                    }
                }

                $canCreateSalesReturn = $transaction->details->isNotEmpty() && ! $allReturned;
            }

            return [
                ...$transaction->toArray(),
                'can_create_sales_return' => $canCreateSalesReturn,
            ];
        });

        return Inertia::render('Dashboard/Transactions/History', [
            'transactions' => $transactions,
            'filters' => $filters,
            'salesReturnFeatureReady' => $salesReturnTablesReady,
            'warehouses' => $warehouses,
        ]);
    }

    /**
     * Confirm payment for bank transfer transactions
     */
    public function confirmPayment(Request $request, Transaction $transaction)
    {
        $this->ensureTransactionAccess($request, $transaction);
        if ($transaction->payment_status === 'paid') {
            return redirect()
                ->back()
                ->with('error', 'Transaksi sudah dibayar.');
        }

        if ($transaction->payment_method !== 'bank_transfer') {
            return redirect()
                ->back()
                ->with('error', 'Hanya transaksi transfer bank yang dapat dikonfirmasi pembayarannya.');
        }

        if (! $transaction->bank_account_id) {
            return redirect()
                ->back()
                ->with('error', 'Transaksi transfer bank belum memiliki rekening tujuan.');
        }

        if (! in_array($transaction->payment_status, ['pending', 'pending_approval'], true)) {
            return redirect()
                ->back()
                ->with('error', 'Status transaksi tidak dapat dikonfirmasi saat ini.');
        }

        $beforeStatus = $transaction->payment_status;
        $transaction->update([
            'payment_status' => 'paid',
        ]);

        $this->auditLogService->log(
            event: 'transaction.payment_confirmed',
            module: 'transactions',
            auditable: $transaction,
            description: "Pembayaran untuk invoice {$transaction->invoice} dikonfirmasi.",
            before: [
                'invoice' => $transaction->invoice,
                'payment_method' => $transaction->payment_method,
                'payment_status' => $beforeStatus,
                'bank_account_id' => $transaction->bank_account_id,
            ],
            after: [
                'invoice' => $transaction->invoice,
                'payment_method' => $transaction->payment_method,
                'payment_status' => 'paid',
                'bank_account_id' => $transaction->bank_account_id,
            ],
            meta: [
                'invoice' => $transaction->invoice,
                'bank_account_id' => $transaction->bank_account_id,
            ],
        );

        return redirect()
            ->back()
            ->with('success', "Pembayaran untuk invoice {$transaction->invoice} berhasil dikonfirmasi.");
    }

    /** Buka WhatsApp pelanggan dengan isi transaksi; kasir tinggal menekan Kirim. */
    public function whatsapp(Request $request, Transaction $transaction)
    {
        $this->ensureTransactionAccess($request, $transaction);
        abort_unless($request->user()->isSuperAdmin() || $request->user()->can('transactions-view') || $transaction->cashier_id === $request->user()->id, 404);

        return redirect()->away('https://wa.me/'.Phone::whatsapp($transaction->customer?->no_telp).'?text='.rawurlencode(TransactionMessage::text($transaction)));
    }

    private function ensureTransactionAccess(Request $request, Transaction $transaction): void
    {
        $warehouse = $transaction->warehouse_id ? $transaction->warehouse : null;
        abort_unless($this->outletAccessService->canUseWarehouse($request->user(), $warehouse), 404);
    }
}
