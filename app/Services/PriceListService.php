<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\Outlet;
use App\Models\PriceList;
use App\Models\Product;
use Illuminate\Support\Collection;

class PriceListService
{
    /** @var array<string, array{0: ?PriceList, 1: Collection}>|null */
    private ?array $memo = null;

    /** Selama $callback, daftar harga dibaca sekali per pelanggan dan outlet, bukan sekali per barang. */
    public function remembering(callable $callback): mixed
    {
        if ($this->memo !== null) {
            return $callback();
        }

        $this->memo = [];
        try {
            return $callback();
        } finally {
            $this->memo = null;
        }
    }

    public function getApplicablePriceList(?Customer $customer, ?Outlet $outlet = null): ?PriceList
    {
        $lists = PriceList::active()
            ->where(function ($query) use ($outlet) {
                $query->whereNull('outlet_id');
                if ($outlet) {
                    $query->orWhere('outlet_id', $outlet->id);
                }
            })
            ->orderByDesc('outlet_id')->orderByDesc('priority')->get();

        foreach ($lists as $list) {
            if ($list->customer_scope === 'all') {
                return $list;
            }
            if ($list->customer_scope === 'walk_in') {
                return $list;
            }
            if ($list->customer_scope === 'registered' && $customer) {
                return $list;
            }
            if ($list->customer_scope === 'member' && $customer?->is_loyalty_member) {
                return $list;
            }
            if ($list->customer_scope === 'segment' && $customer && $list->customer_segment_id) {
                if ($customer->segments()->where('customer_segment_id', $list->customer_segment_id)->exists()) {
                    return $list;
                }
            }
        }

        return null;
    }

    public function getProductPrice(PriceList $priceList, int $productId): ?int
    {
        return $priceList->items()->where('product_id', $productId)->value('price');
    }

    public function getBasePrice(Product $product, ?Customer $customer, ?Outlet $outlet = null): int
    {
        if ($product->is_composite) {
            return (int) $product->components->sum(
                fn ($c) => (int) $c->sell_price * (float) $c->pivot->qty
            );
        }

        if ($this->memo !== null) {
            [$priceList, $prices] = $this->memo[($customer?->id ?? '-').'|'.($outlet?->id ?? '-')] ??= $this->listWithPrices($customer, $outlet);

            return (int) ($prices->get($product->id) ?? $product->sell_price);
        }

        $priceList = $this->getApplicablePriceList($customer, $outlet);
        if (! $priceList) {
            return (int) $product->sell_price;
        }

        return (int) ($this->getProductPrice($priceList, $product->id) ?? $product->sell_price);
    }

    /** @return array{0: ?PriceList, 1: Collection} */
    private function listWithPrices(?Customer $customer, ?Outlet $outlet): array
    {
        $priceList = $this->getApplicablePriceList($customer, $outlet);

        return [$priceList, $priceList ? $priceList->items()->pluck('price', 'product_id') : collect()];
    }
}
