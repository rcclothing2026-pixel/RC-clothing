<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\SizeAdvisorRulesController;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Setting;
use App\Models\SizeGuide;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SizeAdvisorRulesTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = SizeAdvisorRulesController::KEY;

    protected function setUp(): void
    {
        parent::setUp();
        config(['scout.driver' => 'collection']);
    }

    private function admin(): User
    {
        return User::factory()->create(['is_admin' => true]);
    }

    /** The core's default table and numbers, as the form posts them. */
    private function input(array $change = []): array
    {
        $table = [];
        foreach (['XS', 'S', 'M', 'L', 'XL', 'XXL', 'XXXL', 'XXXXL'] as $i => $size) {
            $table[$size] = [
                'chest' => [(string) (81 + 6 * $i), (string) (87 + 6 * $i)],
                'waist' => [(string) (65 + 6 * $i), (string) (71 + 6 * $i)],
                'hip' => [(string) (87 + 6 * $i), (string) (93 + 6 * $i)],
            ];
        }
        $correct = ['chest' => '0', 'waist' => '0', 'hip' => '0'];
        $rules = [
            'enabled' => '1', 'table' => $table, 'fit' => ['chest' => '6', 'waist' => '2', 'hip' => '3'], 'layers' => '4',
            'minRoom' => ['top' => '4', 'coat' => '8', 'dress' => '4'], 'height' => '1',
            'correct' => ['male' => $correct, 'female' => $correct],
        ];
        foreach ($change as $key => $value) {
            data_set($rules, $key, $value);
        }

        return ['rules' => $rules];
    }

    private function save(array $change = [])
    {
        return $this->actingAs($this->admin())->put(route('admin.size-advisor-rules.update'), $this->input($change));
    }

    private function guide(array $rows, string $type = 'top', array $attributes = []): SizeGuide
    {
        return SizeGuide::create($attributes + ['name' => 'راهنما', 'content' => '', 'is_active' => true, 'chart' => compact('type', 'rows')]);
    }

    private function product(SizeGuide $guide): Product
    {
        $product = Product::create(['name' => 'تی‌شرت', 'slug' => 'tee', 'price' => 500_000, 'is_active' => true, 'size_guide_id' => $guide->id]);
        foreach (['M', 'L'] as $size) {
            ProductVariant::create(['product_id' => $product->id, 'size' => $size, 'price' => 500_000, 'stock_qty' => 3, 'is_active' => true]);
        }

        return $product;
    }

    public function test_only_an_admin_may_open_or_change_the_rules(): void
    {
        $this->get(route('admin.size-advisor-rules.edit'))->assertRedirect();
        $this->put(route('admin.size-advisor-rules.update'), $this->input())->assertRedirect();

        $shopper = User::factory()->create(['is_admin' => false]);
        foreach ([$this->actingAs($shopper)->get(route('admin.size-advisor-rules.edit')), $this->actingAs($shopper)->put(route('admin.size-advisor-rules.update'), $this->input())] as $response) {
            $this->assertContains($response->getStatusCode(), [302, 403]);
        }

        $this->assertNull(Setting::get(self::KEY));
    }

    public function test_every_kind_of_wrong_number_is_refused_and_nothing_is_stored(): void
    {
        $cases = [
            'missing' => [['layers' => ''], 'rules.layers'],
            'not a number' => [['fit.chest' => 'زیاد'], 'rules.fit.chest'],
            'body out of limits' => [['table.XS.chest.0' => '60'], 'rules.table.XS.chest.0'],
            'rule out of limits' => [['correct.male.hip' => '-16'], 'rules.correct.male.hip'],
            'from not below to' => [['table.M.waist.1' => '77'], 'rules.table.M.waist.1'],
            'sizes not rising' => [['table.L.chest' => ['92', '99']], 'rules.table.L.chest.0'],
            'overlap over 2 cm' => [['table.L.chest.0' => '96'], 'rules.table.L.chest.0'],
        ];

        foreach ($cases as $name => [$change, $key]) {
            $this->save($change)->assertSessionHasErrors($key);
            $this->assertNull(Setting::get(self::KEY), $name);
        }

        $this->save(['table.L.chest.0' => '97'])->assertSessionHasNoErrors(); // 2 cm of overlap is allowed
    }

    public function test_persian_digits_and_a_negative_correction_are_saved_as_numbers_and_read_back(): void
    {
        $this->save(['table.M.chest.1' => '۹۵', 'table.L.chest.0' => '۹۵', 'correct.male.chest' => '−۲', 'height' => '۱٫۵', 'enabled' => '0'])
            ->assertSessionHasNoErrors()->assertRedirect(route('admin.size-advisor-rules.edit'));

        $saved = Setting::get(self::KEY);
        $this->assertSame([93, 95], $saved['table']['M']['chest']);
        $this->assertSame([95, 105], $saved['table']['L']['chest']);
        $this->assertSame(-2, $saved['correct']['male']['chest']);
        $this->assertSame(1.5, $saved['height']);
        $this->assertFalse($saved['enabled']);

        $setup = $this->get(route('admin.size-advisor-rules.edit'))->assertOk()->viewData('setup');
        $this->assertSame($saved, $setup['saved']);
    }

    public function test_a_minus_typed_after_the_number_still_means_minus(): void
    {
        $this->save(['correct.male.chest' => '۲-', 'correct.female.hip' => '1.5 -'])->assertSessionHasNoErrors();

        $correct = Setting::get(self::KEY)['correct'];
        $this->assertSame([-2, -1.5], [$correct['male']['chest'], $correct['female']['hip']]);
    }

    public function test_with_nothing_saved_the_page_leaves_the_defaults_to_the_core(): void
    {
        $shoes = $this->guide([['size' => '42', 'foot' => [26.5, 26.5]]], 'shoes', ['name' => 'کفش']);
        $top = $this->guide([['size' => 'M']]);

        $setup = $this->actingAs($this->admin())->get(route('admin.size-advisor-rules.edit'))->assertOk()->viewData('setup');

        $this->assertNull($setup['saved']);
        $offered = array_column($setup['guides'], 'id'); // a shop's migrations may add guides of their own
        $this->assertContains($top->id, $offered);
        $this->assertNotContains($shoes->id, $offered);
    }

    public function test_the_try_it_box_knows_sizes_that_are_sold_but_not_in_the_chart(): void
    {
        $guide = $this->guide([['size' => 'M', 'width' => 61], ['size' => 'XL', 'width' => 64]]);
        $this->product($guide); // sells M and L

        $setup = $this->actingAs($this->admin())->get(route('admin.size-advisor-rules.edit'))->viewData('setup');
        $sizes = collect($setup['guides'])->firstWhere('id', $guide->id)['sizes'];
        $this->assertEqualsCanonicalizing(['M', 'L', 'XL'], $sizes);
    }

    public function test_a_damaged_chart_breaks_neither_page(): void
    {
        $guide = $this->guide([['size' => 'M', 'width' => 61]]);
        $product = $this->product($guide);
        $admin = $this->admin();

        foreach (['"str"', 'true', '5', '{"type":"top"}', '{"type":"top","rows":"x"}', '["a"]', '[{"chest":90}]', '[{"size":"M","chest":[90]}]'] as $raw) {
            DB::table('size_guides')->where('id', $guide->id)->update(['chart' => $raw]);

            $this->get(route('product.show', $product))->assertOk();
            $this->actingAs($admin)->get(route('admin.size-guides.edit', $guide))->assertOk();
            $this->actingAs($admin)->get(route('admin.size-advisor-rules.edit'))->assertOk();
        }
    }

    public function test_the_off_switch_hides_the_button_but_not_the_size_guide(): void
    {
        $product = $this->product($this->guide([['size' => 'M', 'width' => 61]]));

        $this->get(route('product.show', $product))->assertOk()->assertSee('data-size-advisor-open', false);

        $this->save(['enabled' => '0'])->assertSessionHasNoErrors();

        $this->get(route('product.show', $product))->assertOk()
            ->assertDontSee('data-size-advisor-open', false)->assertSee('عرض لباس');
    }

    public function test_damaged_stored_rules_break_neither_page(): void
    {
        $product = $this->product($this->guide([['size' => 'M', 'width' => 61]]));
        $admin = $this->admin();

        foreach (['"abc"', '7', '{"table":{"M":{"chest":[1]}},"fit":"x"}', '{not json'] as $raw) {
            Setting::put(self::KEY, null);
            DB::table('settings')->where('key', self::KEY)->update(['value' => $raw]);
            Cache::flush();

            $this->get(route('product.show', $product))->assertOk()->assertSee('data-size-advisor-open', false);
            $this->actingAs($admin)->get(route('admin.size-advisor-rules.edit'))->assertOk();
        }
    }

    public function test_sizes_only_charts_are_accepted_for_clothes_and_refused_elsewhere(): void
    {
        $guide = $this->guide([['size' => 'M', 'width' => 61]]);
        $save = fn (string $type, array $sizes) => $this->actingAs($this->admin())->patch(route('admin.size-guides.update', $guide), [
            'name' => $guide->name, 'is_active' => 1, 'chart_present' => 1, 'chart_type' => $type,
            'chart' => array_map(fn ($size) => ['size' => $size], $sizes),
        ]);

        foreach (['top', 'pants'] as $type) {
            $save($type, ['S', 'M', 'L/XL', '2XL'])->assertSessionHasNoErrors();
            $this->assertSame(['S', 'M', 'L/XL', '2XL'], array_column($guide->fresh()->chartRows(), 'size'));
        }
        $save('shoes', ['M', 'L'])->assertSessionHasErrors('chart');
        $save('top', ['42', '44'])->assertSessionHasErrors('chart');
        $save('top', ['M', 'SIZE 1'])->assertSessionHasErrors('chart');
    }

    public function test_a_sizes_only_guide_says_so_instead_of_being_empty(): void
    {
        $product = $this->product($this->guide([['size' => 'M'], ['size' => 'L']]));

        $this->get(route('product.show', $product))->assertOk()
            ->assertSee('این محصول از جدول بدن فروشگاه پیروی می‌کند.')->assertSee(route('page', 'size-guide'), false);
    }
}
