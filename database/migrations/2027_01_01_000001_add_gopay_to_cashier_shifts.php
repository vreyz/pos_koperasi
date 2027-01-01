<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Saldo GoPay saat buka dan tutup kasir; null = tidak dicatat. */
    public function up(): void
    {
        Schema::table('cashier_shifts', function (Blueprint $table) {
            $table->unsignedBigInteger('opening_gopay')->nullable()->after('opening_cash');
            $table->unsignedBigInteger('actual_gopay')->nullable()->after('actual_cash');
        });
    }

    public function down(): void
    {
        Schema::table('cashier_shifts', fn (Blueprint $table) => $table->dropColumn(['opening_gopay', 'actual_gopay']));
    }
};
