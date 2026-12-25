<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Page;
use App\Models\Setting;
use App\Models\SizeGuide;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * The size advisor logic staff can change: one JSON setting, `size_advisor_rules`, in the
 * shape of DEFAULT_RULES in resources/js/size-advisor-core.js. The defaults live only there:
 * nothing saved means the core's own numbers. The limits below mirror RULE_LIMITS and LIMITS.
 */
class SizeAdvisorRulesController extends Controller
{
    public const KEY = 'size_advisor_rules';

    private const SIZES = ['XS', 'S', 'M', 'L', 'XL', 'XXL', 'XXXL', 'XXXXL'];

    private const BODY = ['chest' => [70, 150], 'waist' => [50, 150], 'hip' => [70, 160]];

    private const SINGLE = [
        'fit.chest' => [0, 15], 'fit.waist' => [0, 15], 'fit.hip' => [0, 15],
        'layers' => [0, 15],
        'minRoom.top' => [0, 40], 'minRoom.coat' => [0, 40], 'minRoom.dress' => [0, 40],
        'height' => [0, 3],
        'correct.male.chest' => [-15, 15], 'correct.male.waist' => [-15, 15], 'correct.male.hip' => [-15, 15],
        'correct.female.chest' => [-15, 15], 'correct.female.waist' => [-15, 15], 'correct.female.hip' => [-15, 15],
    ];

    public function edit(): View
    {
        $saved = Setting::get(self::KEY);

        return view('admin.size-guides.rules', [
            // The public size guide page has its own typed-in body table; the view says so.
            'sizePage' => Page::query()->where('is_home', false)->where('slug', 'size-guide')->first(),
            'setup' => [
                'saved' => is_array($saved) ? $saved : null,
                'old' => old('rules'),
                'errors' => (object) (session('errors')?->getBag('default')->toArray() ?? []),
                'guides' => SizeGuide::with('products.variants')->where('is_active', true)->orderBy('name')->get()
                    ->filter(fn (SizeGuide $g) => $g->chartRows() !== [] && ($g->chart['type'] ?? null) !== 'shoes')
                    // With the sizes its products sell, so the try-it box answers as the product page does.
                    ->map(fn (SizeGuide $g) => ['id' => $g->id, 'name' => $g->name, 'chart' => $g->chart, 'sizes' => collect($g->chartRows())->pluck('size')
                        ->merge($g->products->flatMap->variants->pluck('size'))->filter()->unique()->values()->all()])
                    ->values()->all(),
            ],
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $input = (array) $request->input('rules', []);
        $digits = array_merge(
            array_combine(mb_str_split('۰۱۲۳۴۵۶۷۸۹'), range(0, 9)),
            array_combine(mb_str_split('٠١٢٣٤٥٦٧٨٩'), range(0, 9)),
            ['٫' => '.', '−' => '-'],
        );
        array_walk_recursive($input, function (&$value) use ($digits) {
            // «۲-»: in a right-to-left line a negative number is often typed with the minus last.
            $value = is_string($value) ? preg_replace('/^([\d.]+)\s*-$/', '-$1', trim(strtr($value, $digits))) : $value;
        });
        $request->merge(['rules' => $input]);

        $rules = ['rules.enabled' => ['nullable', 'boolean']];
        foreach (self::SIZES as $size) {
            foreach (self::BODY as $measure => [$min, $max]) {
                $key = "rules.table.$size.$measure";
                $rules["$key.0"] = ['required', 'numeric', "between:$min,$max"];
                $rules["$key.1"] = ['required', 'numeric', "between:$min,$max", "gt:$key.0"];
            }
        }
        foreach (self::SINGLE as $key => [$min, $max]) {
            $rules["rules.$key"] = ['required', 'numeric', "between:$min,$max"];
        }

        $validator = Validator::make($request->all(), $rules, [
            'required' => 'این عدد لازم است.',
            'numeric' => 'اینجا فقط عدد بنویسید.',
            'between' => 'باید بین :min تا :max باشد.',
            'gt' => 'عدد «تا» باید از عدد «از» بزرگ‌تر باشد.',
        ]);
        $validator->after(function ($validator) use ($input) {
            foreach (array_keys(self::BODY) as $measure) {
                foreach (array_slice(self::SIZES, 1) as $i => $size) {
                    [$before, $now] = [data_get($input, 'table.'.self::SIZES[$i].".$measure"), data_get($input, "table.$size.$measure")];
                    if (! is_numeric($before[0] ?? null) || ! is_numeric($before[1] ?? null) || ! is_numeric($now[0] ?? null) || ! is_numeric($now[1] ?? null)) {
                        continue;
                    }
                    if ($now[0] <= $before[0] || $now[1] <= $before[1]) {
                        $validator->errors()->add("rules.table.$size.$measure.0", 'باید از سایز '.self::SIZES[$i].' بزرگ‌تر باشد.');
                    } elseif ($now[0] < $before[1] - 2) {
                        $validator->errors()->add("rules.table.$size.$measure.0", 'بیش از ۲ سانتی‌متر روی سایز '.self::SIZES[$i].' افتاده است.');
                    }
                }
            }
        });
        $validator->validate();

        // Only the known keys are stored, so what is saved is always complete and nothing extra.
        $value = ['enabled' => $request->boolean('rules.enabled')];
        foreach (self::SIZES as $size) {
            foreach (array_keys(self::BODY) as $measure) {
                data_set($value, "table.$size.$measure", [data_get($input, "table.$size.$measure.0") + 0, data_get($input, "table.$size.$measure.1") + 0]);
            }
        }
        foreach (array_keys(self::SINGLE) as $key) {
            data_set($value, $key, data_get($input, $key) + 0);
        }
        Setting::put(self::KEY, $value);

        return redirect()->route('admin.size-advisor-rules.edit')->with('success', 'منطق پیشنهاد سایز ذخیره شد.');
    }
}
