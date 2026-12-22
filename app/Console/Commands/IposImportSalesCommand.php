<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Models\Warehouse;
use App\Services\Inventory\IposSalesImportService;
use Illuminate\Console\Command;

/** Penjualan kasir iPos (KSR) dari dump database iPos menjadi transaksi kasir (tanpa --apply hanya pratinjau). */
class IposImportSalesCommand extends Command
{
    protected $signature = 'ipos:import-sales {dump : Dump database iPos (.sql, format COPY)}
        {--year=2026 : Tahun penjualan}
        {--warehouse= : ID gudang (bawaan: gudang pertama)}
        {--user= : ID pengguna kasir pencatat (bawaan: pengguna pertama)}
        {--apply : Simpan (tanpa ini hanya pratinjau)}';

    protected $description = 'Impor penjualan kasir iPos ke transaksi kasir + stok keluar; penerimaan barang iPos ikut menambah stok';

    public function handle(IposSalesImportService $service): int
    {
        $data = $service->load($this->argument('dump'), (int) $this->option('year'));
        $sales = collect($data['sales']);
        $parts = $sales->map(fn ($s) => IposSalesImportService::split($s));
        $rp = fn ($v) => 'Rp '.number_format((int) $v, 0, ',', '.');
        $this->line('Transaksi KSR   : '.$sales->count().' ('.($sales->first()['at'] ?? '-').' s.d. '.($sales->last()['at'] ?? '-').')');
        $this->line('Total penjualan : '.$rp($sales->sum('total')).' dari '.$sales->sum(fn ($s) => count($s['lines'])).' baris barang');
        foreach (['cash' => 'Tunai', 'credit' => 'Kredit (piutang)', 'debit' => 'QRIS/transfer', 'voucher' => 'Voucher SHU', 'card' => 'Kartu'] as $k => $label) {
            $this->line(str_pad($label, 16).': '.$rp($parts->sum($k)));
        }
        if ($data['skipped_types']) {
            $this->line('Dilewati (bukan KSR): '.json_encode($data['skipped_types']));
        }
        if (! $this->option('apply')) {
            $this->info('Pratinjau saja. Tambahkan --apply untuk menyimpan.');

            return self::SUCCESS;
        }
        $warehouseId = (int) ($this->option('warehouse') ?: Warehouse::orderBy('sort_order')->orderBy('id')->value('id'));
        $userId = (int) ($this->option('user') ?: User::orderBy('id')->value('id'));
        $stats = $service->apply($data, $warehouseId, $userId);
        foreach ($stats as $k => $v) {
            $this->line(str_pad($k, 22).$v);
        }

        return self::SUCCESS;
    }
}
