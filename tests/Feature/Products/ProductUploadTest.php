<?php

namespace Tests\Feature\Products;

use App\Models\Category;
use App\Models\Product;
use App\Models\StockMutation;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Cooperative\SpreadsheetReader;
use App\Services\Inventory\ProductImportService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Cooperative\WritesSpreadsheets;
use Tests\TestCase;

class ProductUploadTest extends TestCase
{
    use RefreshDatabase;
    use WritesSpreadsheets;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    }

    public function test_download_follows_filter_and_upload_is_confirmed_before_saving(): void
    {
        $user = User::factory()->create();
        $user->assignRole('super-admin');
        Warehouse::factory()->create();
        $drink = Category::create(['name' => 'Minuman', 'description' => '', 'image' => 'x.png']);
        $food = Category::create(['name' => 'Makanan', 'description' => '', 'image' => 'x.png']);
        $make = fn ($barcode, $category) => Product::create(['barcode' => $barcode, 'sku' => "S{$barcode}", 'title' => "Barang {$barcode}", 'description' => '', 'image' => 'x.png', 'buy_price' => 4000, 'sell_price' => 5000, 'stock' => 9, 'category_id' => $category->id]);
        $tea = $make('0111', $drink);
        $make('0222', $food);

        $file = $this->actingAs($user)->get(route('export.products', ['category_id' => $drink->id]))->assertOk()->baseResponse->getFile()->getPathname();
        $rows = array_values(app(SpreadsheetReader::class)->readSheet($file, null));
        $this->assertCount(2, $rows);
        $this->assertSame(['0111', 'S0111', 'Barang 0111', 'Minuman', 4000, 5000, 9], array_slice($rows[1], 0, 7), 'barcode tetap teks dengan nol di depan');
        $service = app(ProductImportService::class);
        $this->assertSame(['same'], array_column($service->classify($service->parse($file)), 'status'));

        $path = $this->xlsx([ProductImportService::HEADINGS,
            ['0111', 'S0111', 'Teh Botol', 'Minuman', 4000, '5.500', 99],
            ['0333', '', 'Barang Baru', 'Alat Tulis', 1000, 2000, 4],
            ['0444', '', 'Tanpa Harga', 'Minuman', 1000, '', 4],
            ['0222', 'S0222', 'Barang 0222', 'Makanan', 4000, 0, 9],
        ]);
        $location = $this->actingAs($user)->post(route('products.import.preview'), ['file' => $this->upload($path)])->headers->get('Location');
        parse_str(parse_url($location, PHP_URL_QUERY), $query);
        $this->actingAs($user)->get($location)->assertInertia(fn (Assert $page) => $page
            ->where('preview.rows.0.status', 'changed')->where('preview.rows.1.status', 'new')->where('preview.rows.2.blocked', true)->where('preview.rows.3.status', 'suspect')->etc());
        $this->assertSame('Barang 0111', $tea->fresh()->title);

        $this->actingAs($user)->post(route('products.import.commit'), ['token' => $query['token'], 'actions' => [4 => 'create']])->assertRedirect(route('products.index'));
        $tea->refresh();
        $this->assertSame(['Teh Botol', 5500, 9], [$tea->title, (int) $tea->sell_price, (int) $tea->stock], 'stok barang lama tidak berubah lewat unggahan');
        $new = Product::where('barcode', '0333')->firstOrFail();
        $this->assertSame([4, 4, 'Alat Tulis'], [(int) $new->stock, (int) $new->stockTotal(), $new->category->name]);
        $this->assertSame(1, StockMutation::where('product_id', $new->id)->count(), 'stok awal tercatat di kartu stok');
        $this->assertFalse(Product::where('barcode', '0444')->exists());
        $this->assertSame(5000, (int) Product::where('barcode', '0222')->value('sell_price'));
    }
}
