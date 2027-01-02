<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class GoodsReceivingItem extends Model
{
    use HasFactory;

    protected $fillable = [
        'goods_receiving_id',
        'purchase_order_item_id',
        'product_id',
        'qty_received',
        'unit_price',
        'lot_number',
        'expired_at',
        'notes',
    ];

    protected $casts = [
        'qty_received' => 'integer',
        'unit_price' => 'float',
        'expired_at' => 'date:Y-m-d',
    ];

    /** Harga beli lot ini; penerimaan lama belum menyimpannya, jadi memakai harga PO. */
    public function price(): float
    {
        return (float) ($this->unit_price ?? $this->purchaseOrderItem?->unit_price ?? $this->product?->buy_price ?? 0);
    }

    public function goodsReceiving()
    {
        return $this->belongsTo(GoodsReceiving::class);
    }

    public function purchaseOrderItem()
    {
        return $this->belongsTo(PurchaseOrderItem::class);
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }
}
