<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Tests\TestCase;

/** The shop's search on a host without a search server (SCOUT_DRIVER=database). */
class ProductSearchTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['scout.driver' => 'database']);
        $category = Category::create(['name' => 'لباس', 'slug' => 'cat', 'is_active' => true]);
        foreach (['coat' => 'کت جین', 'scarf' => 'شال پشمی', 'hidden' => 'کت قدیمی'] as $slug => $name) {
            Product::create(['name' => $name, 'slug' => $slug, 'price' => 1000000, 'category_id' => $category->id, 'is_active' => $slug !== 'hidden'])
                ->variants()->create(['sku' => 'SKU-'.$slug, 'size' => 'M', 'stock_qty' => 3, 'is_active' => true]);
        }
        Exceptions::fake();
    }

    public function test_the_shop_page_and_the_suggestions_find_products_without_an_error(): void
    {
        $this->get('/shop?q='.urlencode('کت'))->assertOk()->assertSee('کت جین')->assertDontSee('کت قدیمی')->assertDontSee('شال پشمی');
        $this->get('/shop?q=SKU-scarf')->assertOk()->assertSee('شال پشمی')->assertDontSee('کت جین');
        $found = $this->getJson(route('shop.suggest', ['q' => 'کت']))->assertOk()->json();
        $this->assertSame(['کت جین'], array_column($found, 'name'));
        $this->getJson(route('shop.suggest', ['q' => 'nothing-like-this']))->assertOk()->assertExactJson([]);
        Exceptions::assertNothingReported();
    }

    public function test_a_search_server_that_is_down_is_still_reported_and_the_shop_still_finds(): void
    {
        config(['scout.driver' => 'meilisearch', 'scout.meilisearch.host' => 'http://127.0.0.1:1']);
        $this->get('/shop?q='.urlencode('کت'))->assertOk()->assertSee('کت جین');
        Exceptions::assertReportedCount(1);
    }
}
