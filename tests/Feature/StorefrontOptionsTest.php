<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Every option the page builder offers must still change what the shopper sees. */
class StorefrontOptionsTest extends TestCase
{
    use RefreshDatabase;

    private Category $category;

    protected function setUp(): void
    {
        parent::setUp();
        $this->category = Category::create(['name' => 'c', 'slug' => 'c-opt', 'is_active' => true]);
    }

    private function product(string $slug, int $stock, bool $bundle = false): Product
    {
        $p = Product::create(['category_id' => $this->category->id, 'name' => $slug, 'slug' => $slug, 'price' => 100, 'is_active' => true, 'is_bundle' => $bundle]);
        $p->variants()->create(['sku' => $slug, 'size' => 'M', 'stock_qty' => $stock, 'is_active' => true]);

        return $p;
    }

    public function test_hero_options_change_the_block(): void
    {
        $html = fn (array $d, array $slide = []) => view('blocks.editorial_hero', ['data' => $d + [
            'slides' => [$slide + ['image' => '/img/x.jpg', 'title' => 'T', 'cta_text' => 'Go', 'cta_link' => '/shop']],
        ]])->render();

        $this->assertStringContainsString('linear-gradient', $html(['overlay' => 'soft']));
        $this->assertStringNotContainsString('linear-gradient', $html(['overlay' => 'none']));
        $this->assertStringContainsString('78%', $html(['overlay' => 'strong']));
        $this->assertStringContainsString('min-height: 110vh;', $html(['height' => 'custom', 'height_custom' => 110]));
        $this->assertStringNotContainsString('max-md:max-h', $html(['height' => 'natural']));
        $this->assertStringContainsString('underline-offset-8', $html([], ['cta_style' => 'underline']));
        $this->assertStringContainsString('btn-primary', $html([]));
    }

    public function test_category_tile_columns_and_borrowed_photo(): void
    {
        $this->product('old', 1)->images()->create(['path' => '/img/old.jpg', 'position' => 0]);
        $new = $this->product('new', 1);
        $new->forceFill(['created_at' => now()->addDay()])->save();
        $new->images()->create(['path' => '/img/new.jpg', 'position' => 0]);

        $html = view('blocks.category_tiles', ['data' => ['ref' => 'c-opt', 'columns_mobile' => '4', 'columns_desktop' => '7']])->render();
        $this->assertStringContainsString('class="grid gap-3 md:gap-4 grid-cols-4 ', $html);
        $this->assertStringContainsString('lg:grid-cols-7', $html);
        $this->assertStringContainsString('/img/new.jpg', $html);
        $this->assertStringNotContainsString('/img/old.jpg', $html);
        $this->assertStringContainsString('data-marquee-next', view('blocks.category_tiles', ['data' => ['ref' => 'c-opt', 'layout' => 'marquee']])->render());
    }

    public function test_tile_photos_do_not_cost_a_query_per_category(): void
    {
        $count = function (): int {
            \DB::flushQueryLog();
            \DB::enableQueryLog();
            \App\Support\Blocks\BlockData::withPhotos(Category::all())->each->tilePhoto();

            return count(\DB::getQueryLog());
        };
        $this->product('one', 1)->images()->create(['path' => '/img/1.jpg', 'position' => 0]);
        $before = $count();
        foreach (['b', 'c', 'd'] as $slug) {
            $this->category = Category::create(['name' => $slug, 'slug' => $slug, 'is_active' => true]);
            $this->product('p-'.$slug, 1)->images()->create(['path' => "/img/$slug.jpg", 'position' => 0]);
        }
        $this->assertSame($before, $count());
    }

    public function test_an_unfinished_image_is_checked_again_soon(): void
    {
        \Storage::fake('public');
        $this->assertNull(\App\Support\ImageOptimizer::srcsetFor('/storage/pages/late.jpg'));
        \Storage::disk('public')->put('pages/late.jpg.600.webp', 'x');
        $this->travel(6)->minutes();
        $this->assertStringContainsString('600w', (string) \App\Support\ImageOptimizer::srcsetFor('/storage/pages/late.jpg'));
    }

    public function test_in_stock_filter_counts_a_bundle_by_its_children(): void
    {
        $child = $this->product('child', 2);
        $empty = $this->product('empty', 0);
        $kit = $this->product('kit', 0, true);
        $kit->bundleItems()->create(['product_variant_id' => $child->variants->first()->id, 'quantity' => 2]);
        $short = $this->product('kit-short', 0, true);
        $short->bundleItems()->create(['product_variant_id' => $child->variants->first()->id, 'quantity' => 3]);

        $slugs = $this->get('/shop?in_stock=1')->assertOk()->viewData('products')->pluck('slug')->sort()->values()->all();
        $this->assertSame(['child', 'kit'], $slugs);
        $this->assertNotContains($empty->slug, $slugs);
    }

    public function test_category_chips_keep_the_other_filters(): void
    {
        $this->product('a', 1);
        $html = html_entity_decode($this->get('/shop?size=M&sort=price_asc&page=1')->assertOk()->getContent());

        $this->assertStringContainsString(route('shop.index', ['category' => 'c-opt', 'size' => 'M', 'sort' => 'price_asc']), $html);
    }
}
