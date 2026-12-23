<?php

namespace App\Support;

use App\Models\Product;
use App\Models\ShippingMethod;
use Illuminate\Support\Arr;

/** Canonical URLs, per-page SEO defaults and Product structured data. */
class Seo
{
    public const BRAND = 'راکت کلاب';

    /** Intro for llms.txt / llms-full.txt when the tagline is short or not Persian. */
    public const DESCRIPTION = 'راکت کلاب برند پوشاک و لوازم پدل و تنیس است: تی‌شرت نخ پنبه، پولو جامپر، اورگریپ، کلاه، جوراب و حوله. تولید ایران، ارسال به سراسر کشور.';

    /** As stated on the shipping-returns and FAQ pages; keep the three in step. */
    public const RETURN_DAYS = 7;

    /**
     * The one canonical URL of the current request: the named route's own path
     * (never /index.php/...), and no query string except the shop's listing keys.
     */
    public static function canonical(?string $lang = null): string
    {
        $request = request();
        $route = $request->route();
        $name = $route?->getName();
        $url = $name ? route($name, $route->parameters()) : $request->url();
        $url = preg_replace('#/index\.php(?=/|$)#', '', $url, 1);

        $query = [];
        if ($name === 'shop.index') {
            foreach (['category', 'collection', 'shelf'] as $key) {
                if (is_string($value = $request->query($key)) && $value !== '') {
                    $query[$key] = $value;
                }
            }
            if (($page = (int) $request->query('page')) > 1) {
                $query['page'] = $page;
            }
        }
        if ($lang) {
            $query['lang'] = $lang;
        }

        return self::withQuery($url, $query);
    }

    public static function withQuery(string $url, array $query): string
    {
        if (! $query) {
            return $url;
        }
        if (! parse_url($url, PHP_URL_PATH)) {
            $url .= '/';
        }

        return $url.(str_contains($url, '?') ? '&' : '?').Arr::query($query);
    }

    /** JSON for a <script> block: HEX_TAG stops admin text from closing the tag. */
    public static function json(array $data): string
    {
        return json_encode($data, JSON_HEX_TAG | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public static function homeTitle(): string
    {
        return app()->getLocale() === 'en'
            ? 'Racket Club | Padel and tennis apparel and accessories'
            : 'راکت کلاب | پوشاک و لوازم پدل و تنیس';
    }

    /**
     * Title of a page-builder page. Admin text wins; its known English titles are
     * translated, and an English page never shows the Persian home or shop title.
     */
    public static function pageTitle(\App\Models\Page $page, array $site): string
    {
        $isEnglish = app()->getLocale() === 'en';
        $isPersianText = fn (?string $s) => (bool) preg_match('/\p{Arabic}/u', (string) $s);

        if ($page->is_home) {
            $title = trim((string) ($page->seo_title ?: ($site['site.seo_title'] ?? '')));

            if ($title === '' || ($isEnglish && $isPersianText($title))) {
                return self::homeTitle();
            }

            return preg_match('/racket club|راکت کلاب/iu', $title) ? $title : $title.' | Racket Club';
        }

        $title = __($page->seo_title ?: $page->title);
        if ($isEnglish && $page->slug === 'shop' && ! request()->hasAny(['category', 'collection', 'shelf']) && $isPersianText($title)) {
            $title = 'Shop';
        }

        return $title.' | Racket Club';
    }

    /** Default meta description of a page that has no admin-written one. */
    public static function description(string $page): ?string
    {
        $texts = [
            'shop' => [
                'fa' => 'فروشگاه راکت کلاب: تی‌شرت نخ پنبه، پولو جامپر، اورگریپ، کلاه، جوراب و حوله برای پدل و تنیس. تولید ایران، ارسال به سراسر کشور.',
                'en' => 'Shop Racket Club: cotton tees, polo jumpers, overgrips, caps, socks and towels for padel and tennis. Made in Iran, shipped nationwide.',
            ],
            'contact' => [
                'fa' => 'راه‌های تماس با تیم راکت کلاب برای پیگیری سفارش و پرسش درباره محصولات، سایز و ارسال.',
                'en' => 'Contact the Racket Club team about your order, our products, sizing or shipping.',
            ],
            'size-guide' => [
                'fa' => 'جدول سایز S تا XL راکت کلاب: اندازه دور سینه، کمر و باسن به سانتی‌متر برای انتخاب سایز درست.',
                'en' => 'Racket Club size guide: chest, waist and hip measurements in centimetres for sizes S to XL.',
            ],
        ];

        return $texts[$page][app()->getLocale() === 'en' ? 'en' : 'fa'] ?? null;
    }


    public static function product(Product $product, array $site): array
    {
        $inStock = $product->is_bundle
            ? $product->bundleAvailableQty() > 0
            : $product->variants->where('is_active', true)->where('stock_qty', '>', 0)->isNotEmpty();

        $offer = [
            '@type' => 'Offer',
            'price' => Money::tomanToRial((int) $product->price),
            'priceCurrency' => 'IRR',
            'availability' => $inStock ? 'https://schema.org/InStock' : 'https://schema.org/OutOfStock',
            'itemCondition' => 'https://schema.org/NewCondition',
            'url' => route('product.show', $product),
            'hasMerchantReturnPolicy' => [
                '@type' => 'MerchantReturnPolicy',
                'applicableCountry' => 'IR',
                'returnPolicyCategory' => 'https://schema.org/MerchantReturnFiniteReturnWindow',
                'merchantReturnDays' => self::RETURN_DAYS,
            ],
        ];

        // Only a flat, prepaid, paid rate is a fact: pay-on-delivery has no known
        // cost, zoned methods vary by province, price 0 is in-person pickup.
        $method = ShippingMethod::where('is_active', true)->where('cost_on_delivery', false)
            ->where('price', '>', 0)->orderBy('position')->get()
            ->first(fn (ShippingMethod $m) => empty($m->zones));
        if ($product->isExternal()) {
            // Sold on another shop: its stock, delivery and returns are not ours to state.
            unset($offer['availability'], $offer['hasMerchantReturnPolicy']);
        } elseif ($method) {
            $offer['shippingDetails'] = [
                '@type' => 'OfferShippingDetails',
                'shippingRate' => [
                    '@type' => 'MonetaryAmount',
                    'value' => Money::tomanToRial($method->costFor((int) $product->price)),
                    'currency' => 'IRR',
                ],
                'shippingDestination' => ['@type' => 'DefinedRegion', 'addressCountry' => 'IR'],
            ];
        }

        $images = $product->images->map(fn ($i) => url($i->path))->values()->all();

        return array_filter([
            '@context' => 'https://schema.org',
            '@type' => 'Product',
            'name' => $product->name,
            'brand' => ['@type' => 'Brand', 'name' => 'Racket Club'],
            'description' => trim(strip_tags((string) ($product->summary ?: $product->description))) ?: null,
            'image' => $images ?: null,
            'category' => $product->category?->name,
            'sku' => $product->variants->first()?->sku,
            'offers' => $offer,
        ]);
    }
}
