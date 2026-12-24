<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\Telegram\TelegramNotifier;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The gateway has taken the money and the database gives way (a deadlock) while the order is being
 * written: it is written again, whole and once, and the gateway is not asked twice.
 * Real transactions, so not RefreshDatabase.
 */
class PaymentDeadlockTest extends TestCase
{
    private int $verified = 0;

    private int $alerts = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate:fresh');
    }

    /** @return array{0: Order, 1: ProductVariant} the order after the customer's return, with $deadlocks failures on the way */
    private function pay(int $deadlocks): array
    {
        config(['scout.driver' => null, 'stockkeeping.enabled' => false]);
        Bus::fake();
        Http::fake([
            '*/oauth/token' => Http::response(['access_token' => 't']),
            '*/payment/v1/verify' => function () {
                $this->verified++;

                return Http::response(['successful' => true]);
            },
            '*/payment/v1/settle' => Http::response(['successful' => true, 'response' => ['transactionId' => 'TX']]),
        ]);
        $this->partialMock(TelegramNotifier::class, fn ($m) => $m->shouldReceive('notifyAdmins')->andReturnUsing(fn () => ++$this->alerts));
        PaymentMethod::updateOrCreate(['key' => 'snapppay'], ['label' => 's', 'is_active' => true,
            'config' => ['base_url' => 'https://snap.test', 'client_id' => 'c', 'client_secret' => 's', 'username' => 'u', 'password' => 'p']]);
        $product = Product::create(['name' => 'کت', 'slug' => 'coat', 'price' => 1000, 'is_active' => true]);
        $size = ProductVariant::create(['product_id' => $product->id, 'sku' => '1', 'size' => 'M', 'stock_qty' => 5, 'is_active' => true]);
        $order = Order::create(['number' => 'D-1', 'user_id' => User::factory()->create()->id, 'status' => 'pending', 'subtotal' => 2000, 'total' => 2000,
            'customer_name' => 'x', 'customer_phone' => '09120000000']);
        OrderItem::create(['order_id' => $order->id, 'product_id' => $product->id, 'product_variant_id' => $size->id, 'name' => 'x', 'size' => 'M', 'sku' => '1',
            'unit_price' => 1000, 'quantity' => 2, 'line_total' => 2000]);
        Payment::create(['order_id' => $order->id, 'gateway' => 'snapppay', 'amount' => 2000, 'authority' => 'TOK', 'status' => 'pending']);

        ProductVariant::updating(function () use (&$deadlocks) {
            if ($deadlocks-- > 0) {
                throw new QueryException('mysql', 'update product_variants', [], new \PDOException('SQLSTATE[40001]: Deadlock found when trying to get lock; try restarting transaction'));
            }
        });
        $this->get(route('checkout.callback', ['method' => 'snapppay']).'?paymentToken=TOK&state=OK');

        return [$order->fresh(), $size->fresh()];
    }

    public function test_one_deadlock_is_written_again(): void
    {
        [$order, $size] = $this->pay(1);
        $this->assertSame(['paid', 'paid', 3], [$order->status, $order->payment->status, (int) $size->stock_qty]);
        $this->assertNotNull($order->paid_at);
        $this->assertSame('TX', $order->payment->ref_id);
        $this->assertSame(1, $this->verified);
    }

    public function test_when_it_cannot_be_written_the_order_stays_open_and_marked(): void
    {
        [$order, $size] = $this->pay(50);
        $this->assertSame(['pending', 'pending', 5], [$order->status, $order->payment->status, (int) $size->stock_qty]);
        $this->assertTrue($order->payment->meta['verify_unknown']);
        $this->assertStringContainsString('paymentToken=TOK', $order->payment->meta['retry_url'], 'the customer can ask again');
        $this->assertSame(1, $this->verified);
        $this->assertSame(1, $this->alerts);
    }

    public function test_staff_are_told_even_when_the_note_cannot_be_written(): void
    {
        Payment::updating(function (Payment $p) {
            if ($p->meta['verify_unknown'] ?? false) {
                throw new QueryException('mysql', 'update payments', [], new \PDOException('SQLSTATE[HY000]: MySQL server has gone away'));
            }
        });
        $log = \Illuminate\Support\Facades\Log::spy();
        [$order] = $this->pay(50);
        $log->shouldHaveReceived('critical')->once()->withArgs(fn ($m, $c) => $c['order'] === 'D-1' && $c['authority'] === 'TOK');
        $this->assertSame(['pending', 'pending'], [$order->status, $order->payment->status]);
        $this->assertSame([1, 1], [$this->verified, $this->alerts]);
    }
}
