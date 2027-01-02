<?php

namespace App\Http\Controllers\Apps;

use App\Exports\ArrayExport;
use App\Exports\SheetsExport;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;

/** Menulis tabel yang sedang tampil (sudah disaring di layar) ke Excel. Tidak membaca data apa pun dari server. */
class TableExportController extends Controller
{
    public function __invoke(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'tables' => ['required', 'array', 'min:1', 'max:20'],
            'tables.*.title' => ['nullable', 'string', 'max:100'],
            'tables.*.headings' => ['present', 'array', 'max:60'],
            'tables.*.rows' => ['present', 'array', 'max:50000'],
        ]);

        $sheets = [];
        foreach ($data['tables'] as $i => $table) {
            $rows = array_map(fn ($row) => array_map(fn ($v) => is_scalar($v) ? $v : null, array_values((array) $row)), $table['rows']);
            $title = trim(preg_replace('/[\\\\\/\?\*\[\]:]/', ' ', (string) ($table['title'] ?? ''))) ?: 'Tabel';
            $title = mb_substr($title, 0, 31);
            if (isset($sheets[$title])) {
                $title = mb_substr($title, 0, 27).' '.($i + 1);
            }
            // NIP, barcode, dan kode berangka panjang/berawalan nol tetap teks.
            $formats = [];
            foreach ($rows as $row) {
                foreach ($row as $c => $v) {
                    if (is_string($v) && preg_match('/^(0\d+|\d{9,})$/', $v)) {
                        $formats[Coordinate::stringFromColumnIndex($c + 1)] = '@';
                    }
                }
            }
            $sheets[$title] = new ArrayExport(array_map('strval', $table['headings']), $rows, $formats);
        }

        return Excel::download(new SheetsExport($sheets), (Str::slug($data['name']) ?: 'daftar').'-'.now()->format('Ymd-Hi').'.xlsx');
    }
}
