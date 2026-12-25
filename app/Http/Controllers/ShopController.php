<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\Collection;
use App\Models\Product;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

class ShopController extends Controller
{
    public function index(Request $request): View
    {
        $categories = Category::where('is_active', true)->orderBy('position')->get();

        $activeCategory   = null;
        $activeCollection = null;

        $query = Product::active()->with(['images', 'variants', 'category']);

        // Each listing key is replaced by the record's real slug, so the canonical
        // URL is right even when the database matched it case-insensitively.
        // Filter: category — match ANY of the product's categories (multi-category).
        if ($slug = $request->string('category')->toString()) {
            $activeCategory = Category::where('slug', $slug)->firstOrFail();
            abort_unless($activeCategory->is_active, redirect()->route('shop.index')); // hidden, but old links exist
            $request->query->set('category', $activeCategory->slug);
            $query->whereHas('categories', fn ($q) => $q->where('slug', $slug));
        }

        // Filter: collection
        if ($cslug = $request->string('collection')->toString()) {
            $activeCollection = Collection::where('slug', $cslug)->firstOrFail();
            abort_unless($activeCollection->is_active, redirect()->route('shop.index'));
            $request->query->set('collection', $activeCollection->slug);
            $query->whereHas('collection', fn ($q) => $q->where('slug', $cslug));
        }

        // Filter: campaign shelf (config/campaigns.php), shown like a collection.
        if ($shelfSlug = $request->string('shelf')->toString()) {
            abort_unless(is_array(config('campaigns.shelves')[$shelfSlug] ?? null), 404);
            abort_unless($shelf = \App\Support\Campaigns::shelf($shelfSlug), redirect()->route('shop.index')); // ended campaign
            \App\Support\Campaigns::applyShelf($query, $shelf);
            $activeCollection = \App\Support\Campaigns::shelfCollection($shelf);
        }

        // Search via Scout (Meilisearch) when reachable; falls back to a plain DB
        // search so the shop never 500s if the search engine is down/not installed.
        $term = $request->string('q')->toString();
        if ($term) {
            $query->whereIn('id', $this->searchProductIds($term));
        }

        // Filter: price range (Toman)
        if ($min = $request->integer('min')) {
            $query->where('price', '>=', $min);
        }
        if ($max = $request->integer('max')) {
            $query->where('price', '<=', $max);
        }

        // Filter: size (matches any active variant of that size)
        if ($size = $request->string('size')->toString()) {
            $query->whereHas('variants', fn ($q) => $q->where('size', $size)->where('is_active', true));
        }

        // Filter: in-stock only — at least one active variant with stock > 0
        if ($request->boolean('in_stock')) {
            $query->where($this->inStock(...));
        }

        // Sort. «پرفروش» (bestseller) orders by total quantity sold across all
        // order items; «پربازدید» (popular) by the product's view counter.
        // Previously both fell through to `latest()`, so the three options
        // rendered identically — that's the bug being fixed here.
        match ($request->string('sort')->toString()) {
            'price_asc'  => $query->orderBy('price'),
            'price_desc' => $query->orderByDesc('price'),
            'cheapest'   => $query->orderBy('price'),
            'popular'    => $query->orderByDesc('views'),
            'bestseller' => $query->withSum('orderItems as sold_qty', 'quantity')->orderByDesc('sold_qty'),
            // No sort chosen: what can be shown and bought comes first, then newest.
            ''           => $this->shelfOrder($query)->latest(),
            default      => $query->latest(),
        };
        // Unique tiebreaker so paginated pages never duplicate/skip rows when the
        // primary sort (price / created_at / views / sold) ties across products.
        $query->orderByDesc('id');

        $products = $query->paginate(12)->withQueryString();
        abort_if($products->currentPage() > max(1, $products->lastPage()), 404);

        $sizes = ['S', 'M', 'L', 'XL'];

        // Real catalogue ceiling for the price slider — pulled from the
        // active products so the slider's right-hand stop always sits a step
        // above the most expensive item (no more «slider capped at 5M while
        // there's a 12M item in the catalogue» bug). Rounded up to the next
        // 100k. Falls back to 5M if the catalogue is empty.
        $catalogueMax = (int) (Product::active()->max('price') ?: 5_000_000);
        $maxPrice = (int) ceil($catalogueMax / 100_000) * 100_000;

        $shopData = compact('products', 'categories', 'sizes', 'activeCategory', 'activeCollection', 'maxPrice');

        $listing = $activeCollection ?? $activeCategory;
        // Filtered, sorted and empty listings stay out of the index.
        $shopData['seoNoindex'] = $request->anyFilled(['q', 'sort', 'min', 'max', 'size', 'in_stock'])
            || ($listing && $products->total() === 0);
        $shopData['seoJsonLd'] = $listing && $products->isNotEmpty() ? $this->listingJsonLd($listing->name, $products) : [];

        // Render the shop through the page builder so admins can add blocks
        // (banners, text…) around the product listing. The provisioned page
        // holds just the `shop_products` block, so this is identical to the old
        // view by default. Keep the dynamic category/collection title for SEO by
        // overriding the page title in-memory. Fall back to the legacy view if
        // pages aren't available (pre-migration) so the shop never 500s.
        if ($shopPage = \App\Models\Page::provisionShop()) {
            if ($dynTitle = $activeCollection?->name ?? $activeCategory?->name) {
                $shopPage->title = $dynTitle;
            }

            return view('page', ['page' => $shopPage] + $shopData);
        }

        return view('shop.index', $shopData);
    }

    /** An active size in stock; for a bundle, every child in stock. */
    private function inStock(\Illuminate\Database\Eloquent\Builder $w): void
    {
        $w->where(fn ($p) => $p->where('is_bundle', false)
            ->whereHas('variants', fn ($v) => $v->where('is_active', true)->where('stock_qty', '>', 0)))
            ->orWhere(fn ($p) => $p->where('is_bundle', true)->whereHas('bundleItems')
                ->whereDoesntHave('bundleItems', fn ($i) => $i->whereDoesntHave('variant', fn ($v) => $v
                    ->where('is_active', true)->whereColumn('stock_qty', '>=', 'bundle_items.quantity'))));
    }

    /** Products with a photo and in stock first. */
    private function shelfOrder(\Illuminate\Database\Eloquent\Builder $query): \Illuminate\Database\Eloquent\Builder
    {
        $ready = Product::query()->select('id')->whereHas('images')->where($this->inStock(...));

        return $query->orderByRaw('case when products.id in ('.$ready->toSql().') then 0 else 1 end', $ready->getBindings());
    }

    /** CollectionPage (the products on this page) + BreadcrumbList. */
    private function listingJsonLd(string $name, \Illuminate\Contracts\Pagination\LengthAwarePaginator $products): array
    {
        $url = \App\Support\Seo::canonical();
        $item = fn (int $position, array $data) => ['@type' => 'ListItem', 'position' => $position] + $data;

        return [
            [
                '@context' => 'https://schema.org',
                '@type' => 'CollectionPage',
                'name' => $name,
                'url' => $url,
                'mainEntity' => [
                    '@type' => 'ItemList',
                    'itemListElement' => collect($products->items())->values()->map(fn (Product $p, int $i) => $item($i + 1, [
                        'name' => $p->name,
                        'url' => route('product.show', $p),
                    ]))->all(),
                ],
            ],
            [
                '@context' => 'https://schema.org',
                '@type' => 'BreadcrumbList',
                'itemListElement' => [
                    $item(1, ['name' => __('Home'), 'item' => route('home')]),
                    $item(2, ['name' => __('Shop'), 'item' => route('shop.index')]),
                    $item(3, ['name' => $name, 'item' => $url]),
                ],
            ],
        ];
    }

    /** «بسته‌ها و ست‌ها»: bundle products, then live and upcoming sets. */
    public function bundles(): \Illuminate\Contracts\View\View
    {
        return view('bundles', [
            'bundles' => \App\Support\Campaigns::bundles(),
            'sets' => \App\Support\Campaigns::sets(upcoming: true),
        ]);
    }

    public function suggest(Request $request): \Illuminate\Http\JsonResponse
    {
        $q = trim($request->input('q', ''));
        if (strlen($q) < 2) {
            return response()->json([]);
        }

        // Only suggest products that are actually in the shop (active) — otherwise
        // inactive products appear in search but not the list and 404 when opened.
        $ids = $this->searchProductIds($q, 20);
        $results = Product::active()->with('images')->whereIn('id', $ids)->get()
            ->sortBy(fn ($p) => array_search($p->id, $ids->all())) // keep search relevance order
            ->take(6)
            ->map(fn ($p) => [
                'name'  => $p->name,
                'url'   => route('product.show', $p),
                'price' => $p->formattedPrice(),
                'image' => $p->primary_image_url ? \App\Support\ImageOptimizer::thumbUrl($p->primary_image_url) : null,
            ])->values();

        return response()->json($results);
    }

    /**
     * Product IDs matching a search term. Uses Scout (Meilisearch) when the engine
     * is reachable; on any failure (engine down / not installed on the host) it
     * falls back to a plain DB search so search never throws a 500.
     *
     * @return \Illuminate\Support\Collection<int,int>
     */
    private function searchProductIds(string $term, int $limit = 60): \Illuminate\Support\Collection
    {
        // Scout's «database» engine takes the keys of toSearchableArray() for columns, and category_ids
        // and variants are not: without a search server the shop's own search below is the one that works.
        if (config('scout.driver') !== 'database') {
            try {
                return Product::search($term)->take($limit)->keys();
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return Product::query()
            ->where(fn ($w) => $w->where('name', 'like', "%{$term}%")
                ->orWhere('summary', 'like', "%{$term}%")
                ->orWhereHas('variants', fn ($v) => $v->where('sku', 'like', "%{$term}%")))
            ->limit($limit)
            ->pluck('id');
    }
}
