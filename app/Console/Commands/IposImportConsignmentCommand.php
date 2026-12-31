<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Models\Warehouse;
use App\Services\Inventory\IposConsignmentImportService;
use App\Services\Inventory\OpnameAnchorService;
use Illuminate\Console\Command;

/** Barang titipan iPos (KI/RKI/BHKI) menjadi data Konsinyasi (tanpa --apply hanya pratinjau). */
class IposImportConsignmentCommand extends Command
{
    protected $signature = 'ipos:import-consignment {dump : Dump database iPos (.sql, format COPY)}
        {--opname= : Laporan Item Opname iPos (.xlsx) yang jadi patokan stok}
        {--owner=* : KODEITEM:ID_PENITIP untuk barang titipan yang tidak punya dokumen titip}
        {--year=2026 : Tahun dokumen}
        {--warehouse= : ID gudang (bawaan: gudang pertama)}
        {--apply : Simpan (tanpa ini hanya pratinjau)}';

    protected $description = 'Impor titip masuk, retur titipan, dan pembayaran penitip dari iPos; barangnya ditandai titipan';

    public function handle(IposConsignmentImportService $service, OpnameAnchorService $anchor): int
    {
        $owners = [];
        foreach ($this->option('owner') as $o) {
            if (! preg_match('/^(.+):(\d+)$/', $o, $m)) {
                $this->error("--owner harus KODEITEM:ID_PENITIP, bukan \"{$o}\".");

                return self::FAILURE;
            }
            $owners[$m[1]] = (int) $m[2];
        }
        $opname = $this->option('opname') ? $anchor->read($this->option('opname')) : null;
        if ($opname && ! $opname['date']) {
            $this->error('Tanggal opname tidak terbaca dari judul kolom Fisik.');

            return self::FAILURE;
        }
        $data = $service->load($this->argument('dump'), (int) $this->option('year'));
        $warehouseId = (int) ($this->option('warehouse') ?: Warehouse::orderBy('sort_order')->orderBy('id')->value('id'));
        $apply = (bool) $this->option('apply');
        $result = $service->run($data, $warehouseId, User::orderBy('id')->value('id'), $owners, $opname, $apply);
        foreach ($result['stats'] as $k => $v) {
            $this->line(str_pad($k, 20).number_format($v, 0, ',', '.'));
        }
        if ($result['unowned']) {
            $this->warn(count($result['unowned']).' barang ditandai konsinyasi di iPos tapi penitipnya tidak tercatat (tidak diubah): '.implode(', ', $result['unowned']));
        }
        $apply ? $this->info('Tersimpan.') : $this->info('Pratinjau saja. Tambahkan --apply untuk menyimpan.');

        return self::SUCCESS;
    }
}
