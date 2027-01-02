<?php

namespace App\Services;

use App\Models\Setting;
use App\Models\Transaction;

/** Isi pesan WhatsApp untuk satu transaksi. */
class TransactionMessage
{
    private const METHODS = [
        'cash' => 'Tunai', 'qris_manual' => 'QRIS', 'pay_later' => 'Bayar nanti', 'potong_gaji' => 'Potong gaji',
        'bank_transfer' => 'Transfer bank', 'split' => 'Campuran', 'shu' => 'Tukar SHU',
    ];

    /** Pesan lewat tautan terbatas panjangnya; sisanya ada di struk lengkap. */
    private const MAX_ITEMS = 40;

    public static function text(Transaction $transaction): string
    {
        $transaction->loadMissing(['details.product:id,title', 'customer:id,name', 'warehouse.outlet', 'receivable']);
        $rp = fn ($n) => 'Rp'.number_format((float) $n, 0, ',', '.');
        $store = Setting::getForOutlet('store_name', $transaction->warehouse?->outlet, config('app.name'));

        $lines = ["*{$store}*", 'No: '.$transaction->invoice, 'Tanggal: '.$transaction->created_at->timezone(config('app.timezone'))->format('d/m/Y H:i')];
        if ($transaction->customer) {
            $lines[] = 'Nama: '.$transaction->customer->name;
        }
        $lines[] = '';
        foreach ($transaction->details->take(self::MAX_ITEMS) as $d) {
            $lines[] = '• '.($d->product?->title ?? 'Barang').' — '.(int) $d->qty.' x '.$rp($d->unit_price).' = '.$rp($d->price);
        }
        if ($transaction->details->count() > self::MAX_ITEMS) {
            $lines[] = '• dan '.($transaction->details->count() - self::MAX_ITEMS).' barang lainnya';
        }
        $lines[] = '';
        if ((int) $transaction->discount > 0) {
            $lines[] = 'Diskon: '.$rp($transaction->discount);
        }
        $lines[] = '*Total: '.$rp($transaction->grand_total).'*';
        $lines[] = 'Pembayaran: '.(self::METHODS[$transaction->payment_method] ?? $transaction->payment_method)
            .($transaction->payment_status === 'paid' ? ' (lunas)' : ' (belum lunas)');
        $lines[] = '';
        $lines[] = 'Struk lengkap: '.route('transactions.public', ['invoice' => $transaction->invoice, 'token' => $transaction->access_token]);
        $lines[] = 'Terima kasih.';

        return implode("\n", $lines);
    }
}
