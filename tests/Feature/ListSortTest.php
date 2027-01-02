<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ListSortTest extends TestCase
{
    use RefreshDatabase;

    /** Semua kolom yang bisa diklik di judul tabel harus jalan di controllernya. */
    private const LISTS = [
        '/dashboard/audit-logs' => 'AuditLogs/Index', '/dashboard/cashier-shifts' => 'CashierShifts/Index',
        '/dashboard/categories' => 'Categories/Index', '/dashboard/crm-campaigns' => 'CrmCampaigns/Index',
        '/dashboard/crm-reminders' => 'CrmReminders/Index', '/dashboard/customers' => 'Customers/Index',
        '/dashboard/customer-segments' => 'CustomerSegments/Index', '/dashboard/customer-vouchers' => 'CustomerVouchers/Index',
        '/dashboard/goods-receivings' => 'GoodsReceivings/Index', '/dashboard/members' => 'Members/Index',
        '/dashboard/payables' => 'Payables/Index', '/dashboard/receivables' => 'Receivables/Index',
        '/dashboard/pricing-rules' => 'PricingRules/Index', '/dashboard/products' => 'Products/Index',
        '/dashboard/purchase-orders' => 'PurchaseOrders/Index', '/dashboard/reports/profits' => 'Reports/Profit',
        '/dashboard/reports/sales' => 'Reports/Sales', '/dashboard/sales-returns' => 'SalesReturns/Index',
        '/dashboard/stock-mutations' => 'StockMutations/Index', '/dashboard/stock-opnames' => 'StockOpnames/Index',
        '/dashboard/stock-transfers' => 'StockTransfers/Index', '/dashboard/supplier-returns' => 'SupplierReturns/Index',
        '/dashboard/transactions/history' => 'Transactions/History', '/dashboard/users' => 'Users/Index',
        '/dashboard/roles' => 'Roles/Index', '/dashboard/permissions' => 'Permissions/Index',
        '/dashboard/suppliers' => 'Suppliers/Index', '/dashboard/accounting' => 'Accounting/Journals',
    ];

    private function admin(): User
    {
        $this->seed(\Database\Seeders\PermissionSeeder::class);
        $this->seed(\Database\Seeders\RoleSeeder::class);

        return User::factory()->create()->assignRole('super-admin');
    }

    public function test_every_sortable_column_works(): void
    {
        $this->seed(\Database\Seeders\DemoSeeder::class); // daftar kosong tidak menjalankan query isi
        $this->actingAs($this->admin());
        $ignored = [];

        foreach (self::LISTS as $url => $page) {
            $source = file_get_contents(resource_path("js/Pages/Dashboard/{$page}.jsx"));
            preg_match_all('/<SortLink by="([^"]+)">/', $source, $headers);
            preg_match_all('/\["([\w.]+)", "[^"]+"\]/', str_contains($source, '<SortSelect') ? $source : '', $choices);
            $keys = array_unique([...$headers[1], ...$choices[1]]);
            $this->assertNotEmpty($keys, $page);

            $default = $this->queriesFor($url);
            foreach ($keys as $key) {
                if ($this->queriesFor("{$url}?sort={$key}&dir=desc") === $default) {
                    $ignored[] = "{$page}: {$key}";
                }
            }
        }

        $this->assertSame([], $ignored, 'Kolom yang tidak dikenal controller');
    }

    private function queriesFor(string $url): string
    {
        \DB::flushQueryLog();
        \DB::enableQueryLog();
        $this->assertSame(200, $this->get($url)->status(), $url);

        return collect(\DB::getQueryLog())->pluck('query')->implode("\n");
    }

    public function test_sort_covers_all_rows_and_ignores_unknown_columns(): void
    {
        $this->actingAs($this->admin());
        foreach (['Minuman' => 30, 'Alat' => 30] as $name => $count) {
            $category = Category::create(['name' => $name, 'description' => '-', 'image' => 'x.png']);
            for ($i = 1; $i <= $count; $i++) {
                Product::create(['category_id' => $category->id, 'image' => 'x.png', 'title' => "{$name} {$i}", 'description' => '-', 'barcode' => "{$name}{$i}", 'sku' => "{$name}{$i}", 'buy_price' => $i, 'sell_price' => $i * 2, 'stock' => 1]);
            }
        }

        $titles = fn (string $query) => collect($this->get('/dashboard/products?per_page=50&'.$query)->assertOk()->viewData('page')['props']['products']['data']);

        $this->assertSame(30, $titles('sort=sell_price&dir=desc')->first()['buy_price'] + 0);
        $this->assertStringStartsWith('Alat', $titles('sort=category.name')->first()['title']);
        $this->assertStringStartsWith('Minuman', $titles('sort=category.name&page=2')->last()['title']);
        $this->assertCount(50, $titles('sort=password'));
    }
}
