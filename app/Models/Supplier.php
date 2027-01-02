<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class Supplier extends Model
{
    use HasFactory;

    /** Kode pemasok untuk nomor PO & lot bila PO tanpa pemasok. */
    public const NO_SUPPLIER = 'UMUM';

    protected $fillable = [
        'name',
        'code',
        'phone',
        'email',
        'address',
    ];

    protected static function booted(): void
    {
        static::saving(function (self $supplier) {
            $supplier->code = $supplier->code ? strtoupper($supplier->code) : self::makeCode((string) $supplier->name, $supplier->id);
        });
    }

    /** Singkatan 4 huruf dari nama (bentuk usaha dilewati), dibuat unik. Bisa diganti di menu Supplier. */
    public static function makeCode(string $name, ?int $ignoreId = null): string
    {
        $words = preg_split('/[^A-Z0-9]+/', strtoupper(Str::ascii($name)), -1, PREG_SPLIT_NO_EMPTY);
        $main = array_values(array_diff($words, ['PT', 'CV', 'UD', 'PD', 'TB', 'TOKO', 'TBK'])) ?: $words;
        $letters = implode('', $main);
        $short = match (true) {
            count($main) >= 4 => implode('', array_map(fn ($w) => $w[0], array_slice($main, 0, 4))),
            count($main) === 1 => $main[0][0].preg_replace('/[AEIOU]/', '', substr($main[0], 1)),
            count($main) > 1 => implode('', array_map(fn ($w, $i) => substr($w, 0, count($main) === 3 && $i ? 1 : 2), $main, array_keys($main))),
            default => '',
        };
        $base = str_pad(substr(strlen($short) >= 4 ? $short : $letters, 0, 4), 4, 'X');
        $taken = fn (string $code) => $code === self::NO_SUPPLIER
            || static::query()->where('code', $code)->when($ignoreId, fn ($q) => $q->whereKeyNot($ignoreId))->exists();
        for ($code = $base, $n = 2; $taken($code); $n++) {
            $code = substr($base, 0, 4 - strlen((string) $n)).$n;
        }

        return $code;
    }

    public function payables()
    {
        return $this->hasMany(Payable::class);
    }
}
