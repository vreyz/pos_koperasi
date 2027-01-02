<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Product extends Model
{
    use HasFactory;

    protected $casts = [
        'id' => 'integer',
        'category_id' => 'integer',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
        'buy_price' => 'integer',
        'sell_price' => 'integer',
        'stock' => 'integer',
        'tax_rate' => 'decimal:2',
        'min_stock' => 'integer',
        'max_stock' => 'integer',
        'is_composite' => 'boolean',
        'no_expiry' => 'boolean',
        'is_kantin' => 'boolean',
        'open_price' => 'boolean', // harga diketik kasir saat menjual
    ];

    /** Batas harga yang diketik kasir, supaya barcode yang ter-scan ke kolom harga tidak jadi harga. */
    public const MAX_OPEN_PRICE = 1_000_000;

    protected $fillable = [
        'image',
        'barcode',
        'sku',
        'title',
        'description',
        'buy_price',
        'sell_price',
        'category_id',
        'stock',
        'tax_type',
        'tax_rate',
        'min_stock',
        'max_stock',
        'is_composite',
        'consignor_id',
        'is_kantin',
        'open_price',
    ];

    /** Nomor 4 angka berikutnya untuk barang tanpa barcode (0487 sesudah 0486). */
    public static function nextSku(): string
    {
        $last = (int) static::query()->whereRaw('LENGTH(sku) = 4')->pluck('sku')->filter(fn ($s) => ctype_digit((string) $s))->max();
        do {
            $sku = str_pad((string) ++$last, 4, '0', STR_PAD_LEFT);
        } while (static::query()->where('sku', $sku)->orWhere('barcode', $sku)->exists());

        return $sku;
    }

    /** Penitip bila barang ini titipan (konsinyasi); harga titip = buy_price. */
    public function consignor()
    {
        return $this->belongsTo(Consignor::class);
    }

    /** Rincian stok per tanggal kedaluwarsa. */
    public function batches()
    {
        return $this->hasMany(ProductBatch::class);
    }

    /** Barang yang bisa dijual: ada stok di gudang ini, atau barang kantin (stoknya tidak dihitung). */
    public function scopeSellable(Builder $query, ?int $warehouseId): void
    {
        $query->where(fn ($q) => $q->where('is_kantin', true)->orWhere(fn ($s) => $warehouseId
            ? $s->whereHas('warehouses', fn ($w) => $w->where('product_warehouse.warehouse_id', $warehouseId)->where('product_warehouse.stock', '>', 0))
            : $s->where('stock', '>', 0)));
    }

    public function category()
    {
        return $this->belongsTo(Category::class);
    }

    public function warehouses(): BelongsToMany
    {
        return $this->belongsToMany(Warehouse::class)
            ->withPivot('stock')
            ->using(ProductWarehouse::class)
            ->withTimestamps();
    }

    /** Saringan daftar produk; dipakai halaman dan unduhannya. */
    public function scopeListFilter($query, array $filters)
    {
        return $query
            ->when(trim((string) ($filters['search'] ?? '')), fn ($q, $s) => $q->where(fn ($w) => $w->where('title', 'like', "%{$s}%")->orWhere('barcode', 'like', "%{$s}%")->orWhere('sku', 'like', "%{$s}%")))
            ->when($filters['category_id'] ?? null, fn ($q, $id) => $q->where('category_id', $id));
    }

    public function units(): BelongsToMany
    {
        return $this->belongsToMany(Unit::class, 'product_units')
            ->withPivot(['is_base', 'conversion_factor', 'buy_price', 'sell_price', 'barcode', 'sku_suffix'])
            ->using(ProductUnit::class)
            ->withTimestamps();
    }

    public function baseUnit(): ?Unit
    {
        return $this->units()->wherePivot('is_base', true)->first();
    }

    public function components(): BelongsToMany
    {
        return $this->belongsToMany(Product::class, 'composite_product_items', 'composite_product_id', 'component_product_id')
            ->withPivot('qty')
            ->withTimestamps();
    }

    public function compositeOf(): BelongsToMany
    {
        return $this->belongsToMany(Product::class, 'composite_product_items', 'component_product_id', 'composite_product_id');
    }

    public function compositeStock(): int
    {
        if (! $this->is_composite) {
            return $this->stockTotal();
        }
        $minStock = null;
        foreach ($this->components as $component) {
            $available = (int) floor($component->stockTotal() / max(1, (float) $component->pivot->qty));
            $minStock = $minStock === null ? $available : min($minStock, $available);
        }

        return $minStock ?? 0;
    }

    public function stockOpnameItems()
    {
        return $this->hasMany(StockOpnameItem::class);
    }

    public function stockMutations()
    {
        return $this->hasMany(StockMutation::class);
    }

    public function salesReturnItems()
    {
        return $this->hasMany(SalesReturnItem::class);
    }

    public function pricingRules()
    {
        return $this->hasMany(PricingRule::class);
    }

    public function stockTotal(): int
    {
        return (int) $this->warehouses()->sum('product_warehouse.stock');
    }

    public function isLowStock(?int $warehouseId = null): bool
    {
        if ($this->min_stock <= 0) {
            return false;
        }
        $stock = $warehouseId
            ? (int) ($this->warehouses()->where('warehouse_id', $warehouseId)->first()?->pivot->stock ?? 0)
            : $this->stockTotal();

        return $stock <= $this->min_stock;
    }

    public function suggestedOrderQty(?int $warehouseId = null): int
    {
        if ($this->max_stock <= 0 || $this->min_stock <= 0) {
            return 0;
        }

        $stock = $warehouseId
            ? (int) ($this->warehouses()->where('warehouse_id', $warehouseId)->first()?->pivot->stock ?? 0)
            : $this->stockTotal();

        return max(0, $this->max_stock - $stock);
    }

    protected function image(): Attribute
    {
        return Attribute::make(
            get: fn ($value) => $value ? asset('/storage/products/'.$value) : null,
        );
    }
}
