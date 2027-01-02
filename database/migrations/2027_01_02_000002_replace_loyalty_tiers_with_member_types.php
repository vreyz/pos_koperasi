<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tier Regular/Silver/Gold/Platinum diganti tiga kategori member:
 * anggota (Anggota Koperasi), pegawai (Pegawai Non Anggota), umum (Non Member).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->string('loyalty_tier', 30)->default('umum')->change();
        });

        DB::table('customers')->update(['loyalty_tier' => DB::raw(
            "CASE WHEN is_loyalty_member = 1 THEN 'anggota' WHEN employee_type IS NOT NULL THEN 'pegawai' ELSE 'umum' END"
        )]);

        // Aturan harga yang dulu memilih tier tertentu hanya berlaku untuk member = anggota.
        DB::table('pricing_rules')->whereNotNull('eligible_loyalty_tiers')
            ->update(['eligible_loyalty_tiers' => json_encode(['anggota'])]);
    }

    public function down(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->string('loyalty_tier', 30)->default('regular')->change();
        });

        DB::table('customers')->update(['loyalty_tier' => 'regular']);
        DB::table('pricing_rules')->whereNotNull('eligible_loyalty_tiers')->update(['eligible_loyalty_tiers' => null]);
    }
};
