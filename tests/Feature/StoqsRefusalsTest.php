<?php

namespace Tests\Feature;

use App\Models\IntegrationEvent;
use App\Models\Order;
use App\Models\Setting;
use App\Models\User;
use App\Services\Telegram\TelegramNotifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Orders StoqS says no to: told once in one list, also after a deploy, and old ones wait for a person. */
class StoqsRefusalsTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    private array $told = [];

    private int $reached = 1;

    /** What StoqS answers: [status, code, message], or null for no answer. */
    private ?array $answer = [409, 'out_of_stock', 'Item #1: only 0 left, requested 1'];

    private int $asked = 0;

    /** @var list<string> */
    private array $others = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['stockkeeping.enabled' => true, 'stockkeeping.base_url' => 'https://stoqs.test', 'stockkeeping.api_key' => 'k',
            'stockkeeping.locations' => ['warehouse:1'], 'stockkeeping.fulfillment_location' => 'warehouse:1', 'scout.driver' => null]);
        Http::preventStrayRequests();
        Http::fake(function ($r) {
            $sale = $r->method() === 'POST' && preg_match('~/sales$~', (string) parse_url($r->url(), PHP_URL_PATH)) === 1;
            $this->asked += (int) $sale;
            if (! $sale) {   // Racket Club runs its other jobs behind a page: they are not what is counted
                $this->others[] = $r->method().' '.parse_url($r->url(), PHP_URL_PATH);

                return Http::response(['ok' => true, 'data' => []]);
            }
            if ($this->answer === null) {
                throw new ConnectionException('down');
            }
            [$status, $code, $message] = $this->answer;

            return $status === 200 ? Http::response(['ok' => true, 'batch_id' => 'B1', 'data' => ['batch_id' => 'B1']])
                // `available` last: Laravel's own text of this answer is cut before the reason
                : Http::response(['ok' => false, 'error' => ['code' => $code, 'message' => $message, 'variant_id' => 227, 'available' => 0]], $status);
        });
        Setting::put('stockkeeping.features', ['sale_returns']);
        $this->partialMock(TelegramNotifier::class)->shouldReceive('notifyAdmins')->andReturnUsing(function (string $text) {
            $this->told[] = $text;

            return $this->reached;
        });
        Cache::flush();
    }

    private function sale(string $number = 'T-1', int $daysOld = 0, array $attrs = []): IntegrationEvent
    {
        Order::create(['number' => $number, 'status' => 'paid', 'subtotal' => 1, 'shipping_cost' => 0, 'discount' => 0, 'total' => 1,
            'customer_name' => 'x', 'customer_phone' => '09120000000', 'paid_at' => now()->subDays($daysOld)]);
        $e = IntegrationEvent::create($attrs + ['type' => IntegrationEvent::TYPE_SALE_CREATED, 'status' => 'pending', 'available_at' => now(),
            'payload' => ['order_number' => $number, 'items' => [
                ['stockkeeping_variant_id' => 227, 'name' => 'کت <جین>', 'size' => 'M', 'color' => 'مشکی', 'quantity' => 1, 'unit_price' => 1],
                ['name' => 'شال', 'size' => '', 'color' => null, 'quantity' => 1, 'unit_price' => 1]]]]);
        $e->forceFill(['created_at' => now()->subDays($daysOld)])->save();

        return $e;
    }

    /** The five-minute job, with every row due. */
    private function job(int $times = 1): void
    {
        for ($i = 0; $i < $times; $i++) {
            IntegrationEvent::query()->update(['available_at' => now()->subMinute()]);
            Artisan::call('stockkeeping:flush');
        }
    }

    public function test_told_once_in_persian_and_not_again_after_a_deploy(): void
    {
        $sale = $this->sale();
        $this->job(2);
        $this->assertSame([], $this->told, 'not before the third no');
        $this->job();
        $this->assertCount(1, $this->told);
        foreach (['موجودی کافی نیست', '/admin/orders/T-1', 'کت &lt;جین&gt;، سایز M، مشکی', '(موجودی ۰، لازم ۱)', 'دوباره بفرستید'] as $part) {
            $this->assertStringContainsString($part, $this->told[0]);
        }
        $this->assertStringNotContainsString('HTTP', $this->told[0]);
        $this->assertSame('HTTP 409 out_of_stock: Item #1: only 0 left, requested 1', $sale->fresh()->last_error);
        for ($i = 0; $i < 3; $i++) {
            Cache::flush();   // what every deploy does
            $this->job();
        }
        $this->assertCount(1, $this->told);
    }

    public function test_one_list_an_hour_with_the_advice_that_fits(): void
    {
        $this->sale('T-1');
        $this->job(3);
        $this->answer = [400, 'bad_item', 'Item #2: variant_id or barcode required'];
        $this->sale('T-2');
        $this->sale('T-3');
        IntegrationEvent::where('payload->order_number', 'T-1')->update(['status' => 'dismissed']);
        $this->job(4);
        $this->assertCount(1, $this->told, 'the next message waits for the hour');
        $this->travel(61)->minutes();
        $this->job();
        $this->assertCount(2, $this->told);
        $this->assertStringContainsString('کالا به StoqS وصل نیست', $this->told[1]);
        $this->assertStringContainsString('T-2', $this->told[1]);
        $this->assertStringContainsString('T-3', $this->told[1]);
        $this->assertStringContainsString(': شال', $this->told[1]);
        $this->assertStringNotContainsString('موجودی کافی نیست', $this->told[1]);
        $this->assertStringNotContainsString('T-1<', $this->told[1]);
    }

    public function test_a_long_list_is_cut_and_nobody_is_told_twice(): void
    {
        for ($i = 1; $i <= 18; $i++) {
            $this->sale('N-'.$i);
        }
        $this->job(3);
        $this->assertCount(1, $this->told);
        $this->assertSame(15, substr_count($this->told[0], '<a href='));
        $this->assertStringContainsString('و ۳ مورد دیگر', $this->told[0]);
        $this->assertLessThan(4096, mb_strlen(strip_tags($this->told[0])));
        $this->travel(2)->hours();
        $this->job();
        $this->assertCount(1, $this->told);
    }

    public function test_told_again_only_when_nobody_got_it(): void
    {
        $this->sale();
        $this->reached = 0;
        $this->job(3);
        $this->reached = 1;
        $this->travel(61)->minutes();
        $this->job();
        $this->travel(61)->minutes();
        $this->job();
        $this->assertCount(2, $this->told);
    }

    public function test_an_old_refused_sale_never_takes_todays_stock_by_itself(): void
    {
        $sale = $this->sale('OLD-1', 2);
        $this->job(4);
        $this->travel(2)->days();
        $this->answer = [200, '', ''];   // the item is back in StoqS
        $before = $this->asked;
        $this->job(3);
        $this->assertSame($before, $this->asked, 'StoqS is not asked');
        $this->assertSame('dead', $sale->fresh()->status);
        $this->assertNull(Order::first()->stockkeeping_sale_id);

        $admin = $this->actingAs(User::factory()->create(['is_admin' => true]));
        $admin->post(route('admin.settings.integration.retry-outbox'))->assertSessionHas('success', fn ($m) => str_contains($m, '۱ سفارش قدیمی'));
        $this->assertSame($before, $this->asked, '«all» leaves the old ones');

        $admin->get(route('admin.settings.integration'))->assertOk()->assertSee('موجودی در StoqS کافی نیست')->assertSee(route('admin.orders.resend-stoqs', 'OLD-1'));
        $admin->get(route('admin.orders.show', 'OLD-1'))->assertOk()->assertSee('ارسال خودکار متوقف شد')->assertSee('موجودی در StoqS کافی نیست');
        $admin->post(route('admin.orders.resend-stoqs', 'OLD-1'));
        $this->assertGreaterThan($before, $this->asked, 'its own button sends it');
        $this->assertSame('sent', $sale->fresh()->status);
    }

    public function test_an_old_sale_that_waited_for_the_connection_or_the_subscription_still_goes(): void
    {
        $a = $this->sale('LINE-1');
        $b = $this->sale('SUB-1');
        $this->answer = null;
        $this->job(4);
        $this->assertSame([], $this->told, 'no answer is not a no');
        $this->answer = [403, 'subscription_read_only', 'x'];
        Cache::flush();   // the circuit breaker
        $this->job();
        $this->assertStringContainsString('اشتراک StoqS فعال نیست', $this->told[0]);
        $this->travel(9)->days();
        $this->answer = [200, '', ''];
        $this->job();
        $this->assertSame(['sent', 'sent'], [$a->fresh()->status, $b->fresh()->status]);
    }

    public function test_a_no_followed_by_an_outage_is_still_a_no(): void
    {
        $sale = $this->sale();
        $this->job(3);
        $this->answer = null;
        $this->job(2);
        $this->travel(4)->days();
        $this->answer = [200, '', ''];
        $this->job();
        $this->assertSame('dead', $sale->fresh()->status);
    }

    public function test_a_closed_month_first_and_a_real_no_later_is_told_again(): void
    {
        $sale = $this->sale();
        $this->answer = [400, 'month_closed', 'x'];
        $this->job(3);
        $this->assertStringContainsString('خودکار فرستاده می‌شوند', $this->told[0]);
        $this->travel(5)->days();
        $this->answer = [409, 'out_of_stock', 'Item #1: only 0 left, requested 1'];
        $this->job(2);
        $this->assertCount(2, $this->told);
        $this->assertStringContainsString('موجودی کافی نیست', $this->told[1]);
        $this->assertSame('dead', $sale->fresh()->status);
        $this->travel(1)->days();
        $this->job(2);
        $this->assertCount(2, $this->told);
    }

    public function test_a_closed_month_does_not_hide_that_the_order_was_refused(): void
    {
        $sale = $this->sale();
        $this->job(3);
        $this->answer = [400, 'month_closed', 'x'];
        $this->job();
        $this->assertSame('out_of_stock', $sale->fresh()->refusal);
        $this->travel(10)->days();
        $this->answer = [200, '', ''];
        $before = $this->asked;
        $this->job();
        $this->assertSame([$before, 'dead'], [$this->asked, $sale->fresh()->status]);
    }

    public function test_the_queue_goes_on_before_the_migration_has_run(): void
    {
        $first = $this->sale('A-1');
        $second = $this->sale('A-2');
        $migration = require database_path('migrations/2026_12_25_000000_add_refusal_to_integration_events.php');
        $migration->down();
        $this->job();
        $this->assertSame([1, 1], [(int) $first->fresh()->attempts, (int) $second->fresh()->attempts]);
        $this->assertSame('failed', $first->fresh()->status);
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $this->post(route('admin.orders.resend-stoqs', 'A-1'))->assertRedirect();
        $this->post(route('admin.settings.integration.retry-outbox'))->assertRedirect();
        $migration->up();
    }

    public function test_all_stops_the_old_ones_and_says_what_it_did(): void
    {
        $old = $this->sale('OLD-2');
        $this->job(3);
        $this->travel(4)->days();
        $new = $this->sale('NEW-2');
        $this->answer = [200, '', ''];
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $this->post(route('admin.settings.integration.retry-outbox'))
            ->assertSessionHas('success', fn ($m) => str_contains($m, '0 در صف') || str_contains($m, '۰ در صف'));
        $this->assertSame(['dead', 'sent'], [$old->fresh()->status, $new->fresh()->status]);
    }

    public function test_a_cancel_in_a_closed_month_goes_when_the_month_is_open(): void
    {
        $client = $this->mock(\App\Services\StockKeeping\StockKeepingClient::class)->shouldIgnoreMissing([]);
        $open = false;
        $client->shouldReceive('returnSale')->andReturnUsing(function () use (&$open) {
            return $open ? ['ok' => true] : ['ok' => false, 'error' => ['code' => 'month_closed', 'message' => 'closed']];
        });
        $row = $this->sale('C-1', 0, ['type' => IntegrationEvent::TYPE_SALE_RETURNED,
            'payload' => ['sale_ref' => 'C-1', 'return_id' => 'CANCEL-C-1', 'kind' => 'full', 'reason' => 'cancel', 'order_number' => 'C-1']]);
        $this->job(3);
        $this->assertSame('failed', $row->fresh()->status);
        $this->assertStringContainsString('ماه جاری در StoqS بسته است', $this->told[0]);
        $this->travel(9)->days();
        $open = true;
        $this->job();
        $this->assertSame('sent', $row->fresh()->status);
    }

    public function test_the_migration_keeps_old_refusals_quiet_and_stopped(): void
    {
        $cut = "HTTP request returned status code 409:\n".'{"ok":false,"error":{"code":"out_of_stock","message":"Item #1: only 0 left, requested 1","variant_id":227,"available":0} (truncated...)';
        $rows = [
            'told' => $this->sale('M-1', 150, ['status' => 'failed', 'attempts' => 900, 'last_error' => $cut]),
            'new' => $this->sale('M-2', 0, ['status' => 'failed', 'attempts' => 1, 'last_error' => $cut]),
            'html' => $this->sale('M-3', 9, ['status' => 'failed', 'attempts' => 9, 'last_error' => 'HTTP request returned status code 403: <html>']),
            'line' => $this->sale('M-4', 9, ['status' => 'failed', 'attempts' => 9, 'last_error' => 'cURL error 28: timed out']),
            'limit' => $this->sale('M-5', 9, ['status' => 'failed', 'attempts' => 9, 'last_error' => "HTTP request returned status code 429:\n".'{"error":{"code":"rate_limited"}}']),
            'outage' => $this->sale('M-7', 150, ['status' => 'failed', 'attempts' => 900, 'last_error' => 'cURL error 28: timed out']),
            'key' => $this->sale('M-8', 150, ['status' => 'failed', 'attempts' => 900, 'last_error' => 'HTTP request returned status code 401: x']),
            'again' => $this->sale('M-9', 9, ['status' => 'failed', 'attempts' => 9, 'last_error' => 'HTTP 409 out_of_stock: Item #1: x']),
            'return' => $this->sale('M-6', 9, ['type' => IntegrationEvent::TYPE_SALE_RETURNED, 'status' => 'dead', 'attempts' => 1, 'last_error' => 'over_return: x']),
        ];
        $migration = require database_path('migrations/2026_12_25_000000_add_refusal_to_integration_events.php');
        $migration->down();
        $this->assertFalse(Schema::hasColumn('integration_events', 'refusal'));
        $migration->up();
        $got = array_map(fn ($e) => [($r = DB::table('integration_events')->find($e->id))->refusal, $r->refusal_told_at !== null], $rows);
        $this->assertSame(['told' => ['out_of_stock', true], 'new' => ['out_of_stock', false], 'html' => ['http_403', true],
            'line' => [null, false], 'limit' => [null, false], 'outage' => ['refused', false], 'key' => [null, false],
            'again' => ['out_of_stock', true], 'return' => ['over_return', true]], $got);

        IntegrationEvent::whereNotIn('id', [$rows['told']->id])->delete();
        $this->answer = [200, '', ''];
        $this->job();
        $this->assertSame(0, $this->asked);
        $this->assertSame('dead', $rows['told']->fresh()->status);
        $this->assertSame([], $this->told);
    }
}
