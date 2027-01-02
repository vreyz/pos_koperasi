<?php

use App\Models\Supplier;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Satu lot = satu penerimaan, satu harga beli, satu tanggal kedaluwarsa. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('suppliers', fn (Blueprint $t) => $t->string('code', 4)->nullable()->unique()->after('name'));
        Schema::table('goods_receiving_items', function (Blueprint $t) {
            $t->decimal('unit_price', 15, 2)->nullable()->after('qty_received');
            $t->string('lot_number', 100)->nullable()->after('unit_price');
            $t->date('expired_at')->nullable()->after('lot_number');
        });
        Schema::table('product_batches', function (Blueprint $t) {
            $t->decimal('unit_cost', 15, 2)->nullable()->after('stock');
            $t->foreignId('goods_receiving_item_id')->nullable()->after('unit_cost')->constrained()->nullOnDelete();
        });
        Schema::table('transaction_detail_batch_allocations', function (Blueprint $t) {
            $t->decimal('unit_cost', 15, 2)->nullable()->after('qty');
            $t->integer('qty_returned')->default(0)->after('unit_cost');
        });
        // Modal yang benar-benar dipakai saat kejadian; kosong = dihitung dari harga beli barang.
        Schema::table('transaction_details', fn (Blueprint $t) => $t->bigInteger('stock_cost')->nullable());
        Schema::table('sales_return_items', fn (Blueprint $t) => $t->bigInteger('stock_cost')->nullable());
        Schema::table('stock_opname_items', fn (Blueprint $t) => $t->bigInteger('stock_cost')->nullable());
        Schema::table('stock_mutations', fn (Blueprint $t) => $t->bigInteger('stock_cost')->nullable());

        foreach (DB::table('suppliers')->orderBy('id')->get(['id', 'name']) as $s) {
            DB::table('suppliers')->where('id', $s->id)->update(['code' => Supplier::makeCode($s->name)]);
        }
    }

    public function down(): void
    {
        foreach (['transaction_details', 'sales_return_items', 'stock_opname_items', 'stock_mutations'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->dropColumn('stock_cost'));
        }
        Schema::table('transaction_detail_batch_allocations', fn (Blueprint $t) => $t->dropColumn(['unit_cost', 'qty_returned']));
        Schema::table('product_batches', function (Blueprint $t) {
            $t->dropConstrainedForeignId('goods_receiving_item_id');
            $t->dropColumn('unit_cost');
        });
        Schema::table('goods_receiving_items', fn (Blueprint $t) => $t->dropColumn(['unit_price', 'lot_number', 'expired_at']));
        Schema::table('suppliers', function (Blueprint $t) {
            $t->dropUnique(['code']);
            $t->dropColumn('code');
        });
    }
};
