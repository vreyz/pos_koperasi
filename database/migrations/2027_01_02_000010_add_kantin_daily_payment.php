<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/** Kasir boleh membayar invoice kantin; bayar tunai tercatat sebagai kas keluar laci. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('kantin_invoices', fn (Blueprint $t) => $t->unsignedBigInteger('cash_movement_id')->nullable()->index()->after('cash_account'));

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $permission = Permission::firstOrCreate(['name' => 'kantin-pay', 'guard_name' => 'web']);
        foreach (['super-admin', 'cashier'] as $role) {
            Role::where('name', $role)->where('guard_name', 'web')->first()?->givePermissionTo($permission);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Permission::where('name', 'kantin-pay')->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Schema::table('kantin_invoices', fn (Blueprint $t) => $t->dropColumn('cash_movement_id'));
    }
};
