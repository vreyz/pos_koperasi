<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Models\Warehouse;
use App\Services\Inventory\OpnameAnchorService;
use Illuminate\Console\Command;

/** Jadikan stock opname fisik patokan stok: sebelum tanggal opname dihitung mundur, sesudahnya mutasi biasa. */
class InventoryOpnameAnchorCommand extends Command
{
    protected $signature = 'inventory:opname-anchor {path : Laporan Item Opname iPos (.xlsx)}
        {--date= : Tanggal opname (bawaan: dari judul kolom Fisik)}
        {--opening=2026-01-01 : Tanggal saldo awal yang dihitung mundur}
        {--warehouse= : ID gudang (bawaan: gudang pertama)}
        {--apply : Simpan (tanpa ini hanya pratinjau)}';

    protected $description = 'Stock opname fisik sebagai patokan stok (saldo awal dihitung mundur)';

    public function handle(OpnameAnchorService $service): int
    {
        $data = $service->read($this->argument('path'));
        $date = $this->option('date') ?: $data['date'];
        if (! $date) {
            $this->error('Tanggal opname tidak terbaca; isi --date=YYYY-MM-DD.');

            return self::FAILURE;
        }
        $this->line("Tanggal opname: {$date}; barang: ".count($data['counts']).", qty fisik: ".array_sum($data['counts']).', tidak ada di aplikasi: '.$data['unmatched']);
        $warehouseId = (int) ($this->option('warehouse') ?: Warehouse::orderBy('sort_order')->orderBy('id')->value('id'));
        $apply = (bool) $this->option('apply');
        $stats = $service->anchor($data['counts'], $date, $warehouseId, $apply, User::orderBy('id')->value('id'), $this->option('opening'));
        foreach ($stats as $k => $v) {
            $this->line(str_pad($k, 20).$v);
        }
        $apply ? $this->info('Tersimpan.') : $this->info('Pratinjau saja. Tambahkan --apply untuk menyimpan.');

        return self::SUCCESS;
    }
}
