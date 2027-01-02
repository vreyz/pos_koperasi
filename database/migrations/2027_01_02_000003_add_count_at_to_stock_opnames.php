<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/** Stock opname per tanggal; kasir boleh mengisi hasil hitung & penjelasan selisih (finalisasi tetap Kepala Unit Usaha). */
return new class extends Migration
{
    private const KASIR = ['stock-opnames-access', 'stock-opnames-create'];

    public function up(): void
    {
        Schema::table('stock_opnames', fn (Blueprint $table) => $table->dateTime('count_at')->nullable()->after('warehouse_id'));

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        if ($role = Role::where('name', 'cashier')->where('guard_name', 'web')->first()) {
            foreach (self::KASIR as $name) {
                Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
            }
            $role->givePermissionTo(self::KASIR);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Schema::table('stock_opnames', fn (Blueprint $table) => $table->dropColumn('count_at'));
        if ($role = Role::where('name', 'cashier')->where('guard_name', 'web')->first()) {
            $role->revokePermissionTo(self::KASIR);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
