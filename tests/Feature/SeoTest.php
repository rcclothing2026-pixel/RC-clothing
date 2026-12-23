<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Page;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductVariant;
use App\Models\ShippingMethod;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SeoTest extends TestCase
{
    use RefreshDatabase;

    private Category $category;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        config(['scout.driver' => 'collection']);

        $this->category = Category::create(['name' => 'تی‌شرت', 'slug' => 'tee', 'is_active' => true]);
        $this->product = $this->makeProduct('tee-one');
    }

    private function makeProduct(string $slug): Product
    {
        $p = Product::create(['name' => $slug.' <name> & co', 'slug' => $slug, 'summary' => 'خلاصه محصول', 'price' => 500_000,
            'category_id' => $this->category->id, 'is_active' => true]);
        $p->categories()->sync([$this->category->id]);
        ProductVariant::create(['product_id' => $p->id, 'size' => 'L', 'price' => 500_000, 'stock_qty' => 3, 'is_active' => true]);
        ProductImage::create(['product_id' => $p->id, 'path' => "/img/$slug-a.jpg", 'position' => 0]);
        ProductImage::create(['product_id' => $p->id, 'path' => "/img/$slug-b.jpg", 'position' => 1]);

        return $p;
    }

    private function canonical(string $html): string
    {
        preg_match('/<link rel="canonical" href="([^"]*)"/', $html, $m);
        preg_match('/<meta property="og:url" content="([^"]*)"/', $html, $og);
        $this->assertSame($m[1], $og[1]);

        return html_entity_decode($m[1]);
    }

    /** @return array<string, array> every JSON-LD block of the page, by @type */
    private function jsonLd(string $html): array
    {
        preg_match_all('#<script type="application/ld\+json">(.*?)</script>#s', $html, $m);
        $out = [];
        foreach ($m[1] as $json) {
            $data = json_decode(trim($json), true, 512, JSON_THROW_ON_ERROR);
            $out[$data['@type']] = $data;
        }

        return $out;
    }

    private function page(string $url): string
    {
        return $this->get($url)->assertOk()->getContent();
    }

    public function test_canonical_keeps_only_listing_keys(): void
    {
        $shop = route('shop.index');
        $this->assertSame($shop.'?category=tee', $this->canonical($this->page('/shop?utm_source=x&size=L&category=tee&page=1')));
        $this->assertSame($shop, $this->canonical($this->page('/shop?sort=price_asc&q=')));
        foreach (range(1, 12) as $i) {
            $this->makeProduct("tee-more-$i");
        }
        $this->assertSame($shop.'?category=tee&page=2', $this->canonical($this->page('/shop?page=2&category=tee')));
        $this->assertSame(route('product.show', $this->product), $this->canonical($this->page('/product/tee-one?utm=1')));
        $this->assertSame(route('page', 'about'), $this->canonical($this->page('/page/about?ref=1')));
        $this->assertSame(route('contact'), $this->canonical($this->page('/contact?x=1')));
    }

    public function test_canonical_drops_index_php(): void
    {
        $expected = url('/contact'); // before the call: url() follows the last request
        $html = $this->call('GET', '/index.php/contact', server: ['SCRIPT_NAME' => '/index.php', 'SCRIPT_FILENAME' => public_path('index.php')])
            ->assertOk()->getContent();
        $this->assertSame($expected, $this->canonical($html));
    }

    public function test_english_pages_canonicalise_to_english_with_reciprocal_hreflang(): void
    {
        $fa = route('product.show', $this->product);
        $alternates = [
            '<link rel="alternate" hreflang="fa" href="'.$fa.'">',
            '<link rel="alternate" hreflang="en" href="'.$fa.'?lang=en">',
            '<link rel="alternate" hreflang="x-default" href="'.$fa.'">',
        ];

        foreach (['en' => $fa.'?lang=en', 'fa' => $fa] as $lang => $canonical) {
            $html = $this->page('/product/tee-one?utm=1&lang='.$lang);
            $this->assertSame($canonical, $this->canonical($html));
            foreach ($alternates as $tag) {
                $this->assertStringContainsString($tag, $html);
            }
        }

        $this->assertSame(route('shop.index').'?category=tee&lang=en', $this->canonical($this->page('/shop?lang=en&category=tee&utm=1')));
        $this->assertSame(url('/').'/?lang=en', $this->canonical($this->page('/?lang=en')));
    }

    public function test_noindex_on_filtered_and_empty_listings_only(): void
    {
        Category::create(['name' => 'خالی', 'slug' => 'empty', 'is_active' => true]);
        $robots = '<meta name="robots" content="noindex,follow">';

        foreach (['q=tee', 'sort=popular', 'min=1', 'max=900000', 'size=L', 'in_stock=1', 'category=empty'] as $query) {
            $this->get('/shop?'.$query)->assertOk()->assertSee($robots, false);
        }
        foreach (['/shop', '/shop?category=tee', '/shop?min=&max=', '/product/tee-one'] as $url) {
            $this->get($url)->assertOk()->assertDontSee($robots, false);
        }
    }

    public function test_unknown_listings_and_pages_past_the_end_are_404(): void
    {
        Category::create(['name' => 'off', 'slug' => 'off', 'is_active' => false]);
        \App\Models\Collection::create(['name' => 'off', 'slug' => 'off', 'is_active' => false]);

        config(['campaigns.shelves.ended' => ['name' => 'x', 'from' => '2020-01-01', 'to' => '2020-01-02']]);

        // Existed once and may still be linked: go to the shop instead of an error page.
        foreach (['category=off', 'collection=off', 'shelf=ended'] as $query) {
            $this->get('/shop?'.$query)->assertRedirect(route('shop.index'));
        }
        foreach (['category=nope', 'collection=nope', 'shelf=nope', 'page=2', 'category=tee&page=9'] as $query) {
            $this->get('/shop?'.$query)->assertNotFound();
        }
        $this->get('/shop?q=nothing-matches&page=1')->assertOk();
    }

    public function test_www_redirects_and_keeps_the_query_of_a_gateway_return(): void
    {
        $this->get('https://www.racketclub.ir/checkout/callback/zarinpal?Authority=A00&Status=OK')
            ->assertStatus(301)
            ->assertRedirect('https://racketclub.ir/checkout/callback/zarinpal?Authority=A00&Status=OK');
    }

    public function test_home_title_has_a_default_and_admin_title_wins(): void
    {
        $this->assertStringContainsString('<title>راکت کلاب | پوشاک و لوازم پدل و تنیس</title>', $this->page('/'));

        Page::where('is_home', true)->update(['seo_title' => 'عنوان مدیر']);
        $this->assertStringContainsString('<title>عنوان مدیر | Racket Club</title>', $this->page('/'));
    }

    public function test_meta_descriptions_are_specific_and_short(): void
    {
        $seen = [];
        foreach (['/shop', '/contact', '/bundles', route('page', 'size-guide')] as $url) {
            preg_match('/<meta name="description" content="([^"]*)"/', $this->page($url), $m);
            $this->assertNotEmpty($m[1], $url);
            $seen[] = $m[1];
        }
        $this->assertSame($seen, array_unique($seen));

        foreach (['shop', 'contact', 'size-guide'] as $key) {
            $this->assertLessThanOrEqual(155, mb_strlen(\App\Support\Seo::description($key)));
        }
    }

    public function test_product_structured_data(): void
    {
        ShippingMethod::query()->delete();
        ShippingMethod::create(['name' => 'post', 'price' => 45_000, 'free_over' => 1_000_000, 'position' => 0, 'is_active' => true]);

        $ld = $this->jsonLd($this->page('/product/tee-one'));
        $product = $ld['Product'];
        $this->assertSame('tee-one <name> & co', $product['name']);
        $this->assertSame([url('/img/tee-one-a.jpg'), url('/img/tee-one-b.jpg')], $product['image']);
        $this->assertSame('تی‌شرت', $product['category']);
        $this->assertSame(5_000_000, $product['offers']['price']);
        $this->assertSame('https://schema.org/NewCondition', $product['offers']['itemCondition']);
        $this->assertSame(7, $product['offers']['hasMerchantReturnPolicy']['merchantReturnDays']);
        $this->assertSame(450_000, $product['offers']['shippingDetails']['shippingRate']['value']);
        $this->assertArrayNotHasKey('aggregateRating', $product);
        $this->assertArrayHasKey('Organization', $ld);
        $this->assertArrayHasKey('WebSite', $ld);

        ShippingMethod::query()->delete();
        $this->assertArrayNotHasKey('shippingDetails', $this->jsonLd($this->page('/product/tee-one'))['Product']['offers']);
    }

    public function test_a_product_sold_elsewhere_does_not_promise_our_delivery_or_returns(): void
    {
        ShippingMethod::query()->delete();
        ShippingMethod::create(['name' => 'post', 'price' => 45_000, 'position' => 0, 'is_active' => true]);
        Product::where('slug', 'tee-one')->update(['external_enabled' => true, 'external_url' => 'https://example.com/p', 'summary' => null, 'description' => null]);

        $html = $this->page('/product/tee-one');
        $offer = $this->jsonLd($html)['Product']['offers'];
        $this->assertSame(5_000_000, $offer['price']);
        foreach (['availability', 'hasMerchantReturnPolicy', 'shippingDetails'] as $key) {
            $this->assertArrayNotHasKey($key, $offer);
        }
        preg_match('/<meta name="description" content="([^"]*)"/', $html, $m);
        $this->assertStringNotContainsString('بازگشت', $m[1]);
    }

    public function test_listing_structured_data_and_one_h1(): void
    {
        $html = $this->page('/shop?category=tee');
        $ld = $this->jsonLd($html);
        $this->assertSame(route('product.show', $this->product), $ld['CollectionPage']['mainEntity']['itemListElement'][0]['url']);
        $this->assertCount(3, $ld['BreadcrumbList']['itemListElement']);
        $this->assertSame(1, substr_count($html, '<h1'));

        $this->category->update(['image_path' => '/img/cat.jpg']);
        $this->assertSame(1, substr_count($this->page('/shop?category=tee'), '<h1'));
    }

    public function test_sitemap(): void
    {
        Category::create(['name' => 'خالی', 'slug' => 'empty', 'is_active' => true]);
        $body = $this->get('/sitemap.xml')->assertOk()->getContent();
        $xml = simplexml_load_string($body);
        $this->assertNotFalse($xml);

        $this->assertStringNotContainsString('<lastmod>', $body);
        $this->assertStringContainsString('<image:loc>'.url('/img/tee-one-a.jpg').'</image:loc>', $body);
        $this->assertStringContainsString('category=tee', $body);
        $this->assertStringNotContainsString('category=empty', $body);
        $url = route('product.show', $this->product);
        $this->assertStringContainsString('<loc>'.$url.'?lang=en</loc>', $body);
        $this->assertStringContainsString('<xhtml:link rel="alternate" hreflang="en" href="'.$url.'?lang=en"/>', $body);
    }

    public function test_llms_files(): void
    {
        ShippingMethod::create(['name' => 'post', 'price' => 45_000, 'position' => 0, 'is_active' => true]);

        $short = $this->get('/llms.txt')->assertOk()->getContent();
        $this->assertStringContainsString(\App\Support\Seo::DESCRIPTION, $short);
        $this->assertStringContainsString(route('llms.full'), $short);
        $this->assertStringContainsString('— خلاصه محصول', $short);
        $this->assertStringContainsString('## ارسال', $short);

        $full = $this->get('/llms-full.txt')->assertOk()->getContent();
        foreach (['500,000 تومان', 'سایزها: L', 'موجودی: موجود', 'خلاصه محصول', route('page', 'faq'), route('page', 'size-guide')] as $text) {
            $this->assertStringContainsString($text, $full);
        }
        $this->assertStringNotContainsString('<p', $full);
    }

    public function test_titles_follow_the_language_and_every_page_has_a_share_image(): void
    {
        Page::updateOrCreate(['slug' => 'terms'], ['title' => 'Terms', 'blocks' => [], 'is_published' => true]);
        $this->get('/')->assertOk();
        Page::where('is_home', true)->update(['seo_title' => 'راکت کلاب، پدل']);

        $title = fn (string $url) => preg_match('/<title>(.*?)<\/title>/s', $this->page($url), $m) ? html_entity_decode($m[1]) : '';
        $this->assertSame('راکت کلاب، پدل', $title('/?lang=fa'));
        $this->assertSame('قوانین و مقررات | Racket Club', $title('/page/terms?lang=fa'));
        $this->assertStringContainsString('content="'.url('/img/brand/og-default.jpg').'"', $this->page('/shop?lang=fa'));
        $this->assertDoesNotMatchRegularExpression('/\p{Arabic}/u', $title('/?lang=en'));
        $this->assertDoesNotMatchRegularExpression('/\p{Arabic}/u', $title('/shop?lang=en'));
    }
}
