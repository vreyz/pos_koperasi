<?php

namespace App\Services;

use App\Models\Supplier;
use Illuminate\Support\Facades\DB;

/** Nomor dokumen <awalan><urut>/<bagian>/<bulan romawi>/<tahun 2 digit>; urut mulai dari 1 lagi tiap tahun. */
class DocumentNumber
{
    private const ROMAN = ['I', 'II', 'III', 'IV', 'V', 'VI', 'VII', 'VIII', 'IX', 'X', 'XI', 'XII'];

    /** Bulan/tahun sekarang, mis. I/27. */
    public static function period(): string
    {
        return self::ROMAN[now()->month - 1].'/'.now()->format('y');
    }

    /** Nomor urut berikutnya tahun ini, dari dokumen yang sudah ada di tabel (kolomnya unik; bentrok = coba lagi). */
    public static function next(string $table, string $prefix, int $digits = 3): string
    {
        $last = DB::table($table)->where('document_number', 'like', "{$prefix}%/".now()->format('y'))->pluck('document_number')
            ->map(fn ($n) => preg_match('#^'.preg_quote($prefix, '#').'(\d+)/.+/[IVX]+/\d{2}$#', $n, $m) ? (int) $m[1] : 0)->max() ?? 0;

        return str_pad((string) ($last + 1), $digits, '0', STR_PAD_LEFT);
    }

    /** GR-001/IDGR/I/27 (penerimaan) atau RB-001/IDGR/I/27 (retur ke pemasok). */
    public static function forSupplier(string $table, string $prefix, ?int $supplierId): string
    {
        $code = $supplierId ? Supplier::whereKey($supplierId)->value('code') : null;

        return $prefix.self::next($table, $prefix).'/'.($code ?: Supplier::NO_SUPPLIER).'/'.self::period();
    }

    /**
     * Nomor nota penjualan 00001/KSR/I/27. Panggil di dalam transaksi DB: baris penghitung terkunci sampai selesai,
     * jadi dua kasir tidak mungkin mendapat nomor yang sama dan penjualan yang batal tidak menghabiskan nomor.
     */
    public static function invoice(): string
    {
        $name = 'invoice:'.now()->format('Y');
        // Satu perintah atomik: memeriksa dulu baru menambah membuat dua kasir bisa saling mengunci (deadlock) di MySQL.
        DB::table('document_counters')->upsert([['name' => $name, 'last' => 1]], ['name'], ['last' => DB::raw('document_counters.last + 1')]);

        return sprintf('%05d', DB::table('document_counters')->where('name', $name)->value('last')).'/'.PurchaseOrderService::DEFAULT_DIVISION.'/'.self::period();
    }

    /** Nomor untuk nama berkas dan kode pembayaran online, yang tidak menerima garis miring. */
    public static function safe(string $number, string $separator = '-'): string
    {
        return str_replace('/', $separator, $number);
    }
}
