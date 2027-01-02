<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Menu kantin custom: harganya diketik kasir saat menjual. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', fn (Blueprint $table) => $table->boolean('open_price')->default(false));
        Schema::table('carts', fn (Blueprint $table) => $table->unsignedInteger('custom_price')->nullable());
    }

    public function down(): void
    {
        Schema::table('products', fn (Blueprint $table) => $table->dropColumn('open_price'));
        Schema::table('carts', fn (Blueprint $table) => $table->dropColumn('custom_price'));
    }
};
