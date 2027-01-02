<?php

namespace App\Services;

use App\Models\GoodsReceiving;
use App\Models\GoodsReceivingItem;
use App\Models\Payable;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\ProductWarehouse;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class GoodsReceivingService
{
    public function __construct(
        private readonly StockMutationService $stockMutationService,
        private readonly AuditLogService $auditLogService,
        private readonly OutletAccessService $outletAccessService,
        private readonly BatchService $batches,
    ) {}

    /** <pemasok>.<tgl terima yymmdd>.<urut PO>-<tahun PO>, mis. IDGR.270115.003-27. */
    private function lotBase(PurchaseOrder $order, GoodsReceiving $receiving): string
    {
        $po = preg_match('#^PO-(\d+)/.+/(\d{2})$#', $order->document_number, $m) ? "{$m[1]}-{$m[2]}" : Str::limit($order->document_number, 40, '');

        return ($order->supplier?->code ?: Supplier::NO_SUPPLIER).'.'.$receiving->received_at->format('ymd').'.'.$po;
    }

    public function receive(PurchaseOrder $order, array $items, ?string $notes, int $userId, ?string $supplierInvoice = null): GoodsReceiving
    {
        // ponytail: retry only on document_number unique collisions (concurrent receipts pick the same next number)
        return retry(3, function () use ($order, $items, $notes, $userId, $supplierInvoice) {
            return DB::transaction(function () use ($order, $items, $notes, $userId, $supplierInvoice) {
                // ponytail: lock the order + its items so concurrent receipts cannot double-consume the same PO item
                $order = PurchaseOrder::with('items')->whereKey($order->id)->lockForUpdate()->firstOrFail();
                $user = User::findOrFail($userId);
                $warehouse = $order->warehouse_id ? Warehouse::findOrFail($order->warehouse_id) : null;
                abort_unless($this->outletAccessService->canUseWarehouse($user, $warehouse), 403);

                if (! in_array($order->status, ['ordered', 'partial_received'])) {
                    throw ValidationException::withMessages([
                        'purchase_order_id' => 'Hanya PO berstatus ordered/partial yang dapat diterima.',
                    ]);
                }

                $receiving = GoodsReceiving::create([
                    'purchase_order_id' => $order->id,
                    'supplier_id' => $order->supplier_id,
                    'warehouse_id' => $order->warehouse_id,
                    'document_number' => DocumentNumber::forSupplier('goods_receivings', 'GR-', $order->supplier_id),
                    'supplier_invoice' => $supplierInvoice,
                    'notes' => $notes,
                    'received_by' => $userId,
                    'received_at' => now(),
                ]);

                foreach ($items as $item) {
                    $poItem = $order->items->firstWhere('id', $item['purchase_order_item_id']);
                    if (! $poItem) {
                        throw ValidationException::withMessages([
                            'items' => 'Item tidak ditemukan di PO.',
                        ]);
                    }
                    $qtyReceived = (int) $item['qty_received'];

                    $outstanding = $poItem->qty_ordered - $poItem->qty_received;
                    if ($qtyReceived > $outstanding) {
                        throw ValidationException::withMessages([
                            'items' => "Qty diterima melebihi sisa item {$poItem->product_id}.",
                        ]);
                    }

                    // Satu baris penerimaan = satu lot: satu harga beli, satu tanggal kedaluwarsa.
                    $product = Product::whereKey($poItem->product_id)->lockForUpdate()->firstOrFail();
                    $unitPrice = round((float) ($item['unit_price'] ?? $poItem->unit_price), 2);
                    $expiredAt = ($item['expired_at'] ?? null) ?: null;
                    $line = GoodsReceivingItem::create([
                        'goods_receiving_id' => $receiving->id,
                        'purchase_order_item_id' => $poItem->id,
                        'product_id' => $poItem->product_id,
                        'qty_received' => $qtyReceived,
                        'unit_price' => $unitPrice,
                        'lot_number' => $this->batches->lotNumber($product->id, ($item['batch_number'] ?? null) ?: $this->lotBase($order, $receiving)),
                        'expired_at' => $expiredAt,
                        'notes' => $item['notes'] ?? null,
                    ]);

                    $poItem->increment('qty_received', $qtyReceived);

                    $this->batches->closeOldStock($product);
                    $stockBefore = (int) $product->stock;
                    // Increment legacy stock
                    $product->increment('stock', $qtyReceived);
                    // Increment warehouse pivot stock
                    if ($order->warehouse_id) {
                        ProductWarehouse::firstOrCreate(
                            ['product_id' => $product->id, 'warehouse_id' => $order->warehouse_id],
                            ['stock' => 0]
                        )->increment('stock', $qtyReceived);
                    }

                    if ($order->warehouse_id && ! $product->is_kantin) {
                        ProductBatch::create([
                            'product_id' => $product->id, 'warehouse_id' => $order->warehouse_id, 'batch_number' => $line->lot_number,
                            'expired_at' => $expiredAt, 'received_at' => today(), 'stock' => $qtyReceived,
                            'unit_cost' => $product->consignor_id ? null : $unitPrice, 'goods_receiving_item_id' => $line->id,
                        ]);
                    }
                    $this->batches->setLatestPrice($product, $unitPrice);

                    $this->stockMutationService->recordPurchaseInbound(
                        product: $product,
                        goodsReceiving: $receiving,
                        qty: $qtyReceived,
                        stockBefore: $stockBefore,
                        stockAfter: (int) $product->stock,
                        notes: 'Penerimaan dari PO '.$order->document_number,
                        userId: $userId,
                    );
                }

                $this->updateOrderStatus($order);

                if ($receiving->supplier_id) {
                    $this->createOrUpdatePayable($order, $receiving, $userId);
                }

                $this->auditLogService->log(
                    event: 'goods_receiving.created',
                    module: 'purchase',
                    auditable: $receiving,
                    description: 'Barang diterima dari PO '.$order->document_number,
                    after: [
                        'document_number' => $receiving->document_number,
                        'purchase_order_id' => $order->id,
                        'total_items' => count($items),
                    ],
                    meta: ['goods_receiving_id' => $receiving->id],
                );

                return $receiving;
            });
        }, 0, function ($e) {
            return $e instanceof QueryException && str_contains($e->getMessage(), 'document_number');
        });
    }

    private function updateOrderStatus(PurchaseOrder $order): void
    {
        $allFullyReceived = $order->items()->whereColumn('qty_received', '<', 'qty_ordered')->doesntExist();

        $status = $allFullyReceived ? 'completed' : 'partial_received';
        $updates = ['status' => $status];

        if ($status === 'completed') {
            $updates['completed_at'] = now();
        }

        $order->update($updates);
    }

    /** Satu PO satu hutang: penerimaan berikutnya menambah nilainya, pembayaran yang sudah ada tetap utuh. */
    private function createOrUpdatePayable(PurchaseOrder $order, GoodsReceiving $receiving, int $userId): void
    {
        $total = $receiving->items()->get()->sum(fn ($i) => $i->qty_received * $i->price());
        if ($total <= 0) {
            return;
        }

        $invoiceNote = $receiving->supplier_invoice ? ' · Nota '.$receiving->supplier_invoice : '';
        $payable = Payable::where('purchase_order_id', $order->id)->lockForUpdate()->first();
        if ($payable) {
            $payable->total += $total;
            $payable->note = trim($payable->note.$invoiceNote);
            $payable->status = $payable->paid <= 0 ? 'unpaid' : ($payable->paid >= $payable->total ? 'paid' : 'partial');
            $payable->save();

            return;
        }

        $payable = Payable::create([
            'purchase_order_id' => $order->id,
            'supplier_id' => $order->supplier_id,
            'document_number' => $receiving->document_number,
            'total' => $total,
            'paid' => 0,
            'due_date' => now()->addDays(30),
            'status' => 'unpaid',
            'note' => 'Otomatis dari penerimaan PO '.$order->document_number.$invoiceNote,
        ]);

        if ($payable->wasRecentlyCreated) {
            $this->auditLogService->log(
                event: 'payable.created_from_receiving',
                module: 'payable',
                auditable: $payable,
                description: 'Hutang otomatis dari penerimaan PO '.$order->document_number,
                after: [
                    'payable_id' => $payable->id,
                    'supplier_id' => $payable->supplier_id,
                    'total' => $payable->total,
                    'document_number' => $payable->document_number,
                    'purchase_order_id' => $order->id,
                ],
                meta: ['goods_receiving_id' => $receiving->id],
            );
        }
    }
}
