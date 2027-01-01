<?php

namespace App\Console\Commands;

use App\Models\Warehouse;
use App\Services\Inventory\KantinProductService;
use App\Services\Inventory\OpnameAnchorService;
use Illuminate\Console\Command;

/** Tandai barang milik kantin dan hitung ulang penjualan lamanya (tanpa --apply hanya pratinjau). */
class KantinMarkProductsCommand extends Command
{
    protected $signature = 'kantin:mark-products {sku* : Kode item}
        {--undo : Kembalikan menjadi barang toko}
        {--opname= : Untuk --undo: laporan Item Opname iPos (.xlsx) yang jadi patokan stok}
        {--warehouse= : Untuk --undo: ID gudang (bawaan: gudang pertama)}
        {--apply : Simpan (tanpa ini hanya pratinjau)}';

    protected $description = 'Jadikan barang kantin: tanpa hitungan stok, penjualan dibagi hasil dengan penjaga kantin';

    public function handle(KantinProductService $service, OpnameAnchorService $anchor): int
    {
        $apply = (bool) $this->option('apply');
        $skus = array_map('strval', $this->argument('sku'));
        $opname = $this->option('opname') ? $anchor->read($this->option('opname')) : null;
        if ($opname && ! $opname['date']) {
            $this->error('Tanggal opname tidak terbaca dari judul kolom Fisik.');

            return self::FAILURE;
        }
        $stats = $this->option('undo')
            ? $service->unmark($skus, (int) ($this->option('warehouse') ?: Warehouse::orderBy('sort_order')->orderBy('id')->value('id')), $opname, $apply)
            : $service->mark($skus, $apply);
        foreach ($stats as $k => $v) {
            $this->line(str_pad($k, 20).number_format($v, 0, ',', '.'));
        }
        $apply ? $this->info('Tersimpan.') : $this->info('Pratinjau saja. Tambahkan --apply untuk menyimpan.');

        return self::SUCCESS;
    }
}
