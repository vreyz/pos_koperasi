<?php

namespace Tests\Feature\Inventory;

use App\Models\Category;
use App\Models\JournalEntry;
use App\Models\Product;
use App\Models\ProductWarehouse;
use App\Models\Setting;
use App\Models\StockMutation;
use App\Models\StockOpname;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Accounting\AutoJournalService;
use App\Services\Cooperative\SpreadsheetReader;
use App\Services\Inventory\StockCountService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Cooperative\WritesSpreadsheets;
use Tests\TestCase;

class StockCountTest extends TestCase
{
    use RefreshDatabase;
    use WritesSpreadsheets;

    private Warehouse $warehouse;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([PermissionSeeder::class, RoleSeeder::class]);
        Carbon::setTestNow('2027-01-02 09:00:00');
        Setting::set(AutoJournalService::FROM_KEY, '2026-01-01');
        $this->warehouse = Warehouse::first() ?? Warehouse::factory()->create();
        $this->user = User::factory()->create();
        $this->user->assignRole('super-admin');
    }

    /** Stok 31 Des = 10; 1 Jan laku 3 → sekarang 7. */
    private function product(string $barcode, array $extra = []): Product
    {
        $product = Product::create($extra + ['barcode' => $barcode, 'sku' => "S{$barcode}", 'title' => "Barang {$barcode}", 'description' => '', 'image' => 'x.png', 'buy_price' => 1000, 'sell_price' => 1500, 'stock' => 7,
            'category_id' => Category::firstOrCreate(['name' => 'Umum'], ['description' => '', 'image' => 'x.png'])->id]);
        ProductWarehouse::updateOrCreate(['product_id' => $product->id, 'warehouse_id' => $this->warehouse->id], ['stock' => 7]);
        StockMutation::where('product_id', $product->id)->delete();
        foreach ([['2026-12-01 08:00:00', 'in', 10, 0, 10], ['2027-01-01 10:00:00', 'out', 3, 10, 7]] as [$at, $type, $qty, $before, $after]) {
            (new StockMutation)->forceFill(['product_id' => $product->id, 'warehouse_id' => $this->warehouse->id, 'reference_type' => 'test', 'reference_id' => 1, 'mutation_type' => $type,
                'qty' => $qty, 'stock_before' => $before, 'stock_after' => $after, 'created_at' => $at, 'updated_at' => $at])->save();
        }

        return $product;
    }

    private function preview(string $path): array
    {
        $location = $this->actingAs($this->user)->post(route('stock-opnames.count.preview'), ['file' => $this->upload($path), 'warehouse_id' => $this->warehouse->id])->headers->get('Location');
        parse_str(parse_url($location, PHP_URL_QUERY), $query);

        return [$location, $query['token']];
    }

    public function test_sheet_shows_stock_at_chosen_date(): void
    {
        $this->product('111');
        $this->product('222', ['is_kantin' => true]);

        $read = function (string $date) {
            $file = $this->actingAs($this->user)->get(route('stock-opnames.count.sheet', ['date' => $date, 'warehouse_id' => $this->warehouse->id]))->assertOk()->baseResponse->getFile()->getPathname();

            return array_values(app(SpreadsheetReader::class)->readSheet($file, null));
        };
        $rows = $read('2026-12-31');
        $this->assertSame(StockCountService::HEADINGS, $rows[0]);
        $this->assertCount(2, $rows, 'barang kantin tidak ikut');
        $this->assertSame(['111', 10, '2026-12-31 23:59:59'], [$rows[1][0], $rows[1][4], $rows[1][8]]);
        $this->assertSame([7, '2027-01-02 09:00:00'], [$read('2027-01-02')[1][4], $read('2027-01-02')[1][8]]);
        $this->actingAs($this->user)->get(route('stock-opnames.count.sheet', ['date' => '2027-01-03', 'warehouse_id' => $this->warehouse->id]))->assertSessionHasErrors('date');
    }

    public function test_difference_needs_explanation_then_only_the_difference_is_corrected(): void
    {
        $lost = $this->product('111');
        $fine = $this->product('222');
        $skipped = $this->product('333');
        $at = '2026-12-31 23:59:59';
        $path = $this->xlsx([StockCountService::HEADINGS,
            ['111', 'S111', 'x', '', 10, 8, '', '', $at],
            ['222', 'S222', 'x', '', 10, 10, '', '', $at],
            ['333', 'S333', 'x', '', 10, null, '', '', $at],
            ['999', 'S999', 'x', '', 10, 4, '', 'hilang', $at],
        ]);
        [$location, $token] = $this->preview($path);
        $this->actingAs($this->user)->get($location)->assertInertia(fn (Assert $page) => $page
            ->has('preview.rows', 3)->where('preview.rows.0.difference', -2)->where('preview.rows.1.difference', 0)->where('preview.rows.2.error', 'Barang tidak ditemukan di aplikasi')->etc());

        $send = ['token' => $token, 'warehouse_id' => $this->warehouse->id];
        $this->actingAs($this->user)->post(route('stock-opnames.count.commit'), $send)->assertSessionHasErrors(['reasons', 'reasons.2']);
        $this->assertSame(0, StockOpname::count());

        $this->actingAs($this->user)->post(route('stock-opnames.count.commit'), $send + ['reasons' => [2 => 'Rusak 2']])->assertSessionHasNoErrors();
        $opname = StockOpname::firstOrFail();
        $this->assertSame(['draft', $at, 2], [$opname->status, $opname->count_at->format('Y-m-d H:i:s'), $opname->items()->count()]);
        $this->assertSame(7, (int) $lost->fresh()->stock, 'stok belum berubah sebelum difinalkan');

        $this->actingAs($this->user)->post(route('stock-opnames.finalize', $opname))->assertSessionHasNoErrors();
        $this->assertSame([5, 7, 7], [(int) $lost->fresh()->stock, (int) $fine->fresh()->stock, (int) $skipped->fresh()->stock], 'penjualan 1 Jan tetap utuh');
        $this->assertSame([[0, 10], [10, 8], [8, 5]], StockMutation::where('product_id', $lost->id)->orderBy('created_at')->get()->map(fn ($m) => [(int) $m->stock_before, (int) $m->stock_after])->all());
        $fix = StockMutation::where('product_id', $lost->id)->where('reference_type', 'stock_opname')->firstOrFail();
        $this->assertSame([$at, 'out', 2, 'Rusak 2'], [$fix->created_at->format('Y-m-d H:i:s'), $fix->mutation_type, (int) $fix->qty, $fix->notes]);

        app(AutoJournalService::class)->flushDirty();
        $entry = JournalEntry::where('auto_key', "so:{$opname->id}")->with('lines')->firstOrFail();
        $this->assertSame(['2026-12-31', 2000], [$entry->date->toDateString(), (int) $entry->lines->sum('debit')], 'jurnal bertanggal hitung');
    }

    public function test_second_upload_replaces_the_same_draft_and_late_sales_reopen_the_explanation(): void
    {
        $product = $this->product('111');
        $row = fn ($physical, $reason) => $this->xlsx([StockCountService::HEADINGS, ['111', 'S111', 'x', '', 10, $physical, '', $reason, '2026-12-31 23:59:59']]);
        foreach ([[8, 'Salah hitung'], [10, '']] as [$physical, $reason]) {
            [, $token] = $this->preview($row($physical, $reason));
            $this->actingAs($this->user)->post(route('stock-opnames.count.commit'), ['token' => $token, 'warehouse_id' => $this->warehouse->id])->assertSessionHasNoErrors();
        }
        $opname = StockOpname::sole();
        $this->assertSame([0, null], [(int) $opname->items()->sole()->difference, $opname->items()->sole()->adjustment_reason]);

        // Penjualan Desember yang baru dimasukkan: stok tercatat 31 Des jadi 9, hitungan 10 → selisih +1 wajib dijelaskan.
        ProductWarehouse::where('product_id', $product->id)->update(['stock' => 6]);
        $product->update(['stock' => 6]);
        (new StockMutation)->forceFill(['product_id' => $product->id, 'warehouse_id' => $this->warehouse->id, 'reference_type' => 'test', 'reference_id' => 2, 'mutation_type' => 'out', 'qty' => 1,
            'stock_before' => 10, 'stock_after' => 9, 'created_at' => '2026-12-30 08:00:00', 'updated_at' => '2026-12-30 08:00:00'])->save();
        $this->actingAs($this->user)->post(route('stock-opnames.finalize', $opname))->assertSessionHasErrors('finalize');
        $this->assertSame(1, (int) $opname->items()->sole()->difference);
        $this->assertSame('draft', $opname->fresh()->status);
    }

    public function test_sheet_without_moment_is_refused_and_cashier_cannot_finalize(): void
    {
        $this->product('111');
        [$location] = $this->preview($this->xlsx([['Barcode', 'Stok Fisik'], ['111', 5]]));
        $this->actingAs($this->user)->get($location)->assertSessionHas('error');

        $cashier = User::factory()->create();
        $cashier->givePermissionTo(['stock-opnames-access', 'stock-opnames-create']);
        $opname = StockOpname::create(['code' => 'SO-X', 'status' => 'draft', 'created_by' => $cashier->id]);
        $this->actingAs($cashier)->get(route('stock-opnames.count'))->assertOk();
        $this->actingAs($cashier)->post(route('stock-opnames.finalize', $opname))->assertForbidden();
    }
}
