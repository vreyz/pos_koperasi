<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('document_counters', function (Blueprint $t) {
            $t->string('name', 50)->primary();
            $t->unsignedInteger('last')->default(0);
        });
        Schema::table('goods_receivings', fn (Blueprint $t) => $t->string('supplier_invoice', 100)->nullable()->index()->after('document_number'));
    }

    public function down(): void
    {
        Schema::table('goods_receivings', function (Blueprint $t) {
            $t->dropIndex(['supplier_invoice']);
            $t->dropColumn('supplier_invoice');
        });
        Schema::dropIfExists('document_counters');
    }
};
