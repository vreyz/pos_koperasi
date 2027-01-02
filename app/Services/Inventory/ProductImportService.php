<?php

namespace App\Services\Inventory;

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductWarehouse;
use App\Models\Unit;
use App\Models\Warehouse;
use App\Services\AuditLogService;
use App\Services\Cooperative\SpreadsheetReader;
use App\Services\StockMutationService;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Unggah daftar produk dua langkah: classify() untuk dikonfirmasi, commit() menyimpan pilihan per baris.
 * Stok barang yang sudah ada tidak diubah di sini: koreksi stok lewat Stock Opname supaya ada alasannya.
 */
class ProductImportService
{
    public const HEADINGS = ['Barcode', 'SKU', 'Nama', 'Kategori', 'Harga Beli', 'Harga Jual', 'Stok', 'Min Stok', 'Max Stok', 'Tipe Pajak', 'Tarif Pajak', 'Deskripsi', 'Penitip', 'Kedaluwarsa Terdekat'];

    public const TEXT_COLUMNS = ['A' => '@', 'B' => '@'];

    public const FIELD_LABELS = [
        'barcode' => 'Barcode', 'sku' => 'SKU', 'title' => 'Nama', 'category' => 'Kategori', 'buy_price' => 'Harga beli', 'sell_price' => 'Harga jual',
        'min_stock' => 'Min stok', 'max_stock' => 'Max stok', 'tax_type' => 'Tipe pajak', 'tax_rate' => 'Tarif pajak', 'description' => 'Deskripsi',
    ];

    private const COLUMNS = [
        'barcode' => ['barcode', 'kode barcode'],
        'sku' => ['sku', 'kode', 'kode item'],
        'title' => ['nama', 'nama barang', 'nama produk', 'nama item'],
        'category' => ['kategori', 'jenis'],
        'buy_price' => ['harga beli', 'harga_beli', 'harga pokok'],
        'sell_price' => ['harga jual', 'harga_jual'],
        'stock' => ['stok', 'stock'],
        'min_stock' => ['min stok', 'min_stok'],
        'max_stock' => ['max stok', 'max_stok'],
        'tax_type' => ['tipe pajak', 'tipe_pajak'],
        'tax_rate' => ['tarif pajak', 'tarif_pajak'],
        'description' => ['deskripsi', 'keterangan'],
    ];

    private const NUMBERS = ['buy_price', 'sell_price', 'stock', 'min_stock', 'max_stock', 'tax_rate'];

    public function __construct(
        private readonly SpreadsheetReader $reader,
        private readonly StockMutationService $mutations,
        private readonly AuditLogService $audit,
    ) {}

    public static function exportRow(Product $p): array
    {
        return [
            $p->barcode, $p->sku, $p->title, $p->category?->name, (int) $p->buy_price, (int) $p->sell_price, $p->is_kantin ? null : (int) $p->stock,
            (int) $p->min_stock, (int) $p->max_stock, $p->tax_type ?? 'exclusive', (float) ($p->tax_rate ?? 11), $p->description, $p->consignor?->name,
            $p->nearest_expiry ? substr((string) $p->nearest_expiry, 0, 10) : null,
        ];
    }

    /** @return array<int, array<string, mixed>> */
    public function parse(string $path): array
    {
        $found = null;
        $sheet = $this->reader->read($path, ['produk'], function (array $rows) use (&$found) {
            return ($found = SpreadsheetReader::locateHeader($rows, self::COLUMNS, ['barcode', 'title'])) !== null;
        });
        if ($found === null) {
            throw new RuntimeException('Kolom "Barcode" dan "Nama" tidak ditemukan. Gunakan template atau hasil unduhan dari halaman Produk.');
        }
        [$header, $map] = $found;
        $parsed = [];
        foreach ($sheet['rows'] as $number => $row) {
            if ($number <= $header) {
                continue;
            }
            $data = ['bad' => []];
            foreach (array_keys(self::COLUMNS) as $key) {
                $raw = isset($map[$key]) ? ($row[$map[$key]] ?? null) : null;
                $text = trim((string) (is_scalar($raw) ? $raw : ''));
                if ($text === '') {
                    $data[$key] = null;
                } elseif (in_array($key, self::NUMBERS, true)) {
                    $data[$key] = self::number($raw);
                    if ($data[$key] === null || $data[$key] < 0) {
                        $data['bad'][] = $key;
                        $data[$key] = null;
                    }
                } else {
                    $data[$key] = $text;
                }
            }
            if ($data['barcode'] === null && $data['title'] === null && $data['sku'] === null) {
                continue;
            }
            $parsed[$number] = $data;
        }

        return $parsed;
    }

    /** 12500, "12.500", "Rp 12.500", "11,5" → angka; teks lain → null. */
    private static function number(mixed $raw): ?float
    {
        if (is_int($raw) || is_float($raw)) {
            return (float) $raw;
        }
        $text = preg_replace('/^rp\.?\s*|\s/i', '', trim((string) $raw));
        if (preg_match('/^-?\d{1,3}(\.\d{3})+(,\d+)?$/', $text)) {
            $text = str_replace('.', '', $text);
        }
        $text = str_replace(',', '.', $text);

        return is_numeric($text) ? (float) $text : null;
    }

    /** @return array<int, array<string, mixed>> */
    public function classify(array $parsed): array
    {
        $existing = Product::with('category:id,name')->get();
        $byBarcode = $existing->keyBy(fn ($p) => (string) $p->barcode);
        $bySku = $existing->keyBy(fn ($p) => (string) $p->sku);
        $categories = Category::pluck('name')->map(fn ($n) => mb_strtolower(trim($n)))->flip();
        $count = array_count_values(array_filter(array_column($parsed, 'barcode')));

        $result = [];
        foreach ($parsed as $number => $row) {
            $match = $byBarcode->get((string) $row['barcode']) ?? ($row['sku'] !== null ? $bySku->get((string) $row['sku']) : null);
            $warnings = array_map(fn ($key) => (self::FIELD_LABELS[$key] ?? 'Stok').' bukan angka yang benar — diabaikan', $row['bad']);
            $status = 'new';
            $diff = [];
            $blocked = false;

            if ($row['barcode'] !== null && $count[$row['barcode']] > 1) {
                $warnings[] = 'Barcode ini muncul lebih dari sekali di file';
                $status = 'suspect';
            }
            if ($row['category'] !== null && ! isset($categories[mb_strtolower($row['category'])])) {
                $warnings[] = 'Kategori "'.$row['category'].'" belum ada — akan dibuat';
            }

            if ($match) {
                $diff = $this->diff($match, $row);
                $skuOwner = $row['sku'] !== null ? $bySku->get((string) $row['sku']) : null;
                if ($skuOwner && $skuOwner->id !== $match->id) {
                    $warnings[] = 'SKU dipakai barang lain: "'.$skuOwner->title.'"';
                    $blocked = true;
                }
                if ($row['stock'] !== null && ! $match->is_kantin && (int) $row['stock'] !== (int) $match->stock) {
                    $warnings[] = "Stok di file {$row['stock']}, di aplikasi {$match->stock} — stok tidak diubah di sini, koreksi lewat Stock Opname";
                }
                $status = $status === 'suspect' || $blocked ? 'suspect' : ($diff === [] ? 'same' : 'changed');
                $zeroed = array_filter(['buy_price', 'sell_price'], fn ($f) => $row[$f] !== null && (int) $row[$f] === 0 && (int) $match->{$f} > 0);
                if ($zeroed !== []) {
                    $warnings[] = 'Harga di file 0 padahal di aplikasi sudah terisi';
                    $status = 'suspect';
                }
            } else {
                $missing = array_keys(array_filter(['Barcode' => $row['barcode'], 'Nama' => $row['title'], 'Harga jual' => $row['sell_price']], fn ($v) => $v === null));
                if ($missing !== []) {
                    $warnings[] = 'Belum diisi: '.implode(', ', $missing).' — tidak bisa ditambahkan';
                    $blocked = true;
                    $status = 'suspect';
                }
            }

            unset($row['bad']);
            $result[$number] = [
                'row' => $number, 'data' => $row, 'status' => $status, 'diff' => $diff, 'warnings' => $warnings, 'blocked' => $blocked, 'exact' => $match !== null,
                'candidates' => $match ? [['id' => $match->id, 'name' => $match->title, 'nip' => $match->barcode, 'reason' => 'barang di aplikasi']] : [],
                'default_action' => match ($status) {
                    'new' => 'create', 'changed' => 'update', default => 'skip',
                },
            ];
        }

        return $result;
    }

    /** @return array{created: int, updated: int, skipped: int} */
    public function commit(array $classified, array $actions, ?Warehouse $warehouse, ?int $userId): array
    {
        $summary = ['created' => 0, 'updated' => 0, 'skipped' => 0];
        DB::transaction(function () use ($classified, $actions, $warehouse, $userId, &$summary) {
            foreach ($classified as $number => $item) {
                $action = (string) ($actions[$number] ?? $item['default_action']);
                $row = $item['data'];
                if ($action === 'skip' || $item['blocked']) {
                    $summary['skipped']++;
                } elseif (str_starts_with($action, 'update') && ($product = Product::find($item['candidates'][0]['id'] ?? null))) {
                    $this->update($product, $row);
                    $summary['updated']++;
                } elseif ($action === 'create' && $item['candidates'] === [] && ! Product::where('barcode', $row['barcode'])->exists()) {
                    $this->create($row, $warehouse, $userId);
                    $summary['created']++;
                } else {
                    $summary['skipped']++;
                }
            }
        });

        return $summary;
    }

    private function diff(Product $product, array $row): array
    {
        $diff = [];
        foreach (array_keys(self::FIELD_LABELS) as $field) {
            $new = $row[$field];
            if ($new === null) {
                continue; // sel kosong tidak menghapus data
            }
            $old = $field === 'category' ? $product->category?->name : $product->{$field};
            $same = in_array($field, self::NUMBERS, true)
                ? abs((float) $old - (float) $new) < 0.005
                : ($field === 'category' ? mb_strtolower(trim((string) $old)) === mb_strtolower((string) $new) : trim((string) $old) === (string) $new);
            if (! $same) {
                $diff[$field] = ['old' => $old, 'new' => $new];
            }
        }

        return $diff;
    }

    private function update(Product $product, array $row): void
    {
        $diff = $this->diff($product, $row);
        $attributes = [];
        foreach ($diff as $field => $change) {
            if ($field === 'category') {
                $attributes['category_id'] = $this->categoryId($change['new']);
            } else {
                $attributes[$field] = $change['new'];
            }
        }
        if ($attributes === []) {
            return;
        }
        $product->update($attributes);
        // Harga satuan dasar (mis. PCS) ikut harga barang; satuan lain (dus, pak) tidak diubah.
        $prices = array_intersect_key($attributes, ['buy_price' => 1, 'sell_price' => 1]);
        if ($prices !== []) {
            $product->units()->wherePivot('is_base', true)->get()->each(fn ($unit) => $product->units()->updateExistingPivot($unit->id, $prices));
        }
        $this->audit->log(event: 'product.updated', module: 'products', auditable: $product, description: 'Produk diperbarui dari unggahan Excel.',
            before: array_map(fn ($d) => $d['old'], $diff), after: array_map(fn ($d) => $d['new'], $diff));
    }

    private function create(array $row, ?Warehouse $warehouse, ?int $userId): void
    {
        $product = Product::create([
            'barcode' => $row['barcode'], 'sku' => $row['sku'] ?? $row['barcode'], 'title' => $row['title'], 'description' => $row['description'] ?? '',
            'category_id' => $this->categoryId($row['category'] ?? 'Umum'), 'buy_price' => (int) $row['buy_price'], 'sell_price' => (int) $row['sell_price'],
            'stock' => (int) $row['stock'], 'min_stock' => (int) $row['min_stock'], 'max_stock' => (int) $row['max_stock'],
            'tax_type' => $row['tax_type'] === 'inclusive' ? 'inclusive' : 'exclusive', 'tax_rate' => $row['tax_rate'] ?? 11,
        ]);
        $base = Unit::where('code', 'PCS')->first();
        if ($base) {
            $product->units()->attach($base->id, ['is_base' => true, 'conversion_factor' => 1, 'buy_price' => $product->buy_price, 'sell_price' => $product->sell_price]);
        }
        if ($warehouse) {
            ProductWarehouse::updateOrCreate(['product_id' => $product->id, 'warehouse_id' => $warehouse->id], ['stock' => (int) $row['stock']]);
        }
        $this->mutations->recordInitialStock($product, $userId, $warehouse?->id);
        $this->audit->log(event: 'product.created', module: 'products', auditable: $product, description: 'Produk dibuat dari unggahan Excel.', after: $row);
    }

    private function categoryId(string $name): int
    {
        return Category::whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->value('id')
            ?? Category::create(['name' => $name, 'description' => '', 'image' => 'default.png'])->id;
    }
}
