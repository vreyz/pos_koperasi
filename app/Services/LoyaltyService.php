<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\CustomerVoucher;
use App\Models\LoyaltyPointHistory;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\Setting;
use App\Models\Transaction;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class LoyaltyService
{
    public function settings(): array
    {
        return [
            'enable_earn' => Setting::getBool('loyalty_enable_earn', true),
            'enable_redeem' => Setting::getBool('loyalty_enable_redeem', true),
            'earn_rate_amount' => max(1, Setting::getInt('loyalty_earn_rate_amount', 10000)),
            'redeem_point_value' => max(1, Setting::getInt('loyalty_redeem_point_value', 100)),
        ];
    }

    /** Kategori member: Anggota Koperasi, Pegawai Non Anggota, Non Member (Umum). */
    public function tiers(): array
    {
        return array_map(fn (string $label) => ['label' => $label], Customer::MEMBER_TYPES);
    }

    public function tierOptions(): array
    {
        return collect($this->tiers())
            ->map(fn (array $tier, string $key) => [
                'value' => $key,
                'label' => $tier['label'],
            ])
            ->values()
            ->all();
    }

    public function settingsPayload(): array
    {
        $settings = $this->settings();

        return [
            'enable_earn' => $settings['enable_earn'],
            'enable_redeem' => $settings['enable_redeem'],
            'earn_rate_amount' => $settings['earn_rate_amount'],
            'redeem_point_value' => $settings['redeem_point_value'],
        ];
    }

    public function updateSettings(array $payload): void
    {
        Setting::setMany([
            'loyalty_enable_earn' => [
                'value' => $payload['enable_earn'] ? '1' : '0',
                'description' => 'Aktifkan perolehan poin loyalty',
            ],
            'loyalty_enable_redeem' => [
                'value' => $payload['enable_redeem'] ? '1' : '0',
                'description' => 'Aktifkan redeem poin loyalty',
            ],
            'loyalty_earn_rate_amount' => [
                'value' => (string) $payload['earn_rate_amount'],
                'description' => 'Nominal belanja untuk mendapatkan 1 poin',
            ],
            'loyalty_redeem_point_value' => [
                'value' => (string) $payload['redeem_point_value'],
                'description' => 'Nilai rupiah untuk 1 poin redeem',
            ],
        ]);
    }

    public function ensureMembership(Customer $customer, bool $force = false): Customer
    {
        if (! $customer->is_loyalty_member && ! $force) {
            return $customer;
        }

        $payload = [
            'is_loyalty_member' => true,
            'member_code' => $customer->member_code ?: $this->generateMemberCode(),
            'loyalty_member_since' => $customer->loyalty_member_since ?: now(),
        ];

        $customer->fill($payload);

        if ($customer->isDirty()) {
            $customer->save();
        }

        return $customer->refresh();
    }

    public function issueMemberCode(): string
    {
        return $this->generateMemberCode();
    }

    /**
     * Isian kategori member dari form/API. Kategori yang dipilih menang atas tanda is_loyalty_member.
     *
     * @param  array<string, mixed>  $input
     */
    public function membershipPayload(array $input, ?Customer $customer = null, string $default = Customer::MEMBER_UMUM): array
    {
        $type = $input['loyalty_tier'] ?? null;
        if ($type === null && array_key_exists('is_loyalty_member', $input)) {
            $type = match (true) {
                filter_var($input['is_loyalty_member'], FILTER_VALIDATE_BOOLEAN) => Customer::MEMBER_ANGGOTA,
                $customer?->employee_type !== null => Customer::MEMBER_PEGAWAI,
                default => Customer::MEMBER_UMUM,
            };
        }
        $type ??= $customer?->loyalty_tier ?? $default;
        $isMember = $type === Customer::MEMBER_ANGGOTA;

        return [
            'loyalty_tier' => $type,
            'is_loyalty_member' => $isMember,
            'member_code' => $customer?->member_code ?? ($isMember ? $this->issueMemberCode() : null),
            'loyalty_member_since' => $customer?->loyalty_member_since ?? ($isMember ? now() : null),
        ];
    }

    public function previewCheckout(
        array $pricingPreview,
        ?Customer $customer = null,
        array $options = [],
        ?CarbonInterface $at = null,
        ?Outlet $outlet = null
    ): array {
        $at = $at ?? now();
        $settings = $this->settings();
        $subtotalAfterPromo = max(0, (int) data_get($pricingPreview, 'summary.subtotal_after_promo', 0));
        $manualDiscountRequested = max(0, (int) ($options['manual_discount'] ?? 0));
        $shippingCost = max(0, (int) ($options['shipping_cost'] ?? 0));
        $requestedRedeemPoints = max(0, (int) ($options['redeem_points'] ?? 0));
        $voucher = $options['voucher'] ?? null;

        $availablePoints = $customer?->is_loyalty_member ? (int) $customer->loyalty_points : 0;
        $validatedVoucher = $this->validateVoucher($customer, $voucher, $subtotalAfterPromo, $at, $outlet);
        $voucherDiscount = $validatedVoucher
            ? $this->calculateVoucherDiscount($validatedVoucher, $subtotalAfterPromo)
            : 0;

        $afterVoucher = max(0, $subtotalAfterPromo - $voucherDiscount);
        $redeemPointValue = (int) $settings['redeem_point_value'];
        $maxRedeemPoints = $settings['enable_redeem']
            ? (int) floor($afterVoucher / max(1, $redeemPointValue))
            : 0;
        $appliedRedeemPoints = $settings['enable_redeem']
            ? min($requestedRedeemPoints, $availablePoints, $maxRedeemPoints)
            : 0;
        $pointsDiscount = $appliedRedeemPoints * $redeemPointValue;

        $afterLoyalty = max(0, $afterVoucher - $pointsDiscount);
        $manualDiscountApplied = min($manualDiscountRequested, $afterLoyalty);
        $baseGrandTotal = max(0, $afterLoyalty - $manualDiscountApplied + $shippingCost);

        // Calculate tax
        $taxService = app(TaxService::class);
        $defaultTaxRate = $taxService->getDefaultRate($outlet);
        $items = data_get($pricingPreview, 'items', []);
        $productIds = collect($items)->pluck('product_id')->filter()->unique()->values();
        $productTaxes = Product::whereIn('id', $productIds)->pluck('tax_rate', 'id');
        $productTaxTypes = Product::whereIn('id', $productIds)->pluck('tax_type', 'id');

        $effectiveRate = 0;
        $taxTotal = 0;
        $taxableItems = [];

        foreach ($items as $item) {
            $pid = $item['product_id'] ?? null;
            $lineTotal = (int) ($item['line_total'] ?? 0);
            if ($pid && $lineTotal > 0) {
                $rate = (float) ($productTaxes[$pid] ?? $defaultTaxRate);
                $type = $productTaxTypes[$pid] ?? 'exclusive';
                $taxResult = $taxService->calculateLineItem($lineTotal, $type, $rate);
                $taxTotal += $taxResult['tax_amount'];
                if ($rate > 0) {
                    $effectiveRate = $rate;
                }
                $taxableItems[] = ['product_id' => $pid, 'line_total' => $lineTotal, 'tax_amount' => $taxResult['tax_amount']];
            }
        }

        // Also tax shipping if needed (simple: apply effective tax rate)
        if ($shippingCost > 0 && $effectiveRate > 0) {
            $shippingTax = (int) round($shippingCost * $effectiveRate / 100);
            $taxTotal += $shippingTax;
        }

        $grandTotal = $baseGrandTotal + $taxTotal;
        $pointsEarnedPreview = $this->calculateEarnPoints(
            $customer,
            max(0, $grandTotal - $shippingCost),
            $settings
        );

        return [
            'items' => data_get($pricingPreview, 'items', []),
            'applied_groups' => data_get($pricingPreview, 'applied_groups', []),
            'consumed_quantities' => data_get($pricingPreview, 'consumed_quantities', []),
            'unmatched_items' => data_get($pricingPreview, 'unmatched_items', []),
            'summary' => [
                'base_subtotal' => (int) data_get($pricingPreview, 'summary.base_subtotal', 0),
                'promo_discount_total' => (int) data_get($pricingPreview, 'summary.promo_discount_total', 0),
                'subtotal_after_promo' => $subtotalAfterPromo,
                'voucher_discount_total' => $voucherDiscount,
                'loyalty_discount_total' => $pointsDiscount,
                'manual_discount_total' => $manualDiscountApplied,
                'shipping_cost' => $shippingCost,
                'tax_total' => $taxTotal,
                'tax_rate' => $effectiveRate ?: null,
                'grand_total' => $grandTotal,
                'available_loyalty_points' => $availablePoints,
                'requested_redeem_points' => $requestedRedeemPoints,
                'applied_redeem_points' => $appliedRedeemPoints,
                'points_value' => $redeemPointValue,
                'points_earned_preview' => $pointsEarnedPreview,
            ],
            'customer' => $customer ? [
                'id' => $customer->id,
                'is_loyalty_member' => (bool) $customer->is_loyalty_member,
                'member_code' => $customer->member_code,
                'loyalty_tier' => $customer->loyalty_tier,
                'loyalty_points' => $availablePoints,
            ] : null,
            'voucher' => $validatedVoucher ? $this->serializeVoucher($validatedVoucher) : null,
            'eligible_vouchers' => $customer
                 ? $this->eligibleVouchersForCustomer($customer, $subtotalAfterPromo, $at, $outlet)
                     ->map(fn (CustomerVoucher $eligibleVoucher) => $this->serializeVoucher($eligibleVoucher))
                     ->values()
                     ->all()
                : [],
            'settings' => $this->settingsPayload(),
        ];
    }

    public function eligibleVouchersForCustomer(
        Customer $customer,
        int $subtotalAfterPromo = 0,
        ?CarbonInterface $at = null,
        ?Outlet $outlet = null
    ): Collection {
        $at = $at ?? now();

        return $customer->vouchers()
            ->where('is_active', true)
            ->where('is_used', false)
            ->where(function ($query) use ($outlet) {
                $query->whereNull('outlet_id');
                if ($outlet) {
                    $query->orWhere('outlet_id', $outlet->id);
                }
            })
            ->where(function ($query) use ($at) {
                $query->whereNull('starts_at')->orWhere('starts_at', '<=', $at);
            })
            ->where(function ($query) use ($at) {
                $query->whereNull('expires_at')->orWhere('expires_at', '>=', $at);
            })
            ->orderBy('expires_at')
            ->get()
            ->filter(fn (CustomerVoucher $voucher) => $subtotalAfterPromo >= (int) $voucher->minimum_order)
            ->values();
    }

    public function finalizeTransaction(
        Transaction $transaction,
        ?Customer $customer,
        array $checkoutPreview
    ): ?Customer {
        if (! $customer) {
            return null;
        }

        $settings = $this->settings();
        $customer = $customer->fresh();

        if ($customer->is_loyalty_member) {
            $customer = $this->ensureMembership($customer);
        }

        $voucherCode = (string) ($transaction->customer_voucher_code ?? '');
        $voucher = $voucherCode !== ''
            ? CustomerVoucher::query()
                ->where('customer_id', $customer->id)
                ->where('code', $voucherCode)
                ->first()
            : null;

        $redeemedPoints = (int) ($transaction->loyalty_points_redeemed ?? 0);
        if ($redeemedPoints > 0 && $customer->is_loyalty_member && $settings['enable_redeem']) {
            $customer->decrement('loyalty_points', $redeemedPoints);

            $this->recordHistory(
                $customer->fresh(),
                $transaction,
                LoyaltyPointHistory::TYPE_REDEEM,
                -$redeemedPoints,
                (int) ($transaction->loyalty_discount_total ?? 0),
                'Redeem poin pada transaksi '.$transaction->invoice
            );
        }

        if ($voucher) {
            // ponytail: atomic single-use claim — reject when another checkout already used it concurrently
            $claimed = CustomerVoucher::whereKey($voucher->id)
                ->where('is_used', false)
                ->update([
                    'is_used' => true,
                    'used_at' => now(),
                    'used_transaction_id' => $transaction->id,
                ]);

            if ($claimed !== 1) {
                throw ValidationException::withMessages([
                    'voucher_code' => 'Voucher sudah digunakan pada transaksi lain.',
                ]);
            }

            $this->recordHistory(
                $customer->fresh(),
                $transaction,
                LoyaltyPointHistory::TYPE_VOUCHER,
                0,
                (int) ($transaction->customer_voucher_discount ?? 0),
                'Voucher '.$voucher->code.' digunakan'
            );
        }

        $eligibleSpendForPoints = max(
            0,
            (int) $transaction->grand_total - (int) $transaction->shipping_cost
        );
        $earnedPoints = $this->calculateEarnPoints($customer, $eligibleSpendForPoints, $settings);

        $transaction->forceFill([
            'loyalty_points_earned' => $earnedPoints,
        ])->save();

        $customer->forceFill([
            'loyalty_points' => max(0, (int) $customer->loyalty_points) + $earnedPoints,
            'loyalty_total_spent' => (int) $customer->loyalty_total_spent + (int) $transaction->grand_total,
            'loyalty_transaction_count' => (int) $customer->loyalty_transaction_count + 1,
            'last_purchase_at' => now(),
        ])->save();

        if ($earnedPoints > 0) {
            $this->recordHistory(
                $customer->fresh(),
                $transaction,
                LoyaltyPointHistory::TYPE_EARN,
                $earnedPoints,
                (int) $transaction->grand_total,
                'Poin transaksi '.$transaction->invoice
            );
        }

        return $customer->fresh();
    }

    public function validateVoucher(
        ?Customer $customer,
        mixed $voucher,
        int $subtotalAfterPromo,
        ?CarbonInterface $at = null,
        ?Outlet $outlet = null
    ): ?CustomerVoucher {
        $at = $at ?? now();

        if (! $customer || ! $voucher instanceof CustomerVoucher) {
            return null;
        }

        if ((int) $voucher->customer_id !== (int) $customer->id) {
            return null;
        }

        if ($voucher->outlet_id && (! $outlet || (int) $voucher->outlet_id !== (int) $outlet->id)) {
            return null;
        }

        if (! $voucher->is_active || $voucher->is_used) {
            return null;
        }

        if ($voucher->starts_at && $voucher->starts_at->gt($at)) {
            return null;
        }

        if ($voucher->expires_at && $voucher->expires_at->lt($at)) {
            return null;
        }

        if ($subtotalAfterPromo < (int) $voucher->minimum_order) {
            return null;
        }

        return $voucher;
    }

    public function calculateVoucherDiscount(CustomerVoucher $voucher, int $subtotalAfterPromo): int
    {
        $discount = match ($voucher->discount_type) {
            CustomerVoucher::TYPE_PERCENTAGE => (int) round($subtotalAfterPromo * ((float) $voucher->discount_value / 100)),
            CustomerVoucher::TYPE_FIXED_AMOUNT => (int) round((float) $voucher->discount_value),
            default => 0,
        };

        return min($subtotalAfterPromo, max(0, $discount));
    }

    public function serializeVoucher(CustomerVoucher $voucher): array
    {
        return [
            'id' => $voucher->id,
            'code' => $voucher->code,
            'name' => $voucher->name,
            'discount_type' => $voucher->discount_type,
            'discount_value' => (float) $voucher->discount_value,
            'minimum_order' => (int) $voucher->minimum_order,
            'expires_at' => optional($voucher->expires_at)?->toIso8601String(),
            'starts_at' => optional($voucher->starts_at)?->toIso8601String(),
            'used_at' => optional($voucher->used_at)?->toIso8601String(),
            'status' => $voucher->currentStatusLabel(),
        ];
    }

    private function calculateEarnPoints(?Customer $customer, int $eligibleSpend, array $settings): int
    {
        if (! $customer?->is_loyalty_member || ! $settings['enable_earn']) {
            return 0;
        }

        return (int) floor($eligibleSpend / max(1, (int) $settings['earn_rate_amount']));
    }

    private function recordHistory(
        Customer $customer,
        Transaction $transaction,
        string $type,
        int $pointsDelta,
        int $amountDelta,
        string $notes
    ): void {
        LoyaltyPointHistory::create([
            'customer_id' => $customer->id,
            'transaction_id' => $transaction->id,
            'type' => $type,
            'points_delta' => $pointsDelta,
            'balance_after' => max(0, (int) $customer->loyalty_points),
            'amount_delta' => max(0, $amountDelta),
            'reference' => $transaction->invoice,
            'notes' => $notes,
        ]);
    }

    private function generateMemberCode(): string
    {
        do {
            $code = 'MEM-'.Str::upper(Str::random(8));
        } while (Customer::query()->where('member_code', $code)->exists());

        return $code;
    }
}
