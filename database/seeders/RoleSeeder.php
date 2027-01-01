<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Tujuh role koperasi. Satu orang boleh punya beberapa role.
 * Nama 'super-admin' (Admin) dan 'cashier' (Kasir) dipakai kode, jadi tidak diganti; tampilannya diatur di Utils/roles.js.
 */
class RoleSeeder extends Seeder
{
    /** Hak melihat saja, tanpa mengubah data. */
    private const VIEW = [
        'dashboard-access', 'products-access', 'categories-access', 'stock-opnames-access', 'stock-mutations-access',
        'transactions-view', 'sales-returns-access', 'cashier-shifts-access', 'receivables-access', 'customers-access',
        'suppliers-view', 'payables-view', 'purchase-orders-access', 'goods-receivings-access', 'supplier-returns-access',
        'employees-access', 'savings-access', 'deductions-access', 'financing-access', 'board-access', 'shu-access',
        'accounting-access', 'reports-access', 'profits-access', 'audit-logs-access',
    ];

    /** Role => pola nama hak akses (% = semua yang berawalan sama). */
    public const ROLES = [
        'super-admin' => ['%'],
        'Ketua' => [...self::VIEW, 'financing-approve'],
        'Kepala Unit Usaha' => [
            'dashboard-access', 'categories-%', 'products-%', 'product-expiry-edit', 'units-%', 'warehouses-%', 'price-lists-%',
            'pricing-rules-%', 'discounts-approve', 'stock-%', 'purchase-orders-%', 'goods-receivings-%', 'supplier-returns-%',
            'suppliers-access', 'payables-access', 'consignments-move', 'kantin-manage', 'transactions-view', 'transactions-confirm-payment',
            'sales-returns-%', 'cashier-shifts-access', 'cashier-shifts-force-close', 'receivables-%', 'customers-%', 'customer-%', 'crm-%',
            'dine-%', 'reports-access', 'profits-access', 'financing-access', 'financing-review',
        ],
        'Bendahara' => [
            'dashboard-access', 'accounting-%', 'reports-access', 'profits-access', 'payables-%', 'suppliers-access', 'consignments-pay',
            'receivables-%', 'transactions-view', 'transactions-confirm-payment', 'products-access', 'stock-opnames-access', 'stock-mutations-access',
            'purchase-orders-access', 'goods-receivings-access', 'supplier-returns-access', 'sales-returns-access', 'cashier-shifts-access',
            'customers-access', 'employees-access', 'savings-access', 'deductions-access', 'shu-%', 'board-access', 'financing-access', 'financing-disburse',
        ],
        // Petugas juga mencatat persetujuan atasan (atas nama penanda tangan), jadi memegang semua tahap pembiayaan.
        'Petugas Pembiayaan' => ['dashboard-access', 'employees-%', 'savings-%', 'deductions-%', 'financing-%', 'board-%', 'shu-access'],
        'cashier' => [
            'dashboard-access', 'transactions-access', 'pos-access', 'cashier-shifts-access', 'cashier-shifts-open', 'cashier-shifts-close',
            'customers-access', 'customers-create', 'receivables-access', 'receivables-pay', 'payables-access', 'payables-pay', 'suppliers-access',
            'dine-orders-access', 'dine-orders-process', 'product-expiry-edit', 'consignments-move',
        ],
        'Pengawas' => self::VIEW,
    ];

    public function run(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (self::ROLES as $name => $patterns) {
            Role::firstOrCreate(['name' => $name, 'guard_name' => 'web'])->syncPermissions(
                Permission::where(function ($query) use ($patterns) {
                    foreach ($patterns as $pattern) {
                        $query->orWhere('name', 'like', $pattern);
                    }
                })->get()
            );
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
