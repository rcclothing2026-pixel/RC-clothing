<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Generates a lightweight inline SVG placeholder so the storefront looks
 * complete without external image CDNs (which can be blocked in Iran). These
 * are replaced by real product photos uploaded via the admin.
 */
class PlaceholderController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $w = (int) min(2000, max(100, $request->integer('w', 800)));
        $h = (int) min(2600, max(100, $request->integer('h', 1000)));
        // One calm placeholder: the brand mark on the brand's light surface.
        $size = (int) round(min($w, $h) * 0.24);
        $mark = \Illuminate\Support\Facades\Blade::render('<x-brand-sign class="" :x="$x" :y="$y" :width="$s" :height="$s" />', [
            's' => $size, 'x' => (int) (($w - $size) / 2), 'y' => (int) (($h - $size) / 2),
        ]);

        $svg = <<<SVG
            <svg xmlns="http://www.w3.org/2000/svg" width="$w" height="$h" viewBox="0 0 $w $h" color="#6e77a0">
              <rect width="$w" height="$h" fill="#d5d8e4"/>
              $mark
            </svg>
            SVG;

        return response($svg, 200, [
            'Content-Type' => 'image/svg+xml',
            'Cache-Control' => 'public, max-age=86400',
        ]);
    }
}
