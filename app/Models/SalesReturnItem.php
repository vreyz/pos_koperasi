<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class SalesReturnItem extends Model
{
    use HasFactory;

    protected $fillable = [
        'sales_return_id',
        'transaction_detail_id',
        'product_id',
        'qty_sold',
        'qty_returned_before',
        'qty_return',
        'unit_price',
        'subtotal',
        'return_reason',
        'restock_to_inventory',
        'stock_cost',
    ];

    protected $casts = [
        'sales_return_id' => 'integer',
        'transaction_detail_id' => 'integer',
        'product_id' => 'integer',
        'qty_sold' => 'integer',
        'qty_returned_before' => 'integer',
        'qty_return' => 'integer',
        'unit_price' => 'integer',
        'subtotal' => 'integer',
        'stock_cost' => 'integer',
        'restock_to_inventory' => 'boolean',
    ];

    /** Bagian penitip pada barang titipan yang diretur: harga titip saat terjual x jumlah kembali. */
    public static function consignorPart(int|float $consignmentCost, int|float $qtySold, int|float $qtyReturn): int
    {
        return (int) round($consignmentCost * $qtyReturn / max(1, $qtySold));
    }

    public function salesReturn()
    {
        return $this->belongsTo(SalesReturn::class);
    }

    public function transactionDetail()
    {
        return $this->belongsTo(TransactionDetail::class);
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }
}
