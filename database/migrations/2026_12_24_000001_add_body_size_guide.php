<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Products here have no size guide. Adds one with the body chest chart published on
 * /page/size-guide and gives it to S-XL products that have none. Does nothing when
 * an active guide already has a chart.
 */
return new class extends Migration
{
    private const CHEST = ['S' => [88, 92], 'M' => [94, 98], 'L' => [100, 104], 'XL' => [106, 110]];

    public function up(): void
    {
        if (DB::table('size_guides')->where('is_active', true)->whereNotNull('chart')->exists()) {
            return;
        }

        $rows = [];
        $html = '';
        foreach (self::CHEST as $size => $chest) {
            $rows[] = compact('size', 'chest');
            $html .= "<tr><td>$size</td><td>$chest[0]–$chest[1]</td></tr>";
        }

        $guide = DB::table('size_guides')->insertGetId([
            'name' => 'راهنمای سایز بدن',
            'content' => '<table><tr><th>سایز / Size</th><th>دور سینه / Chest (cm)</th></tr>'.$html.'</table>',
            'chart' => json_encode(['type' => 'top', 'rows' => $rows]),
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $products = DB::table('product_variants')->whereNotNull('size')->get(['product_id', 'size'])
            ->groupBy('product_id')
            ->filter(fn ($variants) => $variants->map(fn ($v) => strtoupper(trim($v->size)))
                ->intersect(array_keys(self::CHEST))->unique()->count() >= 2)
            ->keys();

        DB::table('products')->whereNull('size_guide_id')->whereIn('id', $products->all())->update(['size_guide_id' => $guide]);
    }

    // The guide and its assignments may have been edited since; leave them.
    public function down(): void {}
};
