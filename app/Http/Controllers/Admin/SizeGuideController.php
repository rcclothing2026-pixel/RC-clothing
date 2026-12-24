<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Media;
use App\Models\Product;
use App\Models\SizeGuide;
use HTMLPurifier;
use HTMLPurifier_Config;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class SizeGuideController extends Controller
{
    public function index(): View
    {
        return view('admin.size-guides.index', [
            'guides' => SizeGuide::withCount('products')->latest()->get(),
        ]);
    }

    public function create(): View
    {
        return $this->form(new SizeGuide(['is_active' => true]));
    }

    public function store(Request $request): RedirectResponse
    {
        $this->assignProducts($request, SizeGuide::create($this->validated($request)));

        return redirect()->route('admin.size-guides.index')->with('success', 'راهنمای سایز ساخته شد.');
    }

    public function edit(SizeGuide $sizeGuide): View
    {
        return $this->form($sizeGuide);
    }

    private function form(SizeGuide $guide): View
    {
        return view('admin.size-guides.form', [
            'guide' => $guide,
            'products' => Product::query()->with('sizeGuide:id,name')->orderBy('name')->get(['id', 'name', 'size_guide_id']),
        ]);
    }

    /**
     * Applies only what changed on the form, and only to size_guide_id. A plain query:
     * no model events, so no stock, price or StoqS side effects.
     */
    private function assignProducts(Request $request, SizeGuide $guide): void
    {
        if (! $request->boolean('products_present')) {
            return;
        }
        $ticked = array_map('intval', (array) $request->input('product_ids', []));
        $was = array_map('intval', (array) $request->input('product_was', []));

        DB::table('products')->where('size_guide_id', $guide->id)->whereIn('id', array_diff($was, $ticked))->update(['size_guide_id' => null]);
        DB::table('products')->whereIn('id', array_diff($ticked, $was))->update(['size_guide_id' => $guide->id]);
    }

    public function update(Request $request, SizeGuide $sizeGuide): RedirectResponse
    {
        $sizeGuide->update($this->validated($request, $sizeGuide));
        $this->assignProducts($request, $sizeGuide);

        return redirect()->route('admin.size-guides.index')->with('success', 'راهنمای سایز به‌روزرسانی شد.');
    }

    public function destroy(SizeGuide $sizeGuide): RedirectResponse
    {
        // Products keep working — size_guide_id just becomes null on the FK side.
        $sizeGuide->products()->update(['size_guide_id' => null]);
        $sizeGuide->delete();

        return back()->with('success', 'راهنمای سایز حذف شد.');
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?SizeGuide $guide = null): array
    {
        if (is_array($request->input('chart'))) {
            $request->merge(['chart' => $this->chartInput($request->input('chart'))]);
        }

        $v = $request->validate([
            'chart' => ['nullable', 'array', 'max:40', $this->uniqueSizes(...), $this->measuredOrLetters((string) $request->input('chart_type'))],
            'chart_type' => ['required_with:chart', Rule::in(['top', 'coat', 'dress', 'pants', 'height', 'shoes'])],
            'chart.*.size' => ['required', 'string', 'max:20'],
            'chart.*.width' => ['nullable', 'numeric', 'between:20,100'],
            'chart.*.length' => ['nullable', 'numeric', 'between:20,120'],
            'chart.*.inseam' => ['nullable', 'numeric', 'between:30,120'],
            'chart.*.insole' => ['nullable', 'numeric', 'between:15,35'],
            ...$this->rangeRules(),
            'products_present' => ['nullable', 'boolean'],
            'product_ids' => ['nullable', 'array'],
            'product_ids.*' => ['integer', 'exists:products,id'],
            'product_was' => ['nullable', 'array'],
            'product_was.*' => ['integer'],
            'name' => ['required', 'string', 'max:120'],
            'content' => ['nullable', 'string'],
            'image' => ['nullable', 'image', 'max:8192'],
            'remove_image' => ['nullable', 'boolean'],
            'is_active' => ['nullable', 'boolean'],
        ], [
            'chart.*.size.required' => 'برای هر ردیف اندازه‌ها، سایز را بنویسید.',
            'chart.*.width.between' => 'عرض لباس باید بین ۲۰ تا ۱۰۰ سانتی‌متر باشد.',
            'chart.*.length.between' => 'قد لباس باید بین ۲۰ تا ۱۲۰ سانتی‌متر باشد.',
            'chart.*.inseam.between' => 'داخل پا باید بین ۳۰ تا ۱۲۰ سانتی‌متر باشد.',
            'chart.*.insole.between' => 'طول درج‌شده (کفی) باید بین ۱۵ تا ۳۵ سانتی‌متر باشد.',
            'chart.*.height_min.between' => 'قد بدن باید بین ۴۰ تا ۲۳۰ سانتی‌متر باشد.',
            'chart.*.height_max.between' => 'قد بدن باید بین ۴۰ تا ۲۳۰ سانتی‌متر باشد.',
            'chart.*.foot_min.between' => 'طول پا باید بین ۱۵ تا ۳۵ سانتی‌متر باشد.',
            'chart.*.foot_max.between' => 'طول پا باید بین ۱۵ تا ۳۵ سانتی‌متر باشد.',
            'chart.*.*.between' => 'دور بدن باید بین ۳۰ تا ۲۰۰ سانتی‌متر باشد.',
            'chart.*.*.gte' => 'عدد «تا» نباید از عدد «از» کمتر باشد.',
            'chart.*.*.numeric' => 'اندازه‌ها باید عدد باشند.',
        ]);

        // Image: a new upload wins, then explicit remove, else keep existing.
        $imagePath = $guide?->image_path;
        if ($request->hasFile('image')) {
            $imagePath = Media::createFromUploadedFile(
                $request->file('image'), 'size-guides', $v['name'], (int) $request->user()?->id
            )->url;
        } elseif ($request->boolean('remove_image')) {
            $imagePath = null;
        }

        $data = [
            'name' => $v['name'],
            'content' => $this->purify($v['content'] ?? ''),
            'image_path' => $imagePath,
            'is_active' => $request->boolean('is_active'),
        ];

        // Only the grid (which sends this marker) may change the chart.
        if ($request->boolean('chart_present')) {
            $rows = $this->chartRows($v['chart'] ?? []);
            $data['chart'] = $rows ? ['type' => $v['chart_type'], 'rows' => $rows] : null;
        }

        return $data;
    }

    private const RANGES = ['chest' => '30,200', 'waist' => '30,200', 'hip' => '30,200', 'height' => '40,230', 'foot' => '15,35'];

    /** @return array<string, list<string>> */
    private function rangeRules(): array
    {
        $rules = [];
        foreach (self::RANGES as $key => $limits) {
            $rules["chart.*.{$key}_min"] = ['nullable', 'numeric', "between:$limits"];
            $rules["chart.*.{$key}_max"] = ['nullable', 'numeric', "between:$limits", "gte:chart.*.{$key}_min"];
        }

        return $rules;
    }

    /** «2XL» and «XXL», or «SIZE 1» and «1», are one size to the advisor. */
    private function uniqueSizes(string $attribute, mixed $rows, \Closure $fail): void
    {
        $seen = [];
        foreach ((array) $rows as $row) {
            $key = $this->sizeKey((string) ($row['size'] ?? ''));
            if ($key !== '' && isset($seen[$key])) {
                $fail('سایز «'.$row['size'].'» تکراری است.');
            }
            $seen[$key] = true;
        }
    }

    private function sizeKey(string $size): string
    {
        $key = preg_replace('/\s+/u', ' ', mb_strtoupper(trim($size)));
        $key = preg_replace('/^(SIZE|سایز|EUR?)\s*(?=\S)/u', '', $key);

        return ['2XL' => 'XXL', '3XL' => 'XXXL', '4XL' => 'XXXXL', 'ONE SIZE' => 'FREE', 'FREE SIZE' => 'FREE'][$key] ?? $key;
    }

    /** A row without a single number is fine only where the shop's body table can fill it in. */
    private function measuredOrLetters(string $type): \Closure
    {
        return function (string $attribute, mixed $rows, \Closure $fail) use ($type) {
            foreach ((array) $rows as $row) {
                if (array_filter(\Illuminate\Support\Arr::except((array) $row, 'size'), fn ($value) => $value !== null) !== []) {
                    continue;
                }
                $letters = collect(preg_split('#\s*[/-]\s*#', $this->sizeKey((string) ($row['size'] ?? ''))))
                    ->every(fn ($part) => in_array($this->sizeKey($part), ['XS', 'S', 'M', 'L', 'XL', 'XXL', 'XXXL', 'XXXXL'], true));
                if (! $letters || ! in_array($type, ['top', 'coat', 'dress', 'pants'], true)) {
                    $fail('ردیف «'.($row['size'] ?? '').'» عرض لباس یا دست‌کم یک اندازهٔ بدن لازم دارد. فقط سایزهای حرفی (S، M، L و مانند آن) در بالاتنه، کت، پیراهن و شلوار بدون عدد پذیرفته می‌شوند.');
                }
            }
        };
    }

    /** Latin digits, null for blank cells, fully blank rows dropped, one number = a range of one. */
    private function chartInput(array $rows): array
    {
        $digits = array_merge(
            array_combine(mb_str_split('۰۱۲۳۴۵۶۷۸۹'), range(0, 9)),
            array_combine(mb_str_split('٠١٢٣٤٥٦٧٨٩'), range(0, 9)),
            ['٫' => '.'],
        );

        $rows = array_map(function ($row) use ($digits) {
            $row = array_map(function ($value) use ($digits) {
                $value = is_string($value) ? trim(strtr($value, $digits)) : $value;

                return $value === '' ? null : $value;
            }, (array) $row);

            foreach (array_keys(self::RANGES) as $key) {
                [$min, $max] = [$row["{$key}_min"] ?? null, $row["{$key}_max"] ?? null];
                if ($min !== null || $max !== null) {
                    [$row["{$key}_min"], $row["{$key}_max"]] = [$min ?? $max, $max ?? $min];
                }
            }

            return $row;
        }, $rows);

        return array_values(array_filter($rows, fn ($row) => array_filter($row, fn ($value) => $value !== null) !== []));
    }

    private function chartRows(array $rows): array
    {
        return array_values(array_map(function ($row) {
            $out = ['size' => $row['size']];
            foreach (['width', 'length', 'inseam', 'insole'] as $key) {
                if (isset($row[$key])) {
                    $out[$key] = $row[$key] + 0;
                }
            }
            foreach (array_keys(self::RANGES) as $key) {
                if (isset($row["{$key}_min"], $row["{$key}_max"])) {
                    $out[$key] = [$row["{$key}_min"] + 0, $row["{$key}_max"] + 0];
                }
            }

            return $out;
        }, $rows));
    }

    /** Allow a safe subset of table/text HTML for the sizing table. */
    private function purify(string $html): string
    {
        if (trim($html) === '') {
            return '';
        }
        $config = HTMLPurifier_Config::createDefault();
        $config->set('HTML.Allowed', 'p,br,b,strong,i,em,u,ul,ol,li,h3,h4,small,table,thead,tbody,tr,th[colspan|rowspan],td[colspan|rowspan],span,div');
        $config->set('Cache.SerializerPath', storage_path('app/htmlpurifier'));
        if (! is_dir(storage_path('app/htmlpurifier'))) {
            @mkdir(storage_path('app/htmlpurifier'), 0775, true);
        }

        return (new HTMLPurifier($config))->purify($html);
    }
}
