<?php

namespace App\Support;

/** Nomor HP/WA: disimpan berawalan 62 (format WhatsApp), ditampilkan berawalan 0. */
class Phone
{
    /** 0812-3456, +62 812 3456, 812 3456 → 628123456. Kosong atau 0 → null. */
    public static function normalize(mixed $value): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $value);
        if (ltrim($digits, '0') === '') {
            return null;
        }
        if (str_starts_with($digits, '0')) {
            return '62'.ltrim($digits, '0');
        }

        return preg_match('/^8\d{7,11}$/', $digits) ? '62'.$digits : $digits;
    }

    public static function local(mixed $value): string
    {
        $phone = self::normalize($value);

        return $phone === null ? '' : (str_starts_with($phone, '62') ? '0'.substr($phone, 2) : $phone);
    }

    /** Nomor yang bisa dibuka di WhatsApp. */
    public static function whatsapp(mixed $value): ?string
    {
        $phone = self::normalize($value);

        return $phone !== null && preg_match('/^[1-9]\d{8,14}$/', $phone) ? $phone : null;
    }
}
