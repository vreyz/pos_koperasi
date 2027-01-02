<?php

namespace Tests\Feature\Cooperative;

use App\Models\Customer;
use App\Models\Financing;
use App\Models\FinancingDocument;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Dokumen pendukung melekat ke satu pembiayaan. */
class FinancingDocumentTest extends TestCase
{
    use RefreshDatabase;

    private User $maker;

    private User $viewer;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('financing');
        Storage::fake('financing_backup');
        $this->maker = User::factory()->create();
        $this->maker->givePermissionTo(['financing-access', 'financing-create']);
        $this->viewer = User::factory()->create();
        $this->viewer->givePermissionTo('financing-access');
    }

    private function financing(string $status = 'pengajuan'): Financing
    {
        $c = Customer::firstOrCreate(['name' => 'Budi Contoh'], ['employee_type' => 'PNS', 'employment_status' => 'AKTIF', 'no_telp' => 0, 'address' => '']);

        return Financing::create(['type' => 'dana', 'customer_id' => $c->id, 'status' => $status, 'principal' => 1000000, 'tenor' => 10, 'installment' => 100000, 'margin_amount' => 0, 'admin_fee' => 0]);
    }

    public function test_several_files_stay_with_their_own_financing(): void
    {
        $f = $this->financing();
        $other = $this->financing('berjalan');
        $this->actingAs($this->maker)->post(route('financing.documents.store', $f), ['label' => 'KTP', 'files' => [UploadedFile::fake()->image('depan.jpg'), UploadedFile::fake()->image('belakang.png')]])->assertSessionHasNoErrors();
        $this->post(route('financing.documents.store', $other), ['label' => 'Slip Gaji', 'files' => [UploadedFile::fake()->create('slip.pdf', 50, 'application/pdf')]])->assertSessionHasNoErrors();
        $this->assertSame(['KTP', 'KTP'], $f->documents()->pluck('label')->all());
        $this->assertSame(['Slip Gaji'], $other->documents()->pluck('label')->all());

        $this->get(route('financing.show', $f))->assertInertia(fn ($p) => $p->where('documentTypes', ['KK', 'KTP', 'Surat Keterangan', 'Dokumen Lainnya'])
            ->has('financing.documents', 2)->where('financing.documents.0.file_name', 'depan.jpg')->missing('financing.documents.0.file_path'));

        // Menghapus pengajuan ikut menghapus berkasnya, milik pembiayaan lain tetap ada.
        $this->delete(route('financing.destroy', $f));
        $this->assertSame([$other->documents()->value('file_path')], Storage::disk('financing')->allFiles());
    }

    public function test_backup_follows_the_financing_number(): void
    {
        $disk = Storage::disk('financing_backup');
        $f = $this->financing();
        $f->update(['number' => '001/UJI/I/27']);
        $this->actingAs($this->maker)->post(route('financing.documents.store', $f), ['label' => 'KTP', 'files' => [UploadedFile::fake()->image('a.jpg'), UploadedFile::fake()->image('b.png')]])->assertSessionHas('success');
        [$a, $b] = $f->documents()->get()->all();
        $this->assertSame(["dana/001-UJI-I-27/KTP-{$a->id}.jpg", "dana/001-UJI-I-27/KTP-{$b->id}.png"], $disk->allFiles());

        $this->post(route('financing.documents.update', $a), ['label' => 'KK / Kartu: baru', 'file' => UploadedFile::fake()->create('kk.pdf', 20, 'application/pdf')]);
        $this->assertEqualsCanonicalizing(["dana/001-UJI-I-27/KK - Kartu- baru-{$a->id}.pdf", "dana/001-UJI-I-27/KTP-{$b->id}.png"], $disk->allFiles());

        $f->update(['number' => '002/UJI/I/27']);
        $this->assertSame(['dana/002-UJI-I-27'], $disk->directories('dana'));
        $this->assertCount(2, $disk->allFiles());

        $this->delete(route('financing.documents.destroy', $b));
        $this->assertCount(1, $disk->allFiles());
        $this->delete(route('financing.destroy', $f));
        $this->assertSame([], $disk->allDirectories('dana'));

        // Tanpa nomor tetap tercadang; cadangan gagal tidak membatalkan unggahan tetapi diberitahukan.
        $g = $this->financing();
        $this->post(route('financing.documents.store', $g), ['label' => '../KK', 'files' => [UploadedFile::fake()->image('a.jpg')]]);
        $this->assertSame(["dana/tanpa-nomor-{$g->id}"], $disk->directories('dana'));
        config(['filesystems.disks.financing_backup.root' => __FILE__.'/tidak-bisa']);
        Storage::forgetDisk('financing_backup');
        $this->post(route('financing.documents.store', $g), ['label' => 'KTP', 'files' => [UploadedFile::fake()->image('a.jpg')]])->assertSessionHas('error');
        $this->assertSame(2, $g->documents()->count());
    }

    public function test_replace_rename_and_delete(): void
    {
        $f = $this->financing();
        $this->actingAs($this->maker)->post(route('financing.documents.store', $f), ['label' => 'KK', 'files' => [UploadedFile::fake()->image('lama.jpg')]]);
        $d = FinancingDocument::sole();
        $this->post(route('financing.documents.update', $d), ['label' => 'Kartu Keluarga', 'file' => UploadedFile::fake()->image('baru.jpg')])->assertSessionHasNoErrors();
        $d->refresh();
        $this->assertSame(['Kartu Keluarga', 'baru.jpg'], [$d->label, $d->file_name]);
        $this->assertSame([$d->file_path], Storage::disk('financing')->allFiles());
        $this->post(route('financing.documents.update', $d), ['label' => 'KK'])->assertSessionHasNoErrors();
        Storage::disk('financing')->assertExists($d->file_path);
        $this->delete(route('financing.documents.destroy', $d));
        $this->assertSame([], Storage::disk('financing')->allFiles());
    }

    public function test_only_authorized_people_open_or_change_documents(): void
    {
        $f = $this->financing();
        $this->actingAs($this->maker)->post(route('financing.documents.store', $f), ['label' => 'KTP', 'files' => [UploadedFile::fake()->image('ktp.jpg')]]);
        $d = FinancingDocument::sole();
        $this->actingAs($this->viewer)->get(route('financing.documents.show', $d))->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->post(route('financing.documents.store', $f), ['label' => 'KTP', 'files' => [UploadedFile::fake()->image('x.jpg')]])->assertForbidden();
        $this->delete(route('financing.documents.destroy', $d))->assertForbidden();
        $this->actingAs(User::factory()->create())->get(route('financing.documents.show', $d))->assertForbidden();
        auth()->logout();
        $this->get(route('financing.documents.show', $d))->assertRedirect(route('login'));
    }

    public function test_bad_files_are_refused_and_types_can_be_changed(): void
    {
        $f = $this->financing();
        $this->actingAs($this->maker);
        $this->post(route('financing.documents.store', $f), ['label' => 'KTP', 'files' => [UploadedFile::fake()->createWithContent('ktp.html', '<script>1</script>')]])->assertSessionHasErrors('files.0');
        $this->post(route('financing.documents.store', $f), ['label' => 'KTP', 'files' => [UploadedFile::fake()->create('besar.pdf', 10241, 'application/pdf')]])->assertSessionHasErrors(['files.0' => 'Ukuran berkas maksimal 10 MB.']);
        $this->assertSame(0, FinancingDocument::count());

        $this->put(route('financing.document-types'), ['types' => ['KTP', 'ktp']])->assertSessionHasErrors();
        $this->put(route('financing.document-types'), ['types' => ['KTP', 'Slip Gaji']])->assertSessionHasNoErrors();
        $this->assertSame(['KTP', 'Slip Gaji'], FinancingDocument::types());
    }
}
