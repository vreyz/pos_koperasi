<?php

namespace App\Services;

use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PurchaseOrderService
{
    public function __construct(
        private readonly AuditLogService $auditLogService,
        private readonly OutletAccessService $outletAccessService
    ) {}

    /** Divisi pembuat PO (3 huruf di nomor PO). */
    public const DIVISIONS = ['KSR' => 'Kasir / Toko', 'KTN' => 'Kantin', 'KUU' => 'Kepala Unit Usaha', 'BDH' => 'Bendahara'];

    public const DEFAULT_DIVISION = 'KSR';

    /** Bagian nomor PO yang tidak bergantung pemasok & divisi: urut (mulai 001 tiap tahun) dan bulan/tahun. */
    public function numberParts(): array
    {
        return ['sequence' => DocumentNumber::next('purchase_orders', 'PO-'), 'period' => DocumentNumber::period()];
    }

    /** PO-<urut>/<pemasok>/<divisi>/<bulan romawi>/<tahun>, mis. PO-003/IDGR/KSR/I/27. */
    public function generateDocumentNumber(?int $supplierId = null, ?string $division = null): string
    {
        $parts = $this->numberParts();
        $supplier = $supplierId ? Supplier::whereKey($supplierId)->value('code') : null;

        return "PO-{$parts['sequence']}/".($supplier ?: Supplier::NO_SUPPLIER).'/'.($division ?: self::DEFAULT_DIVISION)."/{$parts['period']}";
    }

    /** Barang titipan bukan pembelian: lewat PO hutangnya tercatat dua kali (ke supplier saat diterima, ke penitip saat terjual). */
    public static function consignedError(iterable $productIds): ?string
    {
        $titles = Product::whereIn('id', $productIds)->whereNotNull('consignor_id')->orderBy('title')->pluck('title');

        return $titles->isEmpty() ? null : 'Barang titipan tidak bisa lewat Pembelian: '.$titles->implode(', ').'. Catat di menu Konsinyasi, tombol Titip masuk.';
    }

    public function createOrder(array $data, array $items, int $userId): PurchaseOrder
    {
        if ($error = self::consignedError(array_column($items, 'product_id'))) {
            throw ValidationException::withMessages(['items' => $error]);
        }
        $warehouseId = $data['warehouse_id'] ?? null;
        if ($warehouseId) {
            $user = User::findOrFail($userId);
            $warehouse = Warehouse::findOrFail($warehouseId);
            abort_unless($this->outletAccessService->canUseWarehouse($user, $warehouse), 403);
        }

        // Nomor urut bisa bentrok bila dua PO disimpan bersamaan: ambil nomor berikutnya lalu coba lagi.
        return retry(3, fn () => DB::transaction(function () use ($data, $items, $userId) {
            $order = PurchaseOrder::create([
                'supplier_id' => $data['supplier_id'] ?? null,
                'warehouse_id' => $data['warehouse_id'] ?? null,
                'document_number' => ($data['document_number'] ?? null) ?: $this->generateDocumentNumber($data['supplier_id'] ?? null, $data['division'] ?? null),
                'status' => 'draft',
                'notes' => $data['notes'] ?? null,
                'created_by' => $userId,
            ]);

            foreach ($items as $item) {
                PurchaseOrderItem::create([
                    'purchase_order_id' => $order->id,
                    'product_id' => $item['product_id'],
                    'qty_ordered' => $item['qty_ordered'],
                    'qty_received' => 0,
                    'unit_price' => $item['unit_price'],
                ]);
            }

            $this->auditLogService->log(
                event: 'purchase_order.created',
                module: 'purchase',
                auditable: $order,
                description: 'Purchase order '.$order->document_number.' dibuat.',
                after: [
                    'document_number' => $order->document_number,
                    'supplier_id' => $order->supplier_id,
                    'status' => 'draft',
                    'total_items' => count($items),
                ],
                meta: ['purchase_order_id' => $order->id],
            );

            return $order;
        }), 0, fn ($e) => $e instanceof UniqueConstraintViolationException && empty($data['document_number']));
    }

    public function placeOrder(PurchaseOrder $order): void
    {
        DB::transaction(function () use ($order) {
            $before = $order->replicate();

            $order->update([
                'status' => 'ordered',
                'ordered_at' => now(),
            ]);

            $this->auditLogService->log(
                event: 'purchase_order.ordered',
                module: 'purchase',
                auditable: $order,
                description: 'Purchase order '.$order->document_number.' dipesan ke supplier.',
                before: ['status' => $before->status],
                after: ['status' => 'ordered'],
                meta: ['purchase_order_id' => $order->id],
            );
        });
    }

    public function cancelOrder(PurchaseOrder $order): void
    {
        DB::transaction(function () use ($order) {
            $before = $order->replicate();

            $order->update([
                'status' => 'cancelled',
            ]);

            $this->auditLogService->log(
                event: 'purchase_order.cancelled',
                module: 'purchase',
                auditable: $order,
                description: 'Purchase order '.$order->document_number.' dibatalkan.',
                before: ['status' => $before->status],
                after: ['status' => 'cancelled'],
                meta: ['purchase_order_id' => $order->id],
            );
        });
    }
}
