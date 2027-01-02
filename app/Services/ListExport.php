<?php

namespace App\Services;

use App\Exports\ArrayExport;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;

/**
 * Unduhan Excel untuk halaman daftar. Isinya diambil dari data halaman itu sendiri (lihat ExportsList),
 * jadi saringan dan hak aksesnya selalu sama dengan yang tampil di layar.
 */
class ListExport
{
    private const LABELS = [
        'paid' => 'Lunas', 'unpaid' => 'Belum lunas', 'partial' => 'Dibayar sebagian', 'overdue' => 'Lewat jatuh tempo', 'pending' => 'Menunggu',
        'draft' => 'Draf', 'finalized' => 'Final', 'completed' => 'Selesai', 'cancelled' => 'Batal', 'open' => 'Buka', 'closed' => 'Tutup', 'force_closed' => 'Ditutup paksa',
        'in' => 'Masuk', 'out' => 'Keluar', 'adjustment' => 'Koreksi',
        'cash' => 'Tunai', 'qris_manual' => 'QRIS', 'pay_later' => 'Bayar nanti', 'potong_gaji' => 'Potong gaji', 'bank_transfer' => 'Transfer bank', 'split' => 'Campuran', 'shu' => 'Tukar SHU',
        'refund_cash' => 'Uang kembali', 'store_credit' => 'Saldo kredit',
    ];

    /**
     * rute => [nama berkas, kunci data halaman, [judul kolom => 'kunci' atau 'kunci:jenis']]
     * jenis: text (kode/nomor), date, time (tanggal + jam), label (istilah), yn (Ya/Tidak).
     */
    private const LISTS = [
        'transactions.history' => ['riwayat-transaksi', 'transactions', ['Invoice' => 'invoice:text', 'Waktu' => 'created_at:time', 'Kasir' => 'cashier.name', 'Pelanggan' => 'customer.name',
            'Gudang' => 'warehouse.name', 'Jumlah Barang' => 'total_items', 'Diskon' => 'discount', 'Total' => 'grand_total', 'Laba' => 'total_profit', 'Cara Bayar' => 'payment_method:label', 'Status' => 'payment_status:label']],
        'reports.sales.index' => ['laporan-penjualan', 'transactions', ['Invoice' => 'invoice:text', 'Waktu' => 'created_at:time', 'Kasir' => 'cashier.name', 'Pelanggan' => 'customer.name',
            'Gudang' => 'warehouse.name', 'Jumlah Barang' => 'total_items', 'Diskon' => 'discount', 'Total' => 'grand_total', 'Laba' => 'total_profit', 'Cara Bayar' => 'payment_method:label', 'Status' => 'payment_status:label']],
        'reports.profits.index' => ['laporan-laba', 'transactions', ['Invoice' => 'invoice:text', 'Waktu' => 'created_at:time', 'Kasir' => 'cashier.name', 'Pelanggan' => 'customer.name',
            'Gudang' => 'warehouse.name', 'Jumlah Barang' => 'total_items', 'Total' => 'grand_total', 'Laba' => 'total_profit']],
        'sales-returns.index' => ['retur-penjualan', 'salesReturns', ['Kode' => 'code:text', 'Waktu' => 'created_at:time', 'Invoice' => 'transaction.invoice:text', 'Pelanggan' => 'customer.name', 'Kasir' => 'cashier.name',
            'Jenis' => 'return_type:label', 'Jumlah Jenis Barang' => 'items_count', 'Nilai Retur' => 'total_return_amount', 'Uang Kembali' => 'refund_amount', 'Jadi Saldo' => 'credited_amount', 'Status' => 'status:label', 'Catatan' => 'notes']],
        'receivables.index' => ['piutang', 'receivables', ['Invoice' => 'invoice:text', 'Tanggal' => 'created_at:date', 'Pelanggan' => 'customer.name', 'Sumber' => 'source:label', 'Total' => 'total', 'Dibayar' => 'paid',
            'Sisa' => '@remaining', 'Jatuh Tempo' => 'due_date:date', 'Status' => 'status:label', 'Catatan' => 'note']],
        'payables.index' => ['hutang', 'payables', ['No Dokumen' => 'document_number:text', 'Tanggal' => 'created_at:date', 'Supplier' => 'supplier.name', 'Total' => 'total', 'Dibayar' => 'paid',
            'Sisa' => '@remaining', 'Jatuh Tempo' => 'due_date:date', 'Status' => 'status:label', 'Catatan' => 'note']],
        'categories.index' => ['kategori', 'categories', ['Nama' => 'name', 'Keterangan' => 'description']],
        'stock-opnames.index' => ['daftar-stock-opname', 'stockOpnames', ['Kode' => 'code:text', 'Dibuat' => 'created_at:time', 'Stok Per' => 'count_at:time', 'Gudang' => 'warehouse.name', 'Jumlah Barang' => 'items_count',
            'Status' => 'status:label', 'Dibuat Oleh' => 'creator.name', 'Difinalkan' => 'finalized_at:time', 'Oleh' => 'finalizer.name', 'Catatan' => 'notes']],
        'stock-opnames.show' => ['hasil-stock-opname', 'stockOpname.items', ['Barcode' => 'product.barcode:text', 'SKU' => 'product.sku:text', 'Nama Barang' => 'product.title', 'Kategori' => 'product.category.name',
            'Stok Tercatat' => 'system_stock', 'Stok Fisik' => 'physical_stock', 'Selisih' => 'difference', 'Penjelasan Selisih' => 'adjustment_reason']],
        'stock-mutations.index' => ['mutasi-stok', 'stockMutations', ['Waktu' => 'created_at:time', 'Barcode' => 'product.barcode:text', 'SKU' => 'product.sku:text', 'Barang' => 'product.title', 'Gudang' => 'warehouse.name',
            'Jenis' => 'mutation_type:label', 'Jumlah' => 'qty', 'Stok Sebelum' => 'stock_before', 'Stok Sesudah' => 'stock_after', 'Catatan' => 'notes', 'Oleh' => 'creator.name']],
        'stock-transfers.index' => ['transfer-stok', 'transfers', ['No Dokumen' => 'document_number:text', 'Tanggal' => 'created_at:time', 'Dari' => 'source_warehouse.name', 'Ke' => 'destination_warehouse.name',
            'Jumlah Barang' => 'items_count', 'Status' => 'status:label', 'Oleh' => 'creator.name', 'Catatan' => 'notes']],
        'purchase-orders.index' => ['pesanan-pembelian', 'orders', ['No Dokumen' => 'document_number:text', 'Tanggal' => 'created_at:date', 'Supplier' => 'supplier.name', 'Jumlah Barang' => 'items_count',
            'Status' => 'status:label', 'Oleh' => 'creator.name', 'Catatan' => 'notes']],
        'goods-receivings.index' => ['penerimaan-barang', 'receivings', ['No Dokumen' => 'document_number:text', 'Diterima' => 'received_at:time', 'No Pesanan' => 'purchase_order.document_number:text', 'Supplier' => 'supplier.name',
            'Penerima' => 'receiver.name', 'Catatan' => 'notes']],
        'supplier-returns.index' => ['retur-supplier', 'returns', ['No Dokumen' => 'document_number:text', 'Tanggal' => 'returned_at:date', 'Supplier' => 'supplier.name', 'Jumlah Barang' => 'items_count',
            'Status' => 'status:label', 'Oleh' => 'creator.name', 'Catatan' => 'notes']],
        'cashier-shifts.index' => ['shift-kasir', 'shifts', ['Kasir' => 'user.name', 'Gudang' => 'warehouse.name', 'Dibuka' => 'opened_at:time', 'Ditutup' => 'closed_at:time', 'Status' => 'status:label', 'Modal Awal' => 'opening_cash',
            'Penjualan Tunai' => 'cash_sales_total', 'Penjualan Nontunai' => 'non_cash_sales_total', 'Uang Masuk' => 'cash_in_total', 'Uang Keluar' => 'cash_out_total', 'Retur Tunai' => 'cash_refund_total',
            'Seharusnya' => 'expected_cash', 'Uang Dihitung' => 'actual_cash', 'Selisih' => 'cash_difference', 'GoPay Seharusnya' => 'expected_gopay', 'GoPay Dihitung' => 'actual_gopay', 'Selisih GoPay' => 'gopay_difference',
            'Jumlah Transaksi' => 'transactions_count', 'Catatan' => 'close_notes']],
        'audit-logs.index' => ['catatan-aktivitas', 'auditLogs', ['Waktu' => 'created_at:time', 'Pengguna' => 'user.name', 'Bagian' => 'module', 'Kejadian' => 'event', 'Data' => 'target_label', 'Keterangan' => 'description']],
        'customer-vouchers.index' => ['voucher', 'vouchers', ['Kode' => 'code:text', 'Nama' => 'name', 'Pelanggan' => 'customer.name', 'Jenis Diskon' => 'discount_type', 'Nilai' => 'discount_value', 'Minimal Belanja' => 'minimum_order',
            'Aktif' => 'is_active:yn', 'Terpakai' => 'is_used:yn', 'Mulai' => 'starts_at:date', 'Berakhir' => 'expires_at:date', 'Catatan' => 'notes']],
        'pricing-rules.index' => ['aturan-harga', 'rules', ['Nama' => 'name', 'Jenis' => 'kind', 'Berlaku Untuk' => 'target_type', 'Barang' => 'product.title', 'Kategori' => 'category.name', 'Jenis Diskon' => 'discount_type',
            'Nilai' => 'discount_value', 'Aktif' => 'is_active:yn', 'Mulai' => 'starts_at:date', 'Berakhir' => 'ends_at:date', 'Status' => 'status_label']],
        'customer-segments.index' => ['segmen-pelanggan', 'segments', ['Nama' => 'name', 'Jenis' => 'type', 'Jumlah Pelanggan' => 'memberships_count', 'Aktif' => 'is_active:yn', 'Keterangan' => 'description']],
        'crm-campaigns.index' => ['pesan-pelanggan', 'campaigns', ['Nama' => 'name', 'Jenis' => 'type', 'Status' => 'status', 'Dibuat' => 'created_at:time', 'Jumlah Penerima' => 'logs_count', 'Oleh' => 'creator.name']],
        'crm-reminders.index' => ['pengingat', 'campaigns', ['Nama' => 'name', 'Jenis' => 'type', 'Status' => 'status', 'Dibuat' => 'created_at:time', 'Jumlah Penerima' => 'logs_count']],
        'suppliers.index' => ['supplier', 'suppliers', ['Nama' => 'name', 'Telepon' => 'phone:text', 'Email' => 'email', 'Alamat' => 'address']],
        'settings.units.index' => ['satuan', 'units', ['Kode' => 'code', 'Nama' => 'name', 'Dipakai Barang' => 'products_count']],
        'settings.warehouses.index' => ['gudang', 'warehouses', ['Kode' => 'code:text', 'Nama' => 'name', 'Alamat' => 'address']],
        'price-lists.index' => ['daftar-harga', 'priceLists', ['Nama' => 'name', 'Jumlah Barang' => 'items_count', 'Urutan' => 'priority', 'Aktif' => 'is_active:yn']],
        'users.index' => ['pengguna', 'users', ['Nama' => 'name', 'Email' => 'email', 'Role' => '@roles']],
        'roles.index' => ['role', 'roles', ['Nama' => 'name', 'Hak Akses' => '@permissions']],
        'permissions.index' => ['hak-akses', 'permissions', ['Nama' => 'name']],
        'accounting.ledger' => ['buku-besar', 'ledger.rows', ['Tanggal' => 'date:text', 'No Jurnal' => 'number:text', 'Uraian' => 'description', 'Catatan' => 'memo', 'Nama' => 'customer', 'Debit' => 'debit', 'Kredit' => 'credit', 'Saldo' => 'balance']],
        'accounting.accounts' => ['daftar-akun', 'accounts', ['Kode' => 'code:text', 'Nama' => 'name', 'Kelompok' => 'group', 'Saldo Normal' => 'normal_balance', 'Pos Laporan' => 'report_line', 'Jumlah Catatan' => 'lines_count', 'Aktif' => 'is_active:yn']],
        'accounting.journals' => ['jurnal', 'entries', ['Tanggal' => 'date:text', 'No Jurnal' => 'number:text', 'Divisi' => 'division', 'Uraian' => 'description', 'Kode Akun' => 'line.code:text', 'Nama Akun' => 'line.name',
            'Nama' => 'line.customer', 'Memo' => 'line.memo', 'Debit' => 'line.debit', 'Kredit' => 'line.credit', 'Dibalik Oleh' => 'reversed_by:text', 'Pembalik Dari' => 'reversal_of:text']],
    ];

    public static function supports(?string $route): bool
    {
        return isset(self::LISTS[$route]);
    }

    /** @return array{0: string, 1: ArrayExport} nama berkas dan isinya */
    public static function build(string $route, array $props): array
    {
        [$file, $key, $columns] = self::LISTS[$route];
        $data = Arr::get($props, $key) ?? [];
        $rows = array_is_list($data) ? $data : ($data['data'] ?? array_values($data));
        if ($route === 'accounting.journals') {
            $rows = self::journalLines($rows);
        }

        $formats = [];
        $specs = [];
        foreach (array_values($columns) as $i => $spec) {
            [$path, $type] = array_pad(explode(':', $spec, 2), 2, null);
            $specs[] = [$path, $type];
            if ($type === 'text') {
                $formats[Coordinate::stringFromColumnIndex($i + 1)] = '@';
            }
        }
        $out = array_map(fn ($row) => array_map(fn ($spec) => self::value($row, ...$spec), $specs), $rows);

        return [$file.'-'.now()->format('Ymd-Hi').'.xlsx', new ArrayExport(array_keys($columns), $out, $formats)];
    }

    private static function value(array $row, string $path, ?string $type): mixed
    {
        $value = match ($path) {
            '@remaining' => max(0, (float) ($row['total'] ?? 0) - (float) ($row['paid'] ?? 0)),
            '@roles' => implode(', ', array_column($row['roles'] ?? [], 'name')),
            '@permissions' => implode(', ', array_column($row['permissions'] ?? [], 'name')),
            default => Arr::get($row, $path),
        };
        if ($value === null || $value === '') {
            return null;
        }

        return match ($type) {
            'date' => Carbon::parse($value)->timezone(config('app.timezone'))->format('Y-m-d'),
            'time' => Carbon::parse($value)->timezone(config('app.timezone'))->format('Y-m-d H:i'),
            'label' => self::LABELS[$value] ?? $value,
            'yn' => $value ? 'Ya' : 'Tidak',
            'text' => $value,
            default => is_string($value) && preg_match('/^-?\d{1,12}\.\d+$/', $value) ? (float) $value : (is_array($value) ? implode(', ', Arr::flatten($value)) : $value),
        };
    }

    /** Satu baris per akun; akun dengan rincian per orang dipecah per orang. */
    private static function journalLines(array $entries): array
    {
        $rows = [];
        foreach ($entries as $entry) {
            foreach ($entry['lines'] ?? [] as $line) {
                foreach (($line['detail'] ?? null) ?: [[]] as $detail) {
                    $rows[] = ['line' => $detail + $line] + $entry;
                }
            }
        }

        return $rows;
    }
}
