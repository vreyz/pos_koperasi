<?php

namespace Tests\Feature\Documents;

use App\Exports\ArrayExport;
use App\Models\Setting;
use App\Models\User;
use App\Support\Letterhead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Maatwebsite\Excel\Excel as Format;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

/** Kop surat: identitas dari Profil Toko, logo dari folder kop, sama di semua dokumen. */
class LetterheadTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Setting::set('store_name', 'Koperasi Uji & Contoh');
        Setting::set('store_address', 'Jalan Contoh 1');
        Setting::set('store_phone', '021-000');
    }

    public function test_identity_comes_from_store_profile_and_logos_from_kop_folder(): void
    {
        $this->assertSame([], Letterhead::data()['logos']);

        Storage::disk('public')->put('store/logo.png', 'x');
        Setting::set('store_logo', 'store/logo.png');
        $this->assertSame(['/storage/store/logo.png'], Letterhead::data()['logos']);

        Storage::disk('public')->put('kop/logo-2.png', 'b');
        Storage::disk('public')->put('kop/logo-1.png', 'a');
        $kop = Letterhead::data();
        $this->assertSame(['/storage/kop/logo-1.png', '/storage/kop/logo-2.png'], $kop['logos']);
        $this->assertSame('Koperasi Uji & Contoh', $kop['name']);
        $this->assertSame('Telp. 021-000', $kop['contact']);
        $this->assertStringEndsWith(base64_encode('a'), Letterhead::embeddedLogos()[0]);
    }

    public function test_every_page_receives_the_letterhead(): void
    {
        $this->actingAs(User::factory()->create(['email_verified_at' => now()]))->get(route('profile.edit'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('storeProfile.letterhead.name', 'Koperasi Uji & Contoh'));
    }

    public function test_excel_prints_the_name_without_changing_cells(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'kop').'.xlsx';
        file_put_contents($file, Excel::raw(new ArrayExport(['Nama'], [['Isi']]), Format::XLSX));
        $sheet = IOFactory::load($file)->getActiveSheet();
        unlink($file);

        $this->assertSame('Nama', $sheet->getCell('A1')->getValue());
        $this->assertSame('&C&BKOPERASI UJI && CONTOH', $sheet->getHeaderFooter()->getOddHeader());
    }
}
