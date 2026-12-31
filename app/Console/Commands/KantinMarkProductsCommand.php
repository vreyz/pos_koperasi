<?php

namespace App\Console\Commands;

use App\Services\Inventory\KantinProductService;
use Illuminate\Console\Command;

/** Tandai barang milik kantin dan hitung ulang penjualan lamanya (tanpa --apply hanya pratinjau). */
class KantinMarkProductsCommand extends Command
{
    protected $signature = 'kantin:mark-products {sku* : Kode item}
        {--apply : Simpan (tanpa ini hanya pratinjau)}';

    protected $description = 'Jadikan barang kantin: tanpa hitungan stok, penjualan dibagi hasil dengan penjaga kantin';

    public function handle(KantinProductService $service): int
    {
        $apply = (bool) $this->option('apply');
        foreach ($service->mark(array_map('strval', $this->argument('sku')), $apply) as $k => $v) {
            $this->line(str_pad($k, 20).number_format($v, 0, ',', '.'));
        }
        $apply ? $this->info('Tersimpan.') : $this->info('Pratinjau saja. Tambahkan --apply untuk menyimpan.');

        return self::SUCCESS;
    }
}
