<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // SHU tahun buku Y dibagikan di Y+1 dan berlaku sampai 30 Juni Y+2 (bisa diubah per tahun).
        Schema::table('shu_periods', fn (Blueprint $table) => $table->date('expires_at')->nullable()->after('finalized_at'));
        foreach (DB::table('shu_periods')->get(['id', 'year']) as $period) {
            DB::table('shu_periods')->where('id', $period->id)->update(['expires_at' => ($period->year + 2).'-06-30']);
        }
    }

    public function down(): void
    {
        Schema::table('shu_periods', fn (Blueprint $table) => $table->dropColumn('expires_at'));
    }
};
