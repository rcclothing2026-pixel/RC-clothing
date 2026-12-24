<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Products here have no size guide. Adds one for tops and one for shorts and trousers, and
 * gives them out by category to S-XL products that have none. The charts hold sizes only, so
 * the size advisor follows the shop's body table; the visible table is the one on
 * /page/size-guide. Accessories and unknown categories get no guide.
 * A guide that already has the name is reused as it is.
 */
return new class extends Migration
{
    // A product needs two of these to get a guide.
    private const SIZES = ['S', 'M', 'L', 'XL'];

    // The advisor also covers XXL (111-117 cm chest in the body table); the visible table stays as published.
    private const CHART_SIZES = [...self::SIZES, 'XXL'];

    // Looked for in each category's slug and name. Bottoms are checked first.
    private const BOTTOMS = ['shorts', 'trousers', 'pants', 'skirt', 'شلوار', 'دامن'];

    private const TOPS = ['tyshrt', 'gampr', 'tshirt', 't-shirt', 'shirt', 'polo', 'hoodie', 'jumper', 'sweater', 'jacket', 'tops', 'تیشرت', 'پولو', 'پیراهن', 'هودی', 'سویشرت', 'جامپر', 'کاپشن', 'ژاکت'];

    /** Hats, towels, overgrips and the rest: never a clothes guide, whatever else they are filed under. */
    private const OTHERS = ['klah', 'holh', 'mtfrkh', 'loazm-ganby', 'کلاه', 'حوله'];

    private const GUIDES = [
        'top' => [
            'name' => 'راهنمای سایز بالاتنه / Tops size guide',
            'content' => '<table><tr><th>سایز / Size</th><th>دور سینه / Chest (cm)</th></tr><tr><td>S</td><td>88–92</td></tr><tr><td>M</td><td>94–98</td></tr><tr><td>L</td><td>100–104</td></tr><tr><td>XL</td><td>106–110</td></tr></table>',
        ],
        'pants' => [
            'name' => 'راهنمای سایز شلوار و شلوارک / Shorts & trousers size guide',
            'content' => '<table><tr><th>سایز / Size</th><th>دور کمر / Waist (cm)</th><th>دور باسن / Hips (cm)</th></tr><tr><td>S</td><td>72–76</td><td>94–98</td></tr><tr><td>M</td><td>78–82</td><td>100–104</td></tr><tr><td>L</td><td>84–88</td><td>106–110</td></tr><tr><td>XL</td><td>90–94</td><td>112–116</td></tr></table>',
        ],
    ];

    public function up(): void
    {
        $names = DB::table('categories')->get(['id', 'slug', 'name'])->mapWithKeys(fn ($c) => [$c->id => mb_strtolower(str_replace("\u{200c}", '', $c->slug.' '.$c->name))]);
        $links = DB::table('category_product')->get()->groupBy('product_id');
        $sized = DB::table('product_variants')->whereNotNull('size')->get(['product_id', 'size'])->groupBy('product_id')
            ->filter(fn ($variants) => $variants->map(fn ($v) => strtoupper(trim($v->size)))->intersect(self::SIZES)->unique()->count() >= 2);

        $give = ['top' => [], 'pants' => []];
        foreach (DB::table('products')->whereNull('size_guide_id')->whereIn('id', $sized->keys()->all())->get(['id', 'name', 'category_id']) as $product) {
            $own = collect($links->get($product->id))->pluck('category_id')->push($product->category_id)->map(fn ($id) => $names[$id] ?? '');
            $has = fn (array $words) => $own->contains(fn ($category) => collect($words)->contains(fn ($word) => str_contains($category, $word)));
            $type = $has(self::OTHERS) ? null : ($has(self::BOTTOMS) ? 'pants' : ($has(self::TOPS) ? 'top' : null));
            if ($type) {
                $give[$type][$product->id] = $product->name;
            }
        }

        foreach (self::GUIDES as $type => $guide) {
            $id = DB::table('size_guides')->where('name', $guide['name'])->value('id') ?? DB::table('size_guides')->insertGetId($guide + [
                'chart' => json_encode(['type' => $type, 'rows' => array_map(fn ($size) => ['size' => $size], self::CHART_SIZES)]),
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('products')->whereIn('id', array_keys($give[$type]))->update(['size_guide_id' => $id]);

            if (app()->runningInConsole() && ! app()->runningUnitTests()) {
                echo PHP_EOL.'  '.$guide['name'].': '.count($give[$type]).' product(s)'.PHP_EOL;
                foreach ($give[$type] as $productId => $name) {
                    echo "    #$productId $name".PHP_EOL;
                }
            }
        }
    }

    // The guides and their assignments may have been edited since; leave them.
    public function down(): void {}
};
