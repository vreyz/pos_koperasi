<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/** Hak akses yang lebih rinci supaya 7 role koperasi bisa dipisah tugasnya. */
return new class extends Migration
{
    private const PERMISSIONS = [
        'settings-manage', 'product-expiry-edit', 'consignments-move', 'consignments-pay',
        'kantin-manage', 'transactions-view', 'suppliers-view', 'payables-view',
    ];

    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        foreach (self::PERMISSIONS as $name) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
        }
        foreach (['super-admin', 'manager'] as $role) {
            Role::where('name', $role)->where('guard_name', 'web')->first()?->givePermissionTo(self::PERMISSIONS);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Permission::whereIn('name', self::PERMISSIONS)->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
