<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TransactionDetailBatchAllocation extends Model
{
    protected $fillable = [
        'transaction_detail_id',
        'product_batch_id',
        'qty',
        'unit_cost',
        'qty_returned',
    ];

    protected $casts = [
        'qty' => 'integer',
        'unit_cost' => 'float',
        'qty_returned' => 'integer',
    ];

    public function transactionDetail()
    {
        return $this->belongsTo(TransactionDetail::class);
    }

    public function productBatch()
    {
        return $this->belongsTo(ProductBatch::class);
    }
}
