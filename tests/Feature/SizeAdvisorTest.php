<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\SizeGuide;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SizeAdvisorTest extends TestCase
{
    use RefreshDatabase;

    private const CHART = ['type' => 'top', 'rows' => [['size' => 'M', 'width' => 61, 'length' => 70], ['size' => 'L', 'width' => 62, 'length' => 72]]];

    protected function setUp(): void
    {
        parent::setUp();
        config(['scout.driver' => 'collection']);
    }

    private function guide(array $attributes = []): SizeGuide
    {
        return SizeGuide::create($attributes + ['name' => 'تی‌شرت', 'content' => '<table><tr><td>M</td></tr></table>', 'is_active' => true]);
    }

    private function product(array $sizes, array $attributes = []): Product
    {
        $product = Product::create($attributes + ['name' => 'کالا '.implode(' ', $sizes), 'slug' => 'tee', 'price' => 500_000, 'is_active' => true]);
        foreach ($sizes as $size) {
            ProductVariant::create(['product_id' => $product->id, 'size' => $size, 'price' => 500_000, 'stock_qty' => 3, 'is_active' => true]);
        }

        return $product;
    }

    private function admin(): User
    {
        return User::factory()->create(['is_admin' => true]);
    }

    private function save(SizeGuide $guide, array $input)
    {
        return $this->actingAs($this->admin())->patch(route('admin.size-guides.update', $guide),
            $input + ['name' => $guide->name, 'is_active' => 1, 'chart_type' => 'top']);
    }

    public function test_admin_grid_saves_persian_digits_and_drops_blank_rows(): void
    {
        $guide = $this->guide();

        $this->save($guide, ['chart_present' => 1, 'chart' => [
            ['size' => 'M', 'width' => '۶۱', 'length' => '۷۰٫۵', 'chest_min' => '', 'chest_max' => ''],
            ['size' => '', 'width' => '', 'length' => '', 'chest_min' => '', 'chest_max' => ''],
            ['size' => 'L', 'width' => '', 'length' => '', 'chest_min' => '۱۰۰', 'chest_max' => '104'],
        ]])->assertSessionHasNoErrors();

        $this->assertSame(['type' => 'top', 'rows' => [['size' => 'M', 'width' => 61, 'length' => 70.5], ['size' => 'L', 'chest' => [100, 104]]]], $guide->fresh()->chart);
    }

    public function test_saving_without_the_grid_keeps_the_chart_and_an_emptied_grid_clears_it(): void
    {
        $guide = $this->guide(['chart' => self::CHART]);

        $this->save($guide, [])->assertSessionHasNoErrors();
        $this->assertSame(self::CHART, $guide->fresh()->chart);

        $this->get(route('admin.size-guides.edit', $guide))->assertOk()->assertSee('chart_present', false);

        $this->save($guide, ['chart_present' => 1])->assertSessionHasNoErrors();
        $this->assertNull($guide->fresh()->chart);
    }

    public function test_admin_grid_rejects_bad_rows(): void
    {
        $guide = $this->guide(['chart' => self::CHART]);
        $bad = [
            'chart.0.width' => [['size' => 'M', 'width' => '610']],
            'chart.0.length' => [['size' => 'M', 'width' => '61', 'length' => 'x']],
            'chart.0.chest_max' => [['size' => 'M', 'chest_min' => '100', 'chest_max' => '90']],
            'chart.0.foot_min' => [['size' => '42', 'foot_min' => '50']],
            'chart.0.height_min' => [['size' => '1', 'height_min' => '300']],
            'chart.0.inseam' => [['size' => 'M', 'waist_min' => '80', 'inseam' => '200']],
            'chart.0.insole' => [['size' => '42', 'insole' => '50']],
            'chart.0.size' => [['size' => '', 'width' => '61']],
            'chart' => [['size' => 'XXL', 'width' => '61'], ['size' => '2xl', 'width' => '62']],
        ];

        foreach ($bad as $key => $rows) {
            $this->save($guide, ['chart_present' => 1, 'chart' => $rows])->assertSessionHasErrors($key);
        }
        $this->save($guide, ['chart_present' => 1, 'chart_type' => 'hat', 'chart' => self::CHART['rows']])->assertSessionHasErrors('chart_type');
        $this->assertSame(self::CHART, $guide->fresh()->chart);
    }

    public function test_admin_grid_accepts_custom_names_mixed_rows_and_single_numbers(): void
    {
        $guide = $this->guide();

        $this->save($guide, ['chart_present' => 1, 'chart_type' => 'pants', 'chart' => [
            ['size' => 'W32', 'waist_min' => '80', 'waist_max' => '82', 'hip_min' => '96', 'width' => '40', 'inseam' => '۷۸'],
            ['size' => '۴۲', 'foot_max' => '۲۶٫۵', 'height_min' => '170', 'height_max' => '180'],
        ]])->assertSessionHasNoErrors();

        $this->assertSame(['type' => 'pants', 'rows' => [
            ['size' => 'W32', 'width' => 40, 'inseam' => 78, 'waist' => [80, 82], 'hip' => [96, 96]],
            ['size' => '42', 'height' => [170, 180], 'foot' => [26.5, 26.5]],
        ]], $guide->fresh()->chart);
    }

    public function test_insole_round_trips_through_the_form(): void
    {
        $guide = $this->guide();

        $this->save($guide, ['chart_present' => 1, 'chart_type' => 'shoes', 'chart' => [['size' => '42', 'insole' => '۲۷٫۳'], ['size' => '43', 'insole' => '28']]])
            ->assertSessionHasNoErrors();

        $this->assertSame(['type' => 'shoes', 'rows' => [['size' => '42', 'insole' => 27.3], ['size' => '43', 'insole' => 28]]], $guide->fresh()->chart);
        $this->get(route('admin.size-guides.edit', $guide))->assertOk()->assertSee('27.3', false);
    }

    public function test_new_guide_with_custom_sizes_reaches_its_products(): void
    {
        $product = $this->product(['SIZE 1', 'SIZE 2', 'SIZE 3']);
        $other = $this->guide(['name' => 'قدیمی']);
        $elsewhere = $this->product(['M'], ['slug' => 'other', 'size_guide_id' => $other->id]);
        $before = $product->updated_at;

        $this->actingAs($this->admin())->get(route('admin.size-guides.create'))->assertOk()->assertSee('راهنمای فعلی: قدیمی');

        $this->travel(1)->minutes();
        $this->actingAs($this->admin())->post(route('admin.size-guides.store'), [
            'name' => 'تازه', 'is_active' => 1, 'chart_present' => 1, 'chart_type' => 'top', 'chart' => [
                ['size' => 'SIZE 1', 'chest_min' => '84', 'chest_max' => '90'],
                ['size' => 'SIZE 2', 'chest_min' => '92', 'chest_max' => '98'],
                ['size' => 'SIZE 3', 'chest_min' => '100', 'chest_max' => '106'],
            ],
            'products_present' => 1, 'product_ids' => [$product->id],
        ])->assertSessionHasNoErrors();

        $guide = SizeGuide::where('name', 'تازه')->firstOrFail();
        $this->assertSame($guide->id, $product->fresh()->size_guide_id);
        $this->assertSame($other->id, $elsewhere->fresh()->size_guide_id);
        $this->assertEquals($before->timestamp, $product->fresh()->updated_at->timestamp);
        $this->assertSame(['size' => 'SIZE 1', 'chest' => [84, 90]], $guide->chartRows()[0]);

        $this->get(route('product.show', $product))->assertOk()
            ->assertSee('data-size-advisor-open', false)->assertSee('SIZE 3')->assertSee('۸۴–۹۰');

        // Unticking clears only this guide's products; a hand-made id from another guide stays.
        $this->save($guide, ['products_present' => 1, 'product_was' => [$product->id, $elsewhere->id]]);
        $this->assertNull($product->fresh()->size_guide_id);
        $this->assertSame($other->id, $elsewhere->fresh()->size_guide_id);
    }

    private function inCategory(string $slug, string $name, array $sizes, array $attributes = []): Product
    {
        $category = Category::firstOrCreate(['slug' => $slug], ['name' => $name, 'is_active' => true]);

        return $this->product($sizes, $attributes + ['slug' => 'p-'.Product::count(), 'category_id' => $category->id]);
    }

    public function test_data_migration_gives_tops_and_trousers_their_own_guide_by_category(): void
    {
        SizeGuide::query()->delete(); // migrating the empty test database already made them
        $own = $this->guide(['name' => 'own']);
        $tee = $this->inCategory('tyshrt', 'تی‌شرت', ['S', 'M', 'L']);
        $jumper = $this->inCategory('gampr', 'جامپر', ['M', 'L']);
        $shorts = $this->inCategory('shlvark', 'شلوارک', ['M', 'L']);
        $sleeves = $this->inCategory('short-sleeve-tshirt', 'آستین کوتاه', ['M', 'L']);
        $socks = $this->inCategory('mtfrkh', 'متفرقه', ['S', 'M']);
        $cap = $this->inCategory('klah', 'کلاه', ['S', 'M']);
        \Illuminate\Support\Facades\DB::table('category_product')->insertOrIgnore(['category_id' => $tee->category_id, 'product_id' => $cap->id]); // also filed under T-shirts
        $kept = $this->inCategory('tyshrt', 'تی‌شرت', ['M', 'L'], ['size_guide_id' => $own->id]);
        $numbered = $this->inCategory('tyshrt', 'تی‌شرت', ['M', '42']);
        $migration = require database_path('migrations/2026_12_24_000001_add_body_size_guide.php');

        $migration->up();
        $migration->up();

        $this->assertSame(3, SizeGuide::count());
        $tops = SizeGuide::where('name', 'like', '%Tops size guide')->firstOrFail();
        $bottoms = SizeGuide::where('name', 'like', '%trousers size guide')->firstOrFail();
        $this->assertSame(['type' => 'top', 'rows' => [['size' => 'S'], ['size' => 'M'], ['size' => 'L'], ['size' => 'XL'], ['size' => 'XXL']]], $tops->chart);
        $this->assertSame('pants', $bottoms->chart['type']);
        $this->assertSame(['S', 'M', 'L', 'XL', 'XXL'], array_column($bottoms->chartRows(), 'size'));
        $this->assertStringContainsString('106–110', $tops->content);
        $this->assertStringContainsString('112–116', $bottoms->content);
        foreach ([$tee, $jumper, $sleeves] as $product) {
            $this->assertSame($tops->id, $product->fresh()->size_guide_id);
        }
        $this->assertSame($bottoms->id, $shorts->fresh()->size_guide_id);
        $this->assertSame($own->id, $kept->fresh()->size_guide_id);
        foreach ([$socks, $cap, $numbered] as $product) {
            $this->assertNull($product->fresh()->size_guide_id);
        }
    }

    public function test_the_advisor_is_translated_in_both_languages(): void
    {
        $product = $this->product(['M', 'L'], ['size_guide_id' => $this->guide(['chart' => self::CHART])->id]);

        $this->get(route('product.show', $product).'?lang=en')->assertOk()
            ->assertSee('dir="ltr"', false)->assertSee('Find my size')->assertSee('Your height and weight')->assertDontSee('سایز من را پیدا کن');
        $this->get(route('product.show', $product).'?lang=fa')->assertOk()
            ->assertSee('dir="rtl"', false)->assertSee('سایز من را پیدا کن')->assertSee('قد و وزن شما');
    }

    public function test_product_page_offers_the_advisor_only_with_a_chart(): void
    {
        $product = $this->product(['M', 'L'], ['size_guide_id' => $this->guide(['chart' => self::CHART])->id]);

        $this->get(route('product.show', $product))->assertOk()
            ->assertSee('data-size-advisor-open', false)->assertSee('x-data="sizeAdvisor(', false);

        $product->sizeGuide->update(['chart' => null]);
        $this->get(route('product.show', $product))->assertOk()
            ->assertDontSee('data-size-advisor-open', false)->assertDontSee('x-data="sizeAdvisor(', false);
    }

    public function test_trousers_shoes_and_one_size_charts_reach_the_product_page(): void
    {
        $charts = [
            'pants' => [['size' => 'W30', 'waist' => [75, 77]], ['size' => 'W32', 'waist' => [80, 82]]],
            'shoes' => [['size' => '41', 'foot' => [25.8, 25.8]], ['size' => '42', 'foot' => [26.5, 26.5]]],
            'top' => [['size' => 'FREE SIZE', 'chest' => [82, 104]]],
        ];

        foreach ($charts as $type => $rows) {
            $guide = $this->guide(['chart' => compact('type', 'rows'), 'content' => '']);
            $product = $this->product(array_column($rows, 'size'), ['slug' => $type, 'size_guide_id' => $guide->id]);

            $this->get(route('product.show', $product))->assertOk()
                ->assertSee('data-size-advisor-open', false)->assertSee($rows[0]['size']);
        }
    }
}
