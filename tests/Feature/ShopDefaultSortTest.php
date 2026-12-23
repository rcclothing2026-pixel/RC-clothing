<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ShopDefaultSortTest extends TestCase
{
    use RefreshDatabase;

    public function test_default_sort_puts_photo_and_in_stock_first_and_explicit_sorts_are_unchanged(): void
    {
        $category = Category::create(['name' => 'c', 'slug' => 'c-sort', 'is_active' => true]);
        $make = function (string $slug, bool $photo, int $stock, int $daysAgo, int $price) use ($category) {
            $p = Product::create(['category_id' => $category->id, 'name' => $slug, 'slug' => $slug, 'price' => $price, 'is_active' => true]);
            $p->forceFill(['created_at' => now()->subDays($daysAgo)])->save();
            $p->variants()->create(['sku' => $slug, 'stock_qty' => $stock, 'is_active' => true]);
            if ($photo) {
                $p->images()->create(['path' => '/img/x.jpg', 'position' => 0]);
            }
        };
        $make('ready-old', true, 3, 10, 100);
        $make('no-photo', false, 3, 1, 200);
        $make('sold-out', true, 0, 2, 300);
        $make('ready-new', true, 3, 5, 400);

        $order = fn (string $query) => $this->get('/shop'.$query)->assertOk()
            ->viewData('products')->pluck('slug')->all();

        $this->assertSame(['ready-new', 'ready-old', 'no-photo', 'sold-out'], $order(''));
        $this->assertSame(['no-photo', 'sold-out', 'ready-new', 'ready-old'], $order('?sort=newest'));
        $this->assertSame(['ready-old', 'no-photo', 'sold-out', 'ready-new'], $order('?sort=price_asc'));
        $this->assertSame(['ready-new', 'sold-out', 'no-photo', 'ready-old'], $order('?sort=price_desc'));
    }
}
