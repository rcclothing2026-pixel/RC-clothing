<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ResponsiveImageTest extends TestCase
{
    private function storeImage(): void
    {
        Storage::fake('public');
        ob_start();
        imagepng(imagecreatetruecolor(30, 40));
        Storage::disk('public')->put('products/a.png', ob_get_clean());
        Storage::disk('public')->put('products/a.png.600.webp', 'x');
    }

    public function test_it_uses_small_webp_files_and_real_dimensions(): void
    {
        $this->storeImage();

        $html = Blade::render('<x-img src="/storage/products/a.png" alt="نمونه" class="c" />');

        $this->assertStringContainsString('a.png.600.webp 600w', $html);
        $this->assertStringContainsString('width="30" height="40"', $html);
        $this->assertStringContainsString('loading="lazy"', $html);
        $this->assertStringNotContainsString('hover: none', $html);
    }

    public function test_hover_photos_are_skipped_on_touch_and_eager_photos_are_not_lazy(): void
    {
        $this->storeImage();

        $this->assertStringContainsString('media="(hover: none)"', Blade::render('<x-img src="/storage/products/a.png" hover-only />'));
        $eager = Blade::render('<x-img src="/storage/products/a.png" eager />');
        $this->assertStringContainsString('fetchpriority="high"', $eager);
        $this->assertStringNotContainsString('loading="lazy"', $eager);
    }

    public function test_images_outside_this_server_and_path_tricks_are_left_alone(): void
    {
        foreach (['https://example.com/x.jpg', '/img/../.env', '/placeholder?w=1&label=x', ''] as $src) {
            $this->assertNull(\App\Support\ImageOptimizer::dimensions($src));
            $this->assertNull(\App\Support\ImageOptimizer::srcsetFor($src));
        }
    }

    public function test_a_palette_png_gets_a_real_webp_and_an_empty_one_is_never_used(): void
    {
        Storage::fake('public');
        $img = imagecreate(700, 20); // palette image
        imagecolorallocate($img, 200, 30, 30);
        ob_start();
        imagepng($img);
        Storage::disk('public')->put('pages/p.png', ob_get_clean());

        $this->assertTrue(\App\Support\ImageOptimizer::optimize('pages/p.png'));
        $this->assertGreaterThan(0, Storage::disk('public')->size('pages/p.png.webp'));
        $this->assertGreaterThan(0, Storage::disk('public')->size('pages/p.png.600.webp'));

        Storage::disk('public')->put('pages/q.png', 'x');
        Storage::disk('public')->put('pages/q.png.webp', '');
        $this->assertNull(\App\Support\ImageOptimizer::srcsetFor('/storage/pages/q.png'));
    }
}
