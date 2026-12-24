<?php

namespace App\Services\StockKeeping;

use App\Models\Category;
use App\Models\Collection;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Support\Str;

/**
 * Creates/updates local products from a StoqS "published" product payload
 * (the /api/v1/catalog shape, also delivered by the product.published webhook).
 *
 * Correspondence is by BARCODE at the variant level: each website variant
 * (a colour+size cell) maps to one StoqS variant by barcode. StoqS models each
 * colour as a separate product, so products that share a name are merged into a
 * single website product carrying all colour+size variants — e.g. 2 colours × 3
 * sizes from two StoqS products become one website product with 6 variants.
 *
 * Categories and collections are created/assigned by name. The website keeps its
 * own presentation fields (summary, images, is_featured, web price) on update.
 */
class CatalogImporter
{
    /**
     * Per-product sync mode (products.stoqs_sync_mode, see StoqsContent): «ignore»
     * leaves the product untouched; «stock_only» and «manual» keep their name, text,
     * prices and photos (manual takes them only when $force — «دریافت از StoqS»).
     * A field the shop edited and has not sent yet is never overwritten.
     *
     * @param  array<string, mixed>  $data  one product payload
     */
    public function importProduct(array $data, bool $force = false): Product
    {
        $skId = (string) ($data['product_id'] ?? '');
        $name = trim((string) ($data['name'] ?? '')) ?: 'محصول';
        $price = (int) round((float) ($data['base_price'] ?? $data['price'] ?? 0));

        // Find the target product: the same StoqS product (re-import), else an
        // existing imported product with the same name (merge colours), else new.
        // A kit (payload `bundle`) is never merged by name. A local product named by site_product_id that
        // has no StoqS id yet is adopted (no duplicate); one that has an id is never re-pointed.
        $bundle = is_array($data['bundle'] ?? null) ? $data['bundle'] : (! empty($data['is_bundle']) ? [] : null);
        $product = Product::where('stockkeeping_id', $skId)->first()
            ?? StoqsKits::adoptable($data)
            ?? ($bundle !== null ? null : Product::whereNotNull('stockkeeping_id')->where('name', $name)->first())
            ?? new Product;
        $isNew = ! $product->exists;
        $mode = StoqsContent::mode($product);
        if (! $isNew && $mode === 'ignore' && ! $force) {
            return $product;
        }
        $content = $isNew || $force || $mode === 'auto';
        $pending = $isNew || $force ? [] : StoqsContent::pending($product);
        $primary = $isNew || empty($product->stockkeeping_id) || (string) $product->stockkeeping_id === $skId;

        if ($content && ! in_array('name', $pending, true)) {
            $product->name = $name;
        }
        if (empty($product->stockkeeping_id)) {
            $product->stockkeeping_id = $skId;
        }
        $prices = $content && ! in_array('price', $pending, true);
        if ($prices) {
            $product->price = $price;
            if (StoqsPromotions::managed()) {
                // StoqS runs this site's promotions: the list price only; its windows go on
                // top in applyWindows() (the shop's own outlet is set aside).
                $product->compare_at_price = null;
            }
            // Outlet markdowns (admin → اوتلت) sit on top of the StoqS price.
            \App\Support\Outlet::apply($product, $price);
        }
        if ($content) {
            StoqsContent::pullText($product, $data, $primary, $pending);
        }
        // An archived colour of a merged product takes only its own sizes away (withdraw() below).
        $archived = ! ($data['active'] ?? true) && StoqsContent::othersActive($product, (int) $skId);
        if (! $archived) {
            $product->is_active = (bool) ($data['active'] ?? true);
        }
        $product->stock_synced_at = now();
        if ($bundle !== null) {
            $product->is_bundle = true;
            [$rows, $missing] = StoqsKits::resolve($bundle);
            if ($missing && ($isNew || ! $product->bundleItems()->exists())) {
                $product->is_active = false;   // a component this shop does not have yet: hidden until it does
            }
        }

        // Multiple categories: prefer the `categories` list; fall back to the
        // single `category` string (older StoqS). The first is the PRIMARY,
        // kept in category_id; the full set is synced into the pivot after save.
        $cats = collect((array) ($data['categories'] ?? array_filter([$data['category'] ?? null])))
            ->map(fn ($n) => $this->resolveCategory($n))
            ->filter()->unique('id')->values();
        $product->category_id = $cats->first()?->id;

        if ($collection = $this->resolveCollection($data['collection'] ?? null)) {
            $product->collection_id = $collection->id;
        }

        if ($isNew || empty($product->slug)) {
            $product->slug = $this->uniqueSlug($name, $skId);
        }

        $product->save();
        $product->categories()->sync($cats->pluck('id')->all());

        $color = $data['color'] ?? null;
        if ($bundle !== null) {
            StoqsKits::placeholder($product, $data);   // the one placeholder variant takes the kit's StoqS variant id
            if ($rows && ! $missing) {
                StoqsKits::setComponents($product, $rows);
            }
        } else {
            foreach ($data['variants'] ?? [] as $v) {
                $this->importVariant($product, $v, $color);
            }
        }
        if ($prices) {
            $this->applyVariantPrices($product, $data);
        }
        StoqsContent::remember($product, $data);
        if ($prices) {
            $this->applyWindows($product);
        }
        if ($content && ! in_array('images', $pending, true)) {
            StoqsContent::pullImages($product, $data, $primary);
        }
        if ($data['active'] ?? true) {
            StoqsContent::cameBack($product, (int) $skId);
        } else {
            StoqsContent::withdraw($product, (int) $skId);
        }

        return $product;
    }

    /**
     * price.changed webhook: the StoqS list price of a product this shop already has, by the same
     * rules as the hourly import (outlet on top, or StoqS's own windows while it runs the
     * promotions). Never creates a product. Null when nothing here takes the price.
     *
     * @param  array<string, mixed>  $data  one product payload
     */
    public function applyPriceChange(array $data): ?Product
    {
        $price = (int) round((float) ($data['base_price'] ?? $data['price'] ?? 0));
        if ($price <= 0) {
            return null;
        }
        $skId = (string) ($data['product_id'] ?? '');
        $product = $skId !== '' ? (Product::where('stockkeeping_id', $skId)->first() ?? StoqsContent::holding((int) $skId)->first()) : null;
        if (! $product) {
            $skus = collect($data['variants'] ?? [])->map(fn ($v) => (string) ($v['barcode'] ?? $v['sku'] ?? ''))->filter()->values()->all();
            $product = $skus ? ProductVariant::whereIn('sku', $skus)->first()?->product : null;
        }
        if (! $product || StoqsContent::mode($product) !== 'auto' || in_array('price', StoqsContent::pending($product), true)) {
            return null;
        }

        $product->price = $price;
        if (StoqsPromotions::managed()) {
            $product->compare_at_price = null;
        }
        \App\Support\Outlet::apply($product, $price);
        $product->save();
        $this->applyVariantPrices($product, $data);
        StoqsContent::rememberPrice($product, $data);
        $this->applyWindows($product);

        return $product;
    }

    /**
     * Per-size prices: a size whose StoqS price equals the product price (or, for an
     * outlet product, its base price) follows the product (null); others carry it.
     */
    private function applyVariantPrices(Product $product, array $data): void
    {
        $ref = ! StoqsPromotions::managed() && \App\Support\Outlet::has((int) $product->id) && $product->compare_at_price ? (int) $product->compare_at_price : (int) $product->price;
        foreach ($data['variants'] ?? [] as $v) {
            $barcode = (string) ($v['barcode'] ?? $v['sku'] ?? '');
            if ($barcode === '' || ! isset($v['price'])) {
                continue;
            }
            $variant = ProductVariant::where('sku', $barcode)->where('product_id', $product->id)->first();
            $own = (int) round((float) $v['price']);
            $override = ($own === (int) $product->price || $own === $ref) ? null : $own;
            if ($variant) {
                $this->setSizePrice($variant, $override);
            }
        }
    }

    /** StoqS-managed promotions: the window prices of this moment, on top of the list prices just set. */
    private function applyWindows(Product $product): void
    {
        if (StoqsPromotions::managed()) {
            $product->unsetRelation('variants');
            StoqsPromotions::applyProduct($product);
        }
    }

    /**
     * A size price from StoqS (null = follow the product). Applied only to a size that
     * follows the product, already has that price, or whose price StoqS set last
     * (stoqs_size_price); a size price set in the shop is left alone.
     */
    private function setSizePrice(ProductVariant $variant, ?int $override): void
    {
        $mine = $variant->price === null || $variant->price === $override   // following, or already agreeing
            || ($variant->stoqs_size_price !== null && (int) $variant->stoqs_size_price === (int) $variant->price);
        if ($mine && ($variant->price !== $override || $variant->stoqs_size_price !== $override)) {
            $variant->price = $override;
            $variant->stoqs_size_price = $override;
            $variant->save();
        }
    }

    private function importVariant(Product $product, array $v, ?string $color): void
    {
        $barcode = (string) ($v['barcode'] ?? $v['sku'] ?? '');
        if ($barcode === '') {
            return;
        }

        // Match by barcode globally so a variant never duplicates across products.
        $variant = ProductVariant::where('sku', $barcode)->first() ?? new ProductVariant;

        $variant->product_id = $product->id;
        $variant->sku = $barcode;
        $variant->size = $v['size'] ?? $variant->size;
        // v4.2: StoqS now sends colour per-variant. Prefer it; fall back to the
        // product-level colour for legacy rows that don't carry one yet.
        $vColor = ($v['color'] ?? '') !== '' ? $v['color'] : $color;
        if ($vColor) {
            $variant->color = $vColor;
        }
        if (($v['color_hex'] ?? '') !== '') {
            $variant->color_hex = $v['color_hex'];
        }
        if (! empty($v['variant_id'])) {
            $variant->stockkeeping_variant_id = (int) $v['variant_id'];
        }
        $variant->is_active = (bool) ($v['active'] ?? true);
        // stock_qty is owned by the stock sync (pull/webhook) — never set here.
        $variant->save();
    }

    private function resolveCategory(?string $name): ?Category
    {
        $name = trim((string) $name);
        if ($name === '') {
            return null;
        }

        return Category::firstOrCreate(
            ['slug' => $this->uniqueTaxonomySlug(Category::class, $name)],
            ['name' => $name, 'is_active' => true],
        );
    }

    private function resolveCollection(?string $name): ?Collection
    {
        $name = trim((string) $name);
        if ($name === '') {
            return null;
        }

        return Collection::firstOrCreate(
            ['slug' => $this->uniqueTaxonomySlug(Collection::class, $name)],
            ['name' => $name, 'is_active' => true],
        );
    }

    /** Deterministic slug from a name so the same StoqS name maps to one row. */
    private function uniqueTaxonomySlug(string $model, string $name): string
    {
        $base = Str::slug($name);
        if ($base === '') {
            // Persian names slugify to empty — derive a stable token from the name.
            $base = 'tax-'.substr(md5($name), 0, 8);
        }

        return $base;
    }

    private function uniqueSlug(string $name, string $skId): string
    {
        $base = Str::slug($name);
        if ($base === '') {
            $base = 'mahsool';
        }

        return $base.'-'.$skId;
    }
}
