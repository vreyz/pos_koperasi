<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Nama barang yang diketik kasir saat memakai Input Manual; null = nama barang dari daftar produk. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('carts', fn (Blueprint $table) => $table->string('item_name', 60)->nullable());
        Schema::table('transaction_details', fn (Blueprint $table) => $table->string('item_name', 60)->nullable());
    }

    public function down(): void
    {
        Schema::table('carts', fn (Blueprint $table) => $table->dropColumn('item_name'));
        Schema::table('transaction_details', fn (Blueprint $table) => $table->dropColumn('item_name'));
    }
};
