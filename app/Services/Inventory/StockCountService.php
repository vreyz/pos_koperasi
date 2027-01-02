<?php

namespace App\Services\Inventory;

use App\Models\Product;
use App\Models\StockMutation;
use App\Models\StockOpname;
use App\Services\Cooperative\SpreadsheetReader;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Lembar hitung stock opname: stok tercatat pada akhir tanggal yang dipilih, diisi hasil hitung fisik di Excel,
 * lalu diunggah. Selisih = fisik − stok tercatat pada tanggal itu, jadi penjualan sesudahnya tidak ikut terhitung.
 */
class StockCountService
{
    public const HEADINGS = ['Barcode', 'SKU', 'Nama Barang', 'Kategori', 'Stok Tercatat', 'Stok Fisik', 'Selisih', 'Penjelasan Selisih', 'Stok Per'];

    private const COLUMNS = [
        'barcode' => ['barcode'],
        'sku' => ['sku', 'kode item'],
        'title' => ['nama barang', 'nama'],
        'physical' => ['stok fisik', 'fisik'],
        'at' => ['stok per'],
        'reason' => ['penjelasan selisih', 'penjelasan', 'alasan'],
    ];

    public function __construct(private readonly SpreadsheetReader $reader) {}

    /**
     * Stok pada satu saat = stok sekarang dikurangi semua mutasi sesudahnya.
     *
     * @return Collection<int, int> product_id => qty
     */
    public function stockAt(Carbon $at, int $warehouseId, ?array $productIds = null): Collection
    {
        $after = StockMutation::query()
            ->where('warehouse_id', $warehouseId)
            ->where('created_at', '>', $at)
            ->when($productIds !== null, fn ($q) => $q->whereIn('product_id', $productIds))
            ->get(['product_id', 'stock_before', 'stock_after'])
            ->groupBy('product_id')
            ->map(fn ($rows) => $rows->sum(fn ($m) => (int) $m->stock_after - (int) $m->stock_before));

        return DB::table('product_warehouse')->where('warehouse_id', $warehouseId)
            ->when($productIds !== null, fn ($q) => $q->whereIn('product_id', $productIds))
            ->pluck('stock', 'product_id')
            ->map(fn ($stock, $id) => (int) $stock - (int) ($after[$id] ?? 0));
    }

    /** Tanggal lampau = akhir hari itu; hari ini = saat ini, karena kasir masih bisa berjualan sesudahnya. */
    public static function moment(string $date): Carbon
    {
        $day = Carbon::parse($date);

        return $day->isToday() ? now()->startOfSecond() : $day->endOfDay()->startOfSecond();
    }

    /** Barang yang dihitung di opname: bukan barang kantin dan bukan paket. */
    public function products(array $filters = []): Collection
    {
        return Product::with('category:id,name')
            ->where('is_kantin', false)->where('is_composite', false)
            ->when($filters['search'] ?? null, fn ($q, $s) => $q->where(fn ($w) => $w->where('title', 'like', "%{$s}%")->orWhere('barcode', 'like', "%{$s}%")->orWhere('sku', 'like', "%{$s}%")))
            ->when($filters['category_id'] ?? null, fn ($q, $id) => $q->where('category_id', $id))
            ->orderBy('title')->get();
    }

    /**
     * Saat stok dicatat ikut dibaca dari kolom "Stok Per" di lembar hitung, jadi tanggalnya tidak bisa tertukar.
     *
     * @return array{at: Carbon, rows: array<int, array<string, mixed>>} satu baris per barang yang stok fisiknya diisi
     */
    public function read(string $path, int $warehouseId): array
    {
        $found = null;
        $sheet = $this->reader->read($path, [], function (array $rows) use (&$found) {
            return ($found = SpreadsheetReader::locateHeader($rows, self::COLUMNS, ['barcode', 'physical'])) !== null;
        });
        if ($found === null) {
            throw new RuntimeException('Kolom "Barcode" dan "Stok Fisik" tidak ditemukan. Gunakan lembar hitung yang diunduh dari halaman ini.');
        }
        [$header, $map] = $found;
        $products = $this->products();
        $byBarcode = $products->keyBy(fn ($p) => (string) $p->barcode);
        $bySku = $products->keyBy(fn ($p) => (string) $p->sku);
        $at = $this->sheetMoment($sheet['rows'], $header, $map);
        $stock = $this->stockAt($at, $warehouseId);

        $rows = [];
        $seen = [];
        foreach ($sheet['rows'] as $number => $row) {
            if ($number <= $header) {
                continue;
            }
            $cell = fn (string $key) => isset($map[$key]) ? trim((string) (is_scalar($row[$map[$key]] ?? null) ? $row[$map[$key]] : '')) : '';
            $physical = $cell('physical');
            if ($physical === '' || ($cell('barcode') === '' && $cell('sku') === '')) {
                continue; // belum dihitung
            }
            $product = $byBarcode->get($cell('barcode')) ?? $bySku->get($cell('sku'));
            $error = match (true) {
                ! $product => 'Barang tidak ditemukan di aplikasi',
                ! preg_match('/^\d+(\.0+)?$/', $physical) => 'Stok fisik harus angka bulat, 0 atau lebih',
                isset($seen[$product->id]) => 'Barang ini sudah ada di baris '.$seen[$product->id],
                default => null,
            };
            $system = $product ? (int) ($stock[$product->id] ?? 0) : null;
            if ($product && ! $error) {
                $seen[$product->id] = $number;
            }
            $rows[] = [
                'row' => $number, 'product_id' => $product?->id, 'barcode' => $cell('barcode') ?: $cell('sku'), 'title' => $product?->title ?? $cell('title'),
                'system' => $system, 'physical' => $error ? $physical : (int) $physical,
                'difference' => $error ? null : (int) $physical - $system,
                'reason' => mb_substr($cell('reason'), 0, 255), 'error' => $error,
            ];
        }

        return ['at' => $at, 'rows' => $rows];
    }

    private function sheetMoment(array $rows, int $header, array $map): Carbon
    {
        $moments = [];
        foreach ($rows as $number => $row) {
            $value = isset($map['at']) && $number > $header ? ($row[$map['at']] ?? null) : null;
            if ($value instanceof \DateTimeInterface) {
                $moments[$value->format('Y-m-d H:i:s')] = true;
            } elseif (is_string($value) && trim($value) !== '') {
                $moments[trim($value)] = true;
            }
        }
        if (count($moments) !== 1 || ! Carbon::canBeCreatedFromFormat((string) array_key_first($moments), 'Y-m-d H:i:s')) {
            throw new RuntimeException('Kolom "Stok Per" kosong atau isinya berbeda-beda. Jangan ubah kolom itu; unduh ulang lembar hitungnya bila perlu.');
        }
        $at = Carbon::createFromFormat('Y-m-d H:i:s', (string) array_key_first($moments), config('app.timezone'));
        if ($at->isFuture()) {
            throw new RuntimeException('Kolom "Stok Per" berisi tanggal yang belum lewat.');
        }

        return $at;
    }

    /** Draf untuk lembar hitung & gudang yang sama dipakai lagi: unggahan berikutnya mengganti atau menambah isinya. */
    public function draftFor(Carbon $at, int $warehouseId): ?StockOpname
    {
        return StockOpname::where('status', 'draft')->where('warehouse_id', $warehouseId)->where('count_at', $at)->latest('id')->first();
    }

    /**
     * Stok tercatat bisa berubah bila ada transaksi yang baru dimasukkan untuk tanggal sebelum opname.
     *
     * @return int jumlah barang yang selisihnya berubah
     */
    public function refresh(StockOpname $opname): int
    {
        if (! $opname->count_at || ! $opname->warehouse_id) {
            return 0;
        }
        $items = $opname->items()->get();
        $stock = $this->stockAt($opname->count_at, $opname->warehouse_id, $items->pluck('product_id')->all());
        $changed = 0;
        foreach ($items as $item) {
            $system = (int) ($stock[$item->product_id] ?? 0);
            if ($system !== (int) $item->system_stock) {
                $difference = $item->physical_stock === null ? null : (int) $item->physical_stock - $system;
                $item->update(['system_stock' => $system, 'difference' => $difference, 'adjustment_reason' => $difference === 0 ? null : $item->adjustment_reason]);
                $changed++;
            }
        }

        return $changed;
    }

    /** Catat koreksi pada tanggal hitung dan geser angka stok di kartu mutasi sesudahnya. */
    public function adjust(StockOpname $opname, Product $product, int $difference, int $physical, ?string $reason, ?int $userId): void
    {
        $at = $opname->count_at;
        StockMutation::where('product_id', $product->id)->where('warehouse_id', $opname->warehouse_id)->where('created_at', '>', $at)
            ->update(['stock_before' => DB::raw("stock_before + ({$difference})"), 'stock_after' => DB::raw("stock_after + ({$difference})")]);
        (new StockMutation)->forceFill([
            'product_id' => $product->id, 'warehouse_id' => $opname->warehouse_id, 'reference_type' => 'stock_opname', 'reference_id' => $opname->id,
            'mutation_type' => $difference > 0 ? 'in' : 'out', 'qty' => abs($difference), 'stock_before' => $physical - $difference, 'stock_after' => $physical,
            'notes' => $reason ?: 'Koreksi stock opname.', 'created_by' => $userId, 'created_at' => $at, 'updated_at' => now(),
        ])->save();
    }
}
