<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Saldo GoPay yang seharusnya ada saat tutup kasir: saldo awal + penjualan QRIS. */
    public function up(): void
    {
        Schema::table('cashier_shifts', fn (Blueprint $table) => $table->unsignedBigInteger('expected_gopay')->nullable()->after('expected_cash'));
    }

    public function down(): void
    {
        Schema::table('cashier_shifts', fn (Blueprint $table) => $table->dropColumn('expected_gopay'));
    }
};
