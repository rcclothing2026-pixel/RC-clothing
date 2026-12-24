<?php

namespace Tests\Feature;

use App\Models\OutletItem;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** price.changed: a new StoqS price is on the site at once, by the same rules as the hourly import. */
class StoqsPriceChangedTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'price-changed-secret';

    protected function setUp(): void
    {
        parent::setUp();
        config(['stockkeeping.webhook_secret' => self::SECRET, 'scout.driver' => null]);
    }

    private function product(array $attrs = []): Product
    {
        $p = Product::create($attrs + ['name' => 'راکت', 'slug' => 'racket-1', 'price' => 1_000_000, 'stockkeeping_id' => '1', 'is_active' => true]);
        foreach (['1001' => 'S', '1002' => 'M'] as $sku => $size) {
            ProductVariant::create(['product_id' => $p->id, 'sku' => (string) $sku, 'size' => $size, 'stock_qty' => 3, 'is_active' => true]);
        }

        return $p;
    }

    private function change(int $base, ?int $sizeM = null, int $pid = 1, ?string $at = null, array $extra = []): void
    {
        $row = $extra + ['product_id' => $pid, 'name' => 'نام دیگر', 'base_price' => $base, 'price' => $base, 'active' => true, 'sale_price' => null, 'variants' => [
            ['variant_id' => 11, 'barcode' => '1001', 'size' => 'S', 'active' => true, 'price' => $base],
            ['variant_id' => 12, 'barcode' => '1002', 'size' => 'M', 'active' => true, 'price' => $sizeM ?? $base],
        ]];
        $raw = json_encode(['event' => 'price.changed', 'event_id' => bin2hex(random_bytes(8)), 'brand_id' => 2,
            'occurred_at' => $at ?? now()->toAtomString(), 'data' => ['count' => 1, 'products' => [$row]]]);
        $this->call('POST', '/webhooks/stoqs', [], [], [], ['CONTENT_TYPE' => 'application/json',
            'HTTP_X_STOQS_SIGNATURE' => 'sha256='.hash_hmac('sha256', $raw, self::SECRET)], $raw)->assertOk();
    }

    public function test_the_price_changes_and_nothing_else_does(): void
    {
        $p = $this->product();
        $this->change(1_200_000, 1_300_000);
        $p->refresh();
        $this->assertSame([1_200_000, 'راکت', 'racket-1'], [(int) $p->price, $p->name, $p->slug]);
        $this->assertSame([null, 1_300_000], $p->variants()->orderBy('sku')->get()->map(fn ($v) => $v->price === null ? null : (int) $v->price)->all());

        $this->change(1_200_000);
        $this->assertNull($p->variants()->where('sku', '1002')->value('price'));
    }

    public function test_the_shops_outlet_stays_on_top(): void
    {
        $p = $this->product();
        OutletItem::create(['product_id' => $p->id, 'percent' => 20, 'is_active' => true]);
        $this->change(2_000_000);
        $p->refresh();
        $this->assertSame([1_600_000, 2_000_000], [(int) $p->price, (int) $p->compare_at_price]);
    }

    public function test_a_product_kept_by_hand_or_not_here_is_left_alone(): void
    {
        $p = $this->product(['stoqs_sync_mode' => 'manual']);
        $this->change(1_500_000);
        $this->assertSame(1_000_000, (int) $p->fresh()->price);

        $this->change(1_500_000, null, 99, null, ['variants' => []]);
        $this->assertSame(1, Product::count());

        $p->forceFill(['stoqs_sync_mode' => 'auto'])->save();
        $this->change(0);
        $this->assertSame(1_000_000, (int) $p->fresh()->price);
    }

    public function test_an_older_message_does_not_bring_the_old_price_back(): void
    {
        $p = $this->product();
        $this->change(1_400_000);
        $this->change(1_100_000, null, 1, now()->subMinutes(5)->toAtomString());
        $this->assertSame(1_400_000, (int) $p->fresh()->price);
    }
}
