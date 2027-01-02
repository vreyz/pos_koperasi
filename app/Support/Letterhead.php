<?php

namespace App\Support;

use App\Models\Outlet;
use App\Models\Setting;
use Illuminate\Support\Facades\Storage;
use Maatwebsite\Excel\Events\BeforeWriting;
use Maatwebsite\Excel\Writer;

/**
 * Kop surat semua dokumen resmi: nama, alamat, dan kontak dari Profil Toko, ditambah logo.
 * Logo kop ada di storage/app/public/kop, urut nama berkas: pertama di kiri, kedua di kanan; bila kosong dipakai logo Profil Toko.
 */
class Letterhead
{
    private const DIR = 'kop';

    /** @return array{name: string, address: string, contact: string, logos: array<int, string>} */
    public static function data(?Outlet $outlet = null): array
    {
        $get = fn (string $key) => trim((string) Setting::getForOutlet($key, $outlet, ''));

        return [
            'name' => $get('store_name') ?: 'Koperasi',
            'address' => $get('store_address'),
            'contact' => implode(' · ', array_filter([
                $get('store_phone') !== '' ? 'Telp. '.$get('store_phone') : '',
                $get('store_email'),
                $get('store_website'),
            ])),
            'logos' => array_map(fn (string $file) => '/storage/'.$file, self::files($outlet)),
        ];
    }

    /** Logo ditanam langsung di dokumen, untuk PDF. @return array<int, string> */
    public static function embeddedLogos(?Outlet $outlet = null): array
    {
        $disk = Storage::disk('public');

        return array_map(fn (string $file) => 'data:'.($disk->mimeType($file) ?: 'image/png').';base64,'.base64_encode((string) $disk->get($file)), self::files($outlet));
    }

    /** Nama koperasi di kepala halaman cetak semua unduhan Excel; isi sel tidak berubah, jadi tetap bisa diunggah lagi. */
    public static function printOnExcel(): void
    {
        static $registered = false;
        if ($registered) {
            return;
        }
        $registered = true;
        Writer::listen(BeforeWriting::class, function (BeforeWriting $event) {
            $name = str_replace('&', '&&', mb_strtoupper(self::data()['name']));
            foreach ($event->writer->getDelegate()->getAllSheets() as $sheet) {
                $sheet->getHeaderFooter()->setOddHeader('&C&B'.$name)->setOddFooter('&L&A&RHalaman &P dari &N');
            }
        });
    }

    /** @return array<int, string> */
    private static function files(?Outlet $outlet): array
    {
        $disk = Storage::disk('public');
        $files = array_values(array_filter($disk->files(self::DIR), fn (string $file) => preg_match('/\.(png|jpe?g|webp)$/i', $file)));
        sort($files);
        if ($files !== []) {
            return $files;
        }
        $logo = preg_replace('#^/?storage/#', '', (string) Setting::getForOutlet('store_logo', $outlet, ''));

        return $logo !== '' && ! str_starts_with($logo, 'http') && $disk->exists($logo) ? [$logo] : [];
    }
}
