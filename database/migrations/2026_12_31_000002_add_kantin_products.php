<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Barang milik kantin yang dijual di kasir toko: tanpa hitungan stok, hasilnya dibagi dengan penjaga kantin. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', fn (Blueprint $table) => $table->boolean('is_kantin')->default(false));
        // Bagian penjaga kantin per baris penjualan; kosong = bukan barang kantin.
        Schema::table('transaction_details', fn (Blueprint $table) => $table->bigInteger('kantin_cost')->nullable());
    }

    public function down(): void
    {
        Schema::table('products', fn (Blueprint $table) => $table->dropColumn('is_kantin'));
        Schema::table('transaction_details', fn (Blueprint $table) => $table->dropColumn('kantin_cost'));
    }
};
