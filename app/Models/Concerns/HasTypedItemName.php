<?php

namespace App\Models\Concerns;

use App\Models\Product;
use Illuminate\Support\Str;

/**
 * Baris Input Manual menyimpan nama yang diketik kasir di `item_name`. Nama itu menggantikan judul barang
 * di relasi `product` baris ini saja, sehingga keranjang, struk, pesan WA, PDF, dan retur ikut menampilkannya.
 */
trait HasTypedItemName
{
    public function setRelation($relation, $value)
    {
        if ($relation === 'product' && $value instanceof Product && ($name = $this->getAttribute('item_name'))) {
            // Salinan dengan judul yang dianggap asli: menyimpan barang dari baris ini tidak mengubah judulnya di daftar produk.
            $value = clone $value;
            $value->setAttribute('title', $name)->syncOriginalAttribute('title');
        }

        return parent::setRelation($relation, $value);
    }

    /** Huruf besar dan spasi rapi, supaya nama yang sama menjadi satu baris belanja. */
    public static function cleanItemName(?string $name): ?string
    {
        return Str::upper(Str::squish((string) $name)) ?: null;
    }
}
