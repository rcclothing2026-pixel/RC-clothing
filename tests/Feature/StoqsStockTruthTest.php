<?php

namespace Tests\Feature;

use App\Models\IntegrationEvent;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\ReturnRequest;
use App\Models\Setting;
use App\Models\User;
use App\Services\StockKeeping\CatalogImporter;
use App\Services\StockKeeping\StockKeepingClient;
use App\Services\StockKeeping\StockKeepingReporter;
use App\Services\Telegram\TelegramNotifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The shop's stock and StoqS's stay the same: cancels and returns are kept until StoqS takes them,
 * each order is undone once, colours merged into one product do not hide each other, and a stock
 * message counts only for the locations this site sells from.
 */
class StoqsStockTruthTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'stock-truth-secret';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'stockkeeping.enabled' => true, 'stockkeeping.base_url' => 'https://stoqs.test', 'stockkeeping.api_key' => 'k',
            'stockkeeping.webhook_secret' => self::SECRET, 'stockkeeping.locations' => ['warehouse:1'],
            'stockkeeping.fulfillment_location' => 'warehouse:1', 'app.url' => 'https://shop.test', 'scout.driver' => null,
        ]);
        Http::preventStrayRequests();
        Setting::put('stockkeeping.features', ['sale_returns']);
        Cache::flush();
    }

    private function product(): Product
    {
        $p = Product::create(['name' => 'کت', 'slug' => 'coat', 'price' => 1000, 'stockkeeping_id' => '11', 'is_active' => true]);
        ProductVariant::create(['product_id' => $p->id, 'sku' => '1001', 'size' => 'M', 'stock_qty' => 10, 'is_active' => true, 'stockkeeping_variant_id' => 11]);

        return $p;
    }

    private function order(Product $p, int $qty = 1, string $number = 'T-1'): Order
    {
        $o = Order::create(['number' => $number, 'status' => 'paid', 'subtotal' => 1, 'shipping_cost' => 0, 'discount' => 0, 'total' => 1,
            'customer_name' => 'x', 'customer_phone' => '09120000000', 'paid_at' => now()]);
        $v = $p->variants()->first();
        OrderItem::create(['order_id' => $o->id, 'product_id' => $p->id, 'product_variant_id' => $v->id, 'name' => 'x', 'size' => 'M', 'sku' => $v->sku,
            'stockkeeping_variant_id' => $v->stockkeeping_variant_id, 'unit_price' => 1, 'quantity' => $qty, 'line_total' => $qty]);

        return $o->fresh();
    }

    private function saleRow(Order $o, string $status): IntegrationEvent
    {
        return IntegrationEvent::create(['type' => IntegrationEvent::TYPE_SALE_CREATED, 'status' => $status, 'available_at' => now(),
            'payload' => ['order_number' => $o->number, 'external_ref' => $o->number, 'items' => [['variant_id' => 11, 'quantity' => 1]]]]);
    }

    private function admin(): static
    {
        return $this->actingAs(User::factory()->create(['is_admin' => true]));
    }

    private function stock(): int
    {
        return (int) ProductVariant::where('sku', '1001')->value('stock_qty');
    }

    private function returnsSent(): int
    {
        return Http::recorded(fn (Request $r) => str_ends_with($r->url(), 'sales/returns'))->count();
    }

    private function webhook(string $event, array $data): void
    {
        $raw = json_encode(['event' => $event, 'event_id' => (string) \Illuminate\Support\Str::uuid(), 'brand_id' => 2, 'occurred_at' => now()->toAtomString(), 'data' => $data]);
        $this->call('POST', '/webhooks/stoqs', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_STOQS_EVENT' => $event,
            'HTTP_X_STOQS_SIGNATURE' => 'sha256='.hash_hmac('sha256', $raw, self::SECRET)], $raw)->assertOk();
    }

    private function colour(int $id, array $variants, bool $active = true): array
    {
        return ['product_id' => $id, 'name' => 'تیشرت', 'base_price' => 500, 'price' => 500, 'active' => $active,
            'variants' => array_map(fn ($v) => ['variant_id' => $v, 'barcode' => 'B'.$v, 'size' => 'M', 'active' => true], $variants)];
    }

    private function live(): array
    {
        return ProductVariant::where('is_active', true)->orderBy('sku')->pluck('sku')->all();
    }

    public function test_a_cancel_stoqs_did_not_hear_is_sent_again(): void
    {
        $up = false;
        Http::fake(function () use (&$up) {
            return $up ? Http::response(['ok' => true], 201) : throw new ConnectionException('down');
        });
        $o = $this->order($this->product(), 2);
        $this->saleRow($o, 'sent');
        $this->admin()->patch(route('admin.orders.status', $o), ['status' => 'canceled'])->assertRedirect();

        $row = IntegrationEvent::where('type', IntegrationEvent::TYPE_SALE_RETURNED)->sole();
        $this->assertSame('failed', $row->status);
        $this->assertSame(12, $this->stock());

        $up = true;
        $row->update(['available_at' => now()->subMinute()]);
        Cache::flush();
        app(StockKeepingReporter::class)->flushPending();
        $this->assertSame('sent', $row->fresh()->status);
        $this->assertSame(12, $this->stock(), 'the shop count moves once');
    }

    public function test_an_order_cancelled_before_its_sale_went_out_is_never_sent(): void
    {
        Http::fake(['*' => Http::response(['ok' => true], 201)]);
        $o = $this->order($this->product());
        $sale = $this->saleRow($o, 'pending');
        $this->admin()->patch(route('admin.orders.status', $o), ['status' => 'canceled'])->assertRedirect();
        app(StockKeepingReporter::class)->flushPending();

        $this->assertSame('dismissed', $sale->fresh()->status);
        $this->assertCount(0, Http::recorded(fn (Request $r) => str_ends_with($r->url(), '/sales')));
        $this->assertSame(11, $this->stock());
    }

    public function test_the_bulk_change_puts_stock_back_once(): void
    {
        Http::fake(['*' => Http::response(['ok' => true], 201)]);
        $o = $this->order($this->product(), 3);
        $this->saleRow($o, 'sent');
        $this->admin();
        $this->post(route('admin.orders.bulk'), ['status' => 'canceled', 'ids' => [$o->id]])->assertRedirect();
        $this->post(route('admin.orders.bulk'), ['status' => 'canceled', 'ids' => [$o->id]])->assertRedirect();
        $this->patch(route('admin.orders.status', $o), ['status' => 'canceled'])->assertRedirect();

        $this->assertSame(13, $this->stock());
        $this->assertSame(1, $this->returnsSent());
    }

    public function test_a_return_marked_received_twice_counts_once_and_waits_for_its_sale(): void
    {
        Http::fake(['*' => Http::response(['ok' => true], 201)]);
        $o = $this->order($this->product(), 2);
        $sale = $this->saleRow($o, 'failed');
        $ret = ReturnRequest::create(['order_id' => $o->id, 'status' => 'requested', 'reason' => 't',
            'items' => [['product_variant_id' => $o->items->first()->product_variant_id, 'sku' => '1001', 'stockkeeping_variant_id' => 11, 'quantity' => 1, 'name' => 'x']]]);
        $this->admin();
        $this->patch(route('admin.returns.update', $ret), ['status' => 'received'])->assertRedirect();
        $this->patch(route('admin.returns.update', $ret), ['status' => 'received'])->assertRedirect();

        $this->assertSame(11, $this->stock());
        $this->assertSame(0, $this->returnsSent(), 'StoqS does not have the sale yet');
        $row = IntegrationEvent::where('type', IntegrationEvent::TYPE_SALE_RETURNED)->sole();
        $sale->update(['status' => 'sent']);
        $row->update(['available_at' => now()->subMinute()]);
        app(StockKeepingReporter::class)->flushPending();
        $this->assertSame(1, $this->returnsSent());
        $this->assertSame('sent', $row->fresh()->status);
    }

    public function test_a_refused_sale_tells_the_managers_once_and_then_is_asked_daily(): void
    {
        Http::fake(['*' => Http::response(['ok' => false, 'error' => ['code' => 'bad']], 422)]);
        $this->mock(TelegramNotifier::class)->shouldReceive('notifyAdmins')->once();
        $sale = $this->saleRow($this->order($this->product()), 'pending');
        $reporter = app(StockKeepingReporter::class);
        for ($i = 1; $i <= 12; $i++) {
            $reporter->deliver($sale->fresh());
        }
        $this->assertSame('failed', $sale->fresh()->status);
        $this->assertTrue($sale->fresh()->available_at->gt(now()->addHours(23)));
        $this->assertNotSame('open', Cache::get('stockkeeping:cb:status'));
        $this->assertCount(24, Http::recorded(), 'asked every time (twice each): a refusal never cuts the other orders off');
    }

    public function test_colours_merged_into_one_product_keep_each_others_sizes(): void
    {
        $in = app(CatalogImporter::class);
        $in->importProduct($this->colour(21, [211, 212]));
        $p = $in->importProduct($this->colour(22, [221]));
        $this->assertSame(1, Product::count());
        $this->assertSame(['B211', 'B212', 'B221'], $this->live());

        ProductVariant::where('sku', 'B212')->delete();                     // StoqS dropped one size (the full import prunes it)
        $in->importProduct($this->colour(21, [211]));

        $this->webhook('product.unpublished', ['product_id' => 22]);        // the second colour leaves
        $this->assertSame(['B211'], $this->live());
        $this->assertTrue((bool) $p->fresh()->is_active);

        $in->importProduct($this->colour(22, [221]));
        $this->webhook('product.unpublished', ['product_id' => 21]);        // the first (primary) colour leaves
        $this->assertSame(['B221'], $this->live());
        $this->assertTrue((bool) $p->fresh()->is_active);

        $in->importProduct($this->colour(22, [221], false));                // and the last one is archived
        $this->assertFalse((bool) $p->fresh()->is_active);
        $in->importProduct($this->colour(22, [221]));
        $this->assertTrue((bool) $p->fresh()->is_active);
        $this->assertSame(['B221'], $this->live());
    }

    public function test_an_archived_colour_takes_only_its_own_sizes_and_a_single_product_goes_whole(): void
    {
        $in = app(CatalogImporter::class);
        $in->importProduct($this->colour(21, [211]));
        $p = $in->importProduct($this->colour(22, [221]));
        $in->importProduct($this->colour(21, [211], false));
        $this->assertTrue((bool) $p->fresh()->is_active);
        $this->assertSame(['B221'], $this->live());

        $one = $this->product();
        $this->webhook('product.unpublished', ['product_id' => 11]);
        $this->assertFalse((bool) $one->fresh()->is_active);
        $this->assertTrue((bool) $one->variants()->first()->is_active, 'as before: the sizes wait for it to come back');
    }

    public function test_a_stock_message_counts_only_for_this_sites_locations(): void
    {
        $this->product();
        $at = fn (string $type, int $id, array $d) => $this->webhook('stock.changed', $d + ['barcode' => '1001', 'variant_id' => 11, 'location_type' => $type, 'location_id' => $id]);

        $at('shop', 4, ['delta' => -1, 'new_stock' => 2]);
        $this->assertSame(10, $this->stock(), 'another shop');
        $this->webhook('stock.changed', ['barcode' => '1001', 'warehouse_id' => 9, 'delta' => -1, 'new_stock' => 2]);
        $this->assertSame(10, $this->stock(), 'another warehouse');
        $at('warehouse', 1, ['delta' => -1, 'new_stock' => 7]);
        $this->assertSame(7, $this->stock(), 'the one location: its count');
        $this->webhook('stock.changed', ['variant_id' => 11, 'warehouse_id' => 1, 'delta' => 1, 'new_stock' => 8]);
        $this->assertSame(8, $this->stock(), 'a message without a barcode');

        config(['stockkeeping.locations' => ['warehouse:1', 'shop:4']]);
        $at('shop', 4, ['delta' => -1, 'new_stock' => 2]);
        $this->assertSame(7, $this->stock(), 'two locations: the change, not one location\'s count');

        config(['stockkeeping.locations' => []]);
        $at('shop', 5, ['delta' => 2, 'new_stock' => 40]);
        $this->assertSame(9, $this->stock(), 'locations unknown: the change');
        Cache::put('stockkeeping:locations', ['warehouse:1' => 'انبار'], 600);
        $at('shop', 5, ['delta' => 2, 'new_stock' => 40]);
        $this->assertSame(9, $this->stock(), 'the key sees only the warehouse');
        $this->webhook('stock.changed', ['barcode' => '1001', 'new_stock' => 3]);
        $this->assertSame(3, $this->stock(), 'only a count was sent');
    }

    public function test_a_withdrawn_colour_stays_away_when_the_other_comes_back(): void
    {
        $in = app(CatalogImporter::class);
        $in->importProduct($this->colour(21, [211]));
        $p = $in->importProduct($this->colour(22, [221]));
        $this->webhook('product.unpublished', ['product_id' => 22]);
        $in->importProduct($this->colour(21, [211], false));   // the last one is archived
        $this->assertFalse((bool) $p->fresh()->is_active);
        $in->importProduct($this->colour(22, [221]));
        $this->assertTrue((bool) $p->fresh()->is_active);
        $this->assertSame(['B221'], $this->live());

        $in->importProduct($this->colour(21, [211]));
        $this->assertSame(['B211', 'B221'], $this->live(), 'published again');
    }

    public function test_a_product_withdrawn_alone_does_not_return_with_a_new_colour(): void
    {
        $in = app(CatalogImporter::class);
        $in->importProduct($this->colour(21, [211]));
        $this->webhook('product.unpublished', ['product_id' => 21]);
        $p = $in->importProduct($this->colour(22, [221]));
        $this->assertTrue((bool) $p->fresh()->is_active);
        $this->assertSame(['B221'], $this->live());

        $this->webhook('product.unpublished', ['product_id' => 22]);
        $this->assertFalse((bool) $p->fresh()->is_active);
        $in->importProduct($this->colour(21, [211]));
        $this->assertSame(['B211'], $this->live());
    }

    public function test_a_price_set_back_here_after_a_stoqs_change_is_sent(): void
    {
        $in = app(CatalogImporter::class);
        $p = $in->importProduct($this->colour(21, [211]));
        $text = $p->fresh()->stoqs_meta['p'][21]['base']['name'];
        $this->webhook('price.changed', ['count' => 1, 'products' => [['base_price' => 700, 'price' => 700, 'sale_price' => null] + $this->colour(21, [211])]]);
        $p = Product::find($p->id);
        $this->assertSame(700, (int) $p->price);
        $this->assertSame([700, $text], [(int) $p->stoqs_meta['p'][21]['base']['base_price'], $p->stoqs_meta['p'][21]['base']['name']]);

        $sent = [];
        Http::fake(function (Request $r) use (&$sent) {
            $sent[] = $r->method().' '.$r->body();

            return Http::response(['ok' => true, 'product' => []], 200);
        });
        $before = \App\Services\StockKeeping\StoqsContent::snapshot($p);
        $p->update(['price' => 500]);
        \App\Services\StockKeeping\StoqsContent::captureEdit($p, $before);
        $this->assertNotEmpty(array_filter($sent, fn ($s) => str_starts_with($s, 'PATCH') && str_contains($s, '500')), implode("\n", $sent));
    }

    public function test_the_refusal_is_told_after_an_outage_too(): void
    {
        $down = true;
        Http::fake(function () use (&$down) {
            return $down ? throw new ConnectionException('down') : Http::response(['ok' => false, 'error' => ['code' => 'sku_not_found']], 422);
        });
        $told = 0;
        $this->mock(TelegramNotifier::class)->shouldReceive('notifyAdmins')->andReturnUsing(function () use (&$told) {
            return ++$told;
        });
        $sale = $this->saleRow($this->order($this->product()), 'pending');
        $try = fn () => app(StockKeepingReporter::class)->deliver($sale->fresh());
        for ($i = 0; $i < 3; $i++) {
            $try();
        }
        $this->assertSame(0, $told);
        $down = false;
        Cache::flush();
        for ($i = 0; $i < 9; $i++) {
            $try();
        }
        $this->assertSame(1, $told);
    }

    public function test_a_colour_missing_from_the_full_import_does_not_return_with_another(): void
    {
        config(['stockkeeping.import_in_stock_only' => false]);
        $feed = [$this->colour(21, [211]), ['name' => 'شلوار'] + $this->colour(30, [301])];
        $client = $this->mock(\App\Services\StockKeeping\StockKeepingClient::class)->shouldIgnoreMissing([]);
        $client->shouldReceive('catalog')->andReturnUsing(function () use (&$feed) {
            return $feed;
        });
        $this->artisan('stockkeeping:catalog', ['--full' => true]);
        $this->assertSame(['B211', 'B301'], $this->live());

        $feed = [['name' => 'شلوار'] + $this->colour(30, [301])];   // the shirt is gone
        $this->artisan('stockkeeping:catalog', ['--full' => true]);
        $shirt = Product::where('stockkeeping_id', '21')->first();
        $this->assertFalse((bool) $shirt->is_active);

        app(CatalogImporter::class)->importProduct($this->colour(22, [221]));   // another colour of it
        $this->assertTrue((bool) $shirt->fresh()->is_active);
        $this->assertSame(['B221', 'B301'], $this->live());

        $feed[] = $this->colour(21, [211]);
        $feed[] = $this->colour(22, [221]);
        $this->artisan('stockkeeping:catalog', ['--full' => true]);
        $this->assertSame(['B211', 'B221', 'B301'], $this->live(), 'back in the feed');
    }
}
