<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\WithMultipleSheets;

/** Beberapa tabel dalam satu berkas, satu sheet per tabel. */
class SheetsExport implements WithMultipleSheets
{
    /** @param  array<string, ArrayExport>  $sheets  nama sheet => isi */
    public function __construct(private readonly array $sheets) {}

    public function sheets(): array
    {
        return array_map(fn ($title, $sheet) => $sheet->named((string) $title), array_keys($this->sheets), $this->sheets);
    }
}
