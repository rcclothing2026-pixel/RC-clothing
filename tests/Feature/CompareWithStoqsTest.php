<?php

namespace Tests\Feature;

use App\Models\IntegrationEvent;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\StockKeeping\StockKeepingClient;
use App\Services\Telegram\TelegramNotifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

/** The daily comparison tells what differs between this shop and StoqS, and changes nothing. */
class CompareWithStoqsTest extends TestCase
{
    use RefreshDatabase;

    private array $told = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['stockkeeping.enabled' => true, 'scout.driver' => null]);
        $tg = Mockery::mock(TelegramNotifier::class)->shouldIgnoreMissing();
        $tg->shouldReceive('notifyAdmins')->andReturnUsing(function (string $t) {
            $this->told[] = $t;

            return 1;
        });
        $this->app->instance(TelegramNotifier::class, $tg);
    }

    private function stoqsHas(array|\Throwable $rows): void
    {
        $c = Mockery::mock(StockKeepingClient::class)->shouldIgnoreMissing();
        $e = $c->shouldReceive('inventory')->with(null);
        $rows instanceof \Throwable ? $e->andThrow($rows) : $e->andReturn($rows);
        $this->app->instance(StockKeepingClient::class, $c);
    }

    private function order(string $number, string $status = 'paid', int $hoursAgo = 5): Order
    {
        $o = Order::create(['number' => $number, 'status' => $status, 'subtotal' => 1000, 'total' => 1000, 'shipping_address' => ['city' => 'x']]);
        $o->forceFill(['paid_at' => now()->subHours($hoursAgo)])->save();

        return $o;
    }

    private function event(string $type, string $number, string $status): void
    {
        $e = IntegrationEvent::create(['type' => $type, 'payload' => ['order_number' => $number], 'status' => $status]);
        $e->forceFill(['created_at' => now()->subHours(5)])->save();
    }

    private function variantOf(string $sku, int $qty, string $mode = 'auto', int $minutesAgo = 60): ProductVariant
    {
        $p = Product::create(['name' => 'کالا '.$sku, 'slug' => 'p-'.$sku, 'price' => 1000, 'is_active' => true]);
        $p->forceFill(['stoqs_sync_mode' => $mode])->save();
        $v = ProductVariant::create(['product_id' => $p->id, 'sku' => $sku, 'size' => 'M', 'stock_qty' => $qty, 'is_active' => true]);
        ProductVariant::withoutTimestamps(fn () => $v->forceFill(['updated_at' => now()->subMinutes($minutesAgo)])->save());

        return $v;
    }

    public function test_nothing_is_said_when_both_sides_agree(): void
    {
        $this->order('A-1');
        $this->event(IntegrationEvent::TYPE_SALE_CREATED, 'A-1', 'sent');
        $this->variantOf('100', 4);
        $this->variantOf('101', 0);
        $this->stoqsHas([['barcode' => '100', 'stock' => 4], ['barcode' => '101', 'stock' => -2], ['barcode' => '999', 'stock' => 7]]);

        $this->artisan('stoqs:compare')->assertSuccessful();
        $this->assertSame([], $this->told);
    }

    public function test_orders_returns_and_sizes_that_differ_are_told_once(): void
    {
        $this->order('B-lost');
        $this->order('B-refused');
        $this->event(IntegrationEvent::TYPE_SALE_CREATED, 'B-refused', 'failed');
        $this->order('B-handled');
        $this->event(IntegrationEvent::TYPE_SALE_CREATED, 'B-handled', 'dismissed');
        $this->order('B-new', 'paid', 0);
        $this->order('B-old', 'paid', 24 * 20);
        $this->order('B-unpaid', 'pending');
        $this->event(IntegrationEvent::TYPE_SALE_RETURNED, 'C-1', 'failed');
        $this->event(IntegrationEvent::TYPE_SALE_RETURNED, 'C-2', 'sent');
        $v = $this->variantOf('200', 5);
        $this->variantOf('201', 5, 'ignore');
        $this->variantOf('202', 5, 'auto', 2);
        $this->stoqsHas([['barcode' => '200', 'stock' => 3], ['barcode' => '201', 'stock' => 1], ['barcode' => '202', 'stock' => 1]]);

        $this->artisan('stoqs:compare')->assertSuccessful();
        $this->assertCount(1, $this->told);
        $t = $this->told[0];
        foreach (['B-lost', 'B-refused', 'C-1', '(200): سایت 5، StoqS 3'] as $in) {
            $this->assertStringContainsString($in, $t);
        }
        foreach (['B-handled', 'B-new', 'B-old', 'B-unpaid', 'C-2', '(201)', '(202)'] as $out) {
            $this->assertStringNotContainsString($out, $t);
        }
        $this->assertSame(5, (int) $v->fresh()->stock_qty, 'the comparison changes no stock');
    }

    public function test_the_advice_never_puts_sold_goods_back_on_sale(): void
    {
        $this->variantOf('300', 2);
        $this->stoqsHas([['barcode' => '300', 'stock' => 3]]);
        $this->artisan('stoqs:compare')->assertSuccessful();
        // an order not sent yet is why StoqS counts one more: it goes first, listed here or not
        $this->assertStringContainsString('اول ببینید همهٔ سفارش‌های پرداخت‌شده به StoqS رسیده باشند', $this->told[0]);
    }

    public function test_letter_case_a_size_stoqs_lost_and_an_empty_answer(): void
    {
        $this->variantOf('ab-1', 4);
        $gone = $this->variantOf('gone-1', 2);
        $own = $this->variantOf('own-1', 2);      // the shop's own, never in StoqS
        ProductVariant::withoutTimestamps(fn () => $gone->forceFill(['stockkeeping_variant_id' => 77])->save());
        // archived in StoqS: hidden here, its sizes stay as they were. A kit is never in the list either.
        foreach (['hidden-1' => ['is_active' => false], 'kit-1' => ['is_bundle' => true]] as $sku => $is) {
            $v = $this->variantOf($sku, 3);
            ProductVariant::withoutTimestamps(fn () => $v->forceFill(['stockkeeping_variant_id' => 78])->save());
            Product::whereKey($v->product_id)->update($is);
        }
        $this->stoqsHas([['barcode' => 'AB-1 ', 'stock' => 4]]);
        $this->artisan('stoqs:compare')->assertSuccessful();
        $this->assertCount(1, $this->told);
        $this->assertStringContainsString('در StoqS نیستند</b> (1)', $this->told[0]);
        $this->assertStringContainsString('(gone-1): سایت 2', $this->told[0]);
        foreach (['ab-1', 'hidden-1', 'kit-1', 'فرق دارد'] as $out) {
            $this->assertStringNotContainsString($out, $this->told[0]);
        }
        $this->assertStringNotContainsString($own->sku, $this->told[0]);

        $this->stoqsHas([]);
        $this->artisan('stoqs:compare')->assertSuccessful();
        $this->assertStringContainsString('موجودی مقایسه نشد', $this->told[1]);
    }

    public function test_a_long_list_fits_one_telegram_message(): void
    {
        $rows = [];
        for ($i = 0; $i < 40; $i++) {
            $sku = 'long-barcode-'.$i;
            $this->variantOf($sku, 5);
            Product::where('slug', 'p-'.$sku)->update(['name' => str_repeat('کاپشن بلند زمستانی ', 12)]);
            $rows[] = ['barcode' => $sku, 'stock' => 1];
            $this->order('ORDER-NUMBER-'.$i);
        }
        $this->stoqsHas($rows);
        $this->artisan('stoqs:compare')->assertSuccessful();
        $this->assertLessThan(4096, mb_strlen($this->told[0]));
        $this->assertStringContainsString('و 30 مورد دیگر', $this->told[0]);
    }

    public function test_orders_are_still_told_when_stoqs_does_not_answer(): void
    {
        $this->order('D-1');
        $this->stoqsHas(new \RuntimeException('down'));

        $this->artisan('stoqs:compare')->assertSuccessful();
        $this->assertStringContainsString('D-1', $this->told[0]);
        $this->assertStringContainsString('موجودی مقایسه نشد', $this->told[0]);
    }

    public function test_a_shop_without_stoqs_is_left_alone(): void
    {
        config(['stockkeeping.enabled' => false]);
        $this->order('E-1');
        $this->artisan('stoqs:compare')->assertSuccessful();
        $this->assertSame([], $this->told);
    }
}
