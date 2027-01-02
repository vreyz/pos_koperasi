<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProductBatch extends Model
{
    protected $fillable = ['product_id', 'warehouse_id', 'batch_number', 'expired_at', 'received_at', 'stock', 'unit_cost', 'goods_receiving_item_id'];

    protected function casts(): array
    {
        return [
            'expired_at' => 'date:Y-m-d',
            'received_at' => 'date',
            'stock' => 'integer',
            'unit_cost' => 'float',
        ];
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function warehouse()
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function scopeExpiringSoon($q, int $days = 30)
    {
        return $q->whereDate('expired_at', '<=', today()->addDays($days))
            ->whereDate('expired_at', '>=', today())
            ->where('stock', '>', 0);
    }

    /** Tanggal kedaluwarsa = hari terakhir masih boleh dijual. */
    public function scopeExpired($q)
    {
        return $q->whereDate('expired_at', '<', today())->where('stock', '>', 0);
    }

    public function transactionDetailAllocations()
    {
        return $this->hasMany(TransactionDetailBatchAllocation::class);
    }
}
