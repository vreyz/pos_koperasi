<?php

namespace App\Services\Inventory;

use RuntimeException;

/** Pembaca dump PostgreSQL iPos (blok "COPY tabel (kolom) FROM stdin"). Hanya tabel yang diminta yang dimuat. */
class IposDump
{
    /**
     * @param  list<string>  $tables
     * @return array<string, list<array<string, ?string>>>
     */
    public static function read(string $path, array $tables): array
    {
        $handle = @fopen($path, 'r');
        if (! $handle) {
            throw new RuntimeException("Berkas dump tidak bisa dibuka: {$path}");
        }
        $out = array_fill_keys($tables, []);
        $current = null;
        $columns = [];
        while (($line = fgets($handle)) !== false) {
            if ($current === null) {
                if (preg_match('/^COPY (?:public\.)?"?(\w+)"? \(([^)]*)\) FROM stdin;/', $line, $m) && in_array($m[1], $tables, true)) {
                    $current = $m[1];
                    $columns = array_map(fn ($c) => trim($c, ' "'), explode(',', $m[2]));
                }

                continue;
            }
            $line = rtrim($line, "\r\n");
            if ($line === '\\.') {
                $current = null;

                continue;
            }
            $values = array_map(fn ($v) => $v === '\\N' ? null : stripcslashes($v), explode("\t", $line));
            $out[$current][] = array_combine($columns, array_slice(array_pad($values, count($columns), null), 0, count($columns)));
        }
        fclose($handle);

        return $out;
    }
}
