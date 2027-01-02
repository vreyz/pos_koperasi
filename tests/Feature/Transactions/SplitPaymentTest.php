<?php

namespace Tests\Feature\Transactions;

use App\Models\BankAccount;
use App\Models\Cart;
use App\Models\Category;
use App\Models\Product;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\CashierShiftService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class SplitPaymentTest extends TestCase
{
    use RefreshDatabase;

    public function test_web_checkout_creates_split_tenders(): void
    {
        [$cashier, $product, $bankAccount] = $this->prepareCheckout();

        $this->actingAs($cashier)
            ->post(route('transactions.store'), [
                'tenders' => [
                    ['method' => 'cash', 'amount' => 5000, 'cash_received' => 6000],
                    ['method' => 'bank_transfer', 'amount' => 5000, 'bank_account_id' => $bankAccount->id],
                ],
            ])
            ->assertRedirect();

        $transaction = Transaction::latest('id')->first();

        $this->assertSame('split', $transaction->payment_method);
        $this->assertSame('paid', $transaction->payment_status);
        $this->assertSame(6000, $transaction->cash);
        $this->assertSame(1000, $transaction->change);
        $this->assertCount(2, $transaction->tenders);
        $this->assertSame(5000, $transaction->tenders[0]->amount);
        $this->assertSame(5000, $transaction->tenders[1]->amount);
    }

    public function test_cash_and_qris_split_is_paid_and_counted_in_the_right_drawer(): void
    {
        [$cashier] = $this->prepareCheckout();

        // Dibayar Rp10.000: tunai 4.000 (uang 5.000, kembali 1.000) + QRIS 6.000.
        $this->actingAs($cashier)->post(route('transactions.store'), ['tenders' => [
            ['method' => 'cash', 'amount' => 4000, 'cash_received' => 5000],
            ['method' => 'qris_manual', 'amount' => 6000],
        ]])->assertSessionHasNoErrors()->assertRedirect();

        $transaction = Transaction::latest('id')->first();
        $this->assertSame(['split', 'paid', 1000], [$transaction->payment_method, $transaction->payment_status, $transaction->change]);
        $this->assertSame(['paid', 'paid'], $transaction->tenders->pluck('payment_status')->all());

        $service = app(CashierShiftService::class);
        $summary = $service->calculateSummary($service->getActiveShiftForUser($cashier->id));
        $this->assertSame([4000, 6000, 6000], [$summary['expected_cash'], $summary['expected_gopay'], $summary['non_cash_sales_total']]);
    }

    public function test_split_rejects_payroll_deduction(): void
    {
        [$cashier] = $this->prepareCheckout();

        $this->actingAs($cashier)->post(route('transactions.store'), ['tenders' => [
            ['method' => 'cash', 'amount' => 4000],
            ['method' => 'potong_gaji', 'amount' => 6000],
        ]])->assertSessionHasErrors('tenders.1.method');
        $this->assertSame(0, Transaction::count());
    }

    public function test_web_checkout_rejects_tenders_above_two_rows(): void
    {
        [$cashier, $product, $bankAccount] = $this->prepareCheckout();

        $response = $this->actingAs($cashier)->post(route('transactions.store'), [
            'tenders' => [
                ['method' => 'cash', 'amount' => 3000],
                ['method' => 'cash', 'amount' => 3000],
                ['method' => 'cash', 'amount' => 4000],
            ],
        ]);

        $response->assertSessionHasErrors('tenders');
        $this->assertSame(0, Transaction::count());
    }

    private function prepareCheckout(): array
    {
        Permission::firstOrCreate(['name' => 'transactions-access', 'guard_name' => 'web']);

        $cashier = User::factory()->create();
        $cashier->markEmailAsVerified();
        $cashier->givePermissionTo('transactions-access');

        $warehouse = Warehouse::create([
            'code' => 'PUSAT',
            'name' => 'Gudang Utama',
            'type' => 'main',
            'is_active' => true,
            'sort_order' => 0,
        ]);
        app(CashierShiftService::class)->openShift($cashier, $cashier, 0, null, $warehouse->id);

        $category = Category::create(['name' => 'Test', 'image' => '', 'description' => '']);
        $product = Product::create([
            'category_id' => $category->id,
            'image' => '',
            'barcode' => 'SPLIT-'.Str::random(8),
            'sku' => 'SPLIT-'.Str::random(8),
            'title' => 'Produk Split',
            'description' => '',
            'buy_price' => 5000,
            'sell_price' => 10000,
            'stock' => 10,
            'tax_rate' => 0,
        ]);
        $warehouse->products()->attach($product->id, ['stock' => 10]);
        Cart::create(['cashier_id' => $cashier->id, 'product_id' => $product->id, 'qty' => 1, 'price' => 10000]);

        $bankAccount = BankAccount::create([
            'bank_name' => 'BCA',
            'account_number' => '1234567890',
            'account_name' => 'Toko Test',
            'is_active' => true,
            'sort_order' => 0,
        ]);

        return [$cashier, $product, $bankAccount];
    }
}
