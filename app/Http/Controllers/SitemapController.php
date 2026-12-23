<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\Collection;
use App\Models\Page;
use App\Models\Product;
use App\Models\Setting;
use App\Models\ShippingMethod;
use App\Support\Campaigns;
use App\Support\Seo;
use Illuminate\Http\Response;

class SitemapController extends Controller
{
    public function index(): Response
    {
        $urls = [];
        $urls[] = ['loc' => route('home'), 'priority' => '1.0'];
        $urls[] = ['loc' => route('shop.index'), 'priority' => '0.9'];

        foreach (['about', 'faq', 'terms', 'privacy', 'shipping-returns', 'size-guide'] as $slug) {
            $urls[] = ['loc' => route('page', $slug), 'priority' => '0.4'];
        }
        $urls[] = ['loc' => route('contact'), 'priority' => '0.5'];

        foreach ($this->categories() as $category) {
            $urls[] = ['loc' => route('shop.index', ['category' => $category->slug]), 'priority' => '0.7'];
        }

        foreach (Collection::where('is_active', true)->get() as $collection) {
            if (Product::active()->where('collection_id', $collection->id)->exists()) {
                $urls[] = ['loc' => route('shop.index', ['collection' => $collection->slug]), 'priority' => '0.6'];
            }
        }

        $urls[] = ['loc' => route('bundles'), 'priority' => '0.7'];
        foreach (array_keys($this->shelves()) as $shelf) {
            $urls[] = ['loc' => route('shop.index', ['shelf' => $shelf]), 'priority' => '0.6'];
        }

        // No lastmod: the stock sync touches updated_at, so it would be false.
        foreach (Product::active()->with('images')->get() as $p) {
            $image = $p->primary_image_url;
            $urls[] = [
                'loc' => route('product.show', $p),
                'image' => $image ? url($image) : null,
                'priority' => '0.8',
            ];
        }

        $english = in_array('en', (array) config('app.available_locales'), true);

        $xml = '<?xml version="1.0" encoding="UTF-8"?>'."\n";
        $xml .= '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:image="http://www.google.com/schemas/sitemap-image/1.1" xmlns:xhtml="http://www.w3.org/1999/xhtml">'."\n";
        foreach ($urls as $u) {
            $locs = [$u['loc']];
            $alternates = '';
            if ($english) {
                $locs[] = $en = Seo::withQuery($u['loc'], ['lang' => 'en']);
                foreach (['fa' => $u['loc'], 'en' => $en, 'x-default' => $u['loc']] as $lang => $href) {
                    $alternates .= '<xhtml:link rel="alternate" hreflang="'.$lang.'" href="'.e($href).'"/>';
                }
            }
            foreach ($locs as $loc) {
                $xml .= '  <url><loc>'.e($loc).'</loc>'.$alternates;
                if (! empty($u['image'])) {
                    $xml .= '<image:image><image:loc>'.e($u['image']).'</image:loc></image:image>';
                }
                $xml .= '<priority>'.$u['priority'].'</priority></url>'."\n";
            }
        }
        $xml .= '</urlset>';

        return response($xml, 200, ['Content-Type' => 'application/xml']);
    }

    /** robots.txt — crawl rules + sitemap pointer (absolute, domain-agnostic). */
    public function robots(): Response
    {
        $lines = [
            'User-agent: *',
            'Disallow: /admin',
            'Disallow: /account',
            'Disallow: /checkout',
            'Disallow: /cart',
            'Disallow: /login',
            '',
            'Sitemap: '.route('sitemap'),
        ];

        return $this->text($lines);
    }

    /**
     * llms.txt — a concise, LLM-readable map of the store (see llmstxt.org):
     * title, summary, then the key shopping entry points and categories.
     */
    public function llms(): Response
    {
        $lines = [
            '# '.$this->storeName(),
            '',
            '> '.$this->intro(),
            '',
            '## صفحه‌های اصلی',
            '- [فروشگاه]('.route('shop.index').'): مرور و خرید همه محصولات',
            '- [درباره ما]('.route('page', 'about').')',
            '- [تماس با ما]('.route('contact').')',
            '- [سوالات متداول]('.route('page', 'faq').')',
            '- [شرایط ارسال و بازگشت]('.route('page', 'shipping-returns').')',
            '- [راهنمای سایز]('.route('page', 'size-guide').')',
            '- [قوانین و مقررات]('.route('page', 'terms').')',
            '- [حریم خصوصی]('.route('page', 'privacy').')',
            '- [متن کامل محصولات و راهنماها]('.route('llms.full').')',
            ...$this->serviceLines(),
        ];

        $categories = $this->categories()->sortBy('name');
        if ($categories->isNotEmpty()) {
            $lines[] = '';
            $lines[] = '## دسته‌بندی‌ها';
            foreach ($categories as $category) {
                $lines[] = '- ['.$category->name.']('.route('shop.index', ['category' => $category->slug]).')';
            }
        }

        if ($shelves = $this->shelves()) {
            $lines[] = '';
            $lines[] = '## پیشنهادها';
            $lines[] = '- [بسته‌ها و ست‌ها]('.route('bundles').'): چند محصول با هم، ارزان‌تر از خرید تکی';
            foreach ($shelves as $slug => $s) {
                $lines[] = '- ['.$s['name'].']('.route('shop.index', ['shelf' => $slug]).'): '.($s['description'] ?? '');
            }
        }

        $products = $this->products();
        if ($products->isNotEmpty()) {
            $lines[] = '';
            $lines[] = '## محصولات (قیمت به تومان)';
            foreach ($products as $p) {
                $summary = \Illuminate\Support\Str::limit($this->plain($p->summary ?: $p->description, ' '), 160);
                $lines[] = '- ['.$p->name.']('.route('product.show', $p).'): '.number_format((int) $p->price).' تومان'
                    .($p->category ? ' · '.$p->category->name : '').($p->totalStock() > 0 ? '' : ' · ناموجود')
                    .($summary !== '' ? ' — '.$summary : '');
            }
        }

        return $this->text($lines);
    }

    /** llms-full.txt — full product facts plus the FAQ, shipping and size pages. */
    public function llmsFull(): Response
    {
        $lines = ['# '.$this->storeName(), '', '> '.$this->intro(), ...$this->serviceLines(), '', '## محصولات'];

        foreach ($this->products() as $p) {
            $active = $p->variants->where('is_active', true);
            $sizes = $active->pluck('size')->filter()->unique()->implode('، ');
            $available = $active->where('stock_qty', '>', 0)->pluck('size')->filter()->unique()->implode('، ');

            array_push($lines, '', '### '.$p->name, '- نشانی: '.route('product.show', $p), '- قیمت: '.number_format((int) $p->price).' تومان');
            if ($p->category) {
                $lines[] = '- دسته: '.$p->category->name;
            }
            if ($sizes !== '') {
                $lines[] = '- سایزها: '.$sizes;
            }
            $lines[] = '- موجودی: '.($p->totalStock() > 0 ? 'موجود'.($available !== '' ? ' (سایز '.$available.')' : '') : 'ناموجود');
            if (($description = $this->plain(($p->summary ? $p->summary."\n" : '').$p->description)) !== '') {
                array_push($lines, '', $description);
            }
        }

        foreach (['faq', 'shipping-returns', 'size-guide'] as $slug) {
            array_push($lines, '', '## '.route('page', $slug), '', $this->pageText($slug));
        }

        return $this->text($lines);
    }

    private function text(array $lines): Response
    {
        return response(implode("\n", $lines)."\n", 200, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }

    private function storeName(): string
    {
        return Setting::get('site.store_name') ?: Seo::BRAND;
    }

    /** The tagline, unless it is too short or not Persian to describe the shop. */
    private function intro(): string
    {
        $persian = fn (?string $s) => preg_match('/\p{Arabic}/u', (string) $s) === 1;
        $tagline = trim((string) Setting::get('site.tagline'));
        if (mb_strlen($tagline) >= 40 && $persian($tagline)) {
            return $tagline;
        }
        $description = trim((string) Setting::get('site.seo_description'));

        return $persian($description) ? $this->plain($description, ' ') : Seo::DESCRIPTION;
    }

    /** Shipping, returns and contact, from the shipping methods and settings. */
    private function serviceLines(): array
    {
        $methods = ShippingMethod::where('is_active', true)->orderBy('position')->get();
        $lines = $methods->isEmpty() ? [] : ['', '## ارسال'];
        foreach ($methods as $m) {
            $cost = $m->cost_on_delivery ? 'پس‌کرایه' : ($m->price > 0 ? number_format($m->price).' تومان' : 'رایگان');
            $free = ! $m->cost_on_delivery && $m->free_over ? '؛ رایگان برای خرید بالای '.number_format($m->free_over).' تومان' : '';
            $lines[] = '- '.$m->name.': '.$cost.$free.($m->description ? ' ('.$this->plain($m->description, ' ').')' : '');
        }

        array_push($lines, '', '## بازگشت و تعویض',
            '- تا '.Seo::RETURN_DAYS.' روز پس از دریافت، برای کالای استفاده‌نشده با برچسب و بسته‌بندی اصلی. [شرایط]('.route('page', 'shipping-returns').')');

        array_push($lines, '', '## تماس', '- [صفحه تماس]('.route('contact').')');
        foreach (['contact_phone' => 'تلفن', 'contact_email' => 'ایمیل', 'address' => 'نشانی', 'instagram' => 'اینستاگرام', 'telegram' => 'تلگرام'] as $key => $label) {
            if ($value = trim((string) Setting::get('site.'.$key))) {
                $lines[] = '- '.$label.': '.$this->plain($value, ' ');
            }
        }

        return $lines;
    }

    private function categories(): \Illuminate\Support\Collection
    {
        return Category::where('is_active', true)->orderBy('position')->get()
            ->filter(fn (Category $c) => Product::active()->whereHas('categories', fn ($q) => $q->whereKey($c->id))->exists());
    }

    private function shelves(): array
    {
        return array_filter(Campaigns::shelves(), function (array $shelf) {
            $query = Product::active();
            Campaigns::applyShelf($query, $shelf);

            return $query->exists();
        });
    }

    private function products(): \Illuminate\Database\Eloquent\Collection
    {
        return Product::active()->with(['category', 'variants', 'bundleItems.variant'])->orderBy('name')->get();
    }

    /** The text of a content page: the admin's page record, else the built-in view. */
    private function pageText(string $slug): string
    {
        if ($page = Page::query()->published()->where('is_home', false)->where('slug', $slug)->first()) {
            $html = '';
            $blocks = $page->blockList();
            array_walk_recursive($blocks, function ($value, $key) use (&$html) {
                if (in_array($key, ['heading', 'title', 'text', 'body', 'html'], true)) {
                    $html .= $value."\n";
                }
            });

            return $this->plain($html);
        }

        return $this->plain(view("pages.$slug")->renderSections()['content'] ?? '');
    }

    /** HTML to plain text; $newline joins the lines (a space for one-liners). */
    private function plain(?string $html, string $newline = "\n"): string
    {
        $html = preg_replace('#<(svg|script|style)\b.*?</\1>#is', '', (string) $html);
        $html = preg_replace('#</t[dh]>\s*(?=<t[dh])#i', ' | ', $html);
        // Table rows stay on one line; block ends start a new one.
        $html = preg_replace('#(?<=\|)\s+#', ' ', $html);
        $html = preg_replace('#<br\s*/?>|</(p|div|h[1-6]|li|tr|summary|details|section)>#i', "$0\n", $html);
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $lines = array_filter(array_map(fn ($l) => trim(preg_replace('/[ \t\r]+/', ' ', $l)), explode("\n", $text)), fn ($l) => $l !== '');

        return implode($newline, $lines);
    }
}
