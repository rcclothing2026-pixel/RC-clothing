@extends('admin.layout')

@section('title', 'منطق پیشنهاد سایز')

@section('content')
    @php
        $input = 'w-full min-w-14 rounded-lg border border-brand-200 px-2 py-1.5 text-center text-sm';
        // Narrow enough for six boxes and the size name on a 375px phone without sideways scrolling.
        $cell = 'w-full min-w-10 rounded-lg border border-brand-200 px-0.5 py-1.5 text-center text-sm';
        $card = 'rounded-card bg-white p-4 ring-1 ring-brand-100 sm:p-6';
        $heading = 'text-sm font-semibold text-brand-800';
        $help = 'mt-1 text-xs leading-6 text-brand-500';
        $err = 'mt-1 text-xs leading-5 text-red-500';
        $measures = ['chest' => 'دور سینه', 'waist' => 'دور کمر', 'hip' => 'دور باسن'];
    @endphp
    <div class="mb-6 flex items-center justify-between gap-3">
        <h1 class="text-xl font-bold text-brand-900">منطق پیشنهاد سایز</h1>
        <a href="{{ route('admin.size-guides.index') }}" class="text-sm text-brand-500 hover:underline">راهنماهای سایز</a>
    </div>

    <template data-lazy="sizeRules">
    <div x-data="sizeRules({{ \Illuminate\Support\Js::from($setup) }})" class="space-y-5 lg:grid lg:grid-cols-[minmax(0,1fr)_17rem] lg:items-start lg:gap-5 lg:space-y-0">
        <form method="POST" action="{{ route('admin.size-advisor-rules.update') }}" class="min-w-0 space-y-5" novalidate>
            @csrf @method('PUT')
            <p x-show="Object.keys(errors).length" role="alert" class="rounded-lg bg-red-50 px-4 py-3 text-sm text-red-600">ذخیره نشد. خطاهای کنار خانه‌ها را درست کنید.</p>

            <section class="{{ $card }}">
                <label class="flex items-center gap-3 text-sm font-semibold text-brand-800">
                    <input type="checkbox" name="rules[enabled]" value="1" x-model="form.enabled" class="h-5 w-5">
                    پیشنهاد سایز در فروشگاه نمایش داده شود
                </label>
                <p class="{{ $help }}">اگر خاموش باشد دکمهٔ «سایز من را پیدا کن» در هیچ محصولی دیده نمی‌شود. راهنمای سایز محصولات مثل قبل کار می‌کند.</p>
            </section>

            <section class="{{ $card }}">
                <h2 class="{{ $heading }}">جدول بدن (سانتی‌متر)</h2>
                <p class="{{ $help }}">سایز را همین جدول تعیین می‌کند. اگر راهنمای سایز یک محصول اندازهٔ بدنِ خودش را داشته باشد، همان مقدم است.</p>
                <p class="{{ $help }}">صفحهٔ «راهنمای سایز» فروشگاه جدول بدن جداگانه‌ای دارد که دستی نوشته شده و با تغییر این جدول عوض نمی‌شود.
                    <a href="{{ $sizePage ? route('admin.pages.edit', $sizePage) : route('page', 'size-guide') }}" target="_blank" class="font-medium text-brand-700 underline underline-offset-4">{{ $sizePage ? 'ویرایش آن صفحه' : 'دیدن آن صفحه' }}</a>
                </p>
                <div class="mt-3 overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead>
                            <tr class="text-xs text-brand-500">
                                <th rowspan="2" class="px-1 text-start font-medium">سایز</th>
                                @foreach ($measures as $label)<th colspan="2" class="px-1 pb-1 font-medium">{{ $label }}</th>@endforeach
                            </tr>
                            <tr class="text-xs text-brand-500">
                                @foreach ($measures as $label)<th class="px-1 pb-1 font-medium">از</th><th class="px-1 pb-1 font-medium">تا</th>@endforeach
                            </tr>
                        </thead>
                        <tbody>
                            <template x-for="size in sizes" :key="size">
                                <tr x-show="more || size !== 'XXXXL'">
                                    <th class="px-1 text-start align-top text-xs font-semibold leading-9 text-brand-700" x-text="size" dir="ltr"></th>
                                    @foreach ($measures as $measure => $label)
                                        @foreach ([0, 1] as $end)
                                            <td class="p-0.5 align-top">
                                                <input type="text" dir="ltr" inputmode="numeric" class="{{ $cell }}" :class="{ '!border-red-500': error(`rules.table.${size}.{{ $measure }}.{{ $end }}`) }"
                                                       :name="`rules[table][${size}][{{ $measure }}][{{ $end }}]`" x-model="form.table[size].{{ $measure }}[{{ $end }}]"
                                                       :aria-label="`{{ $label }} {{ $end ? 'تا' : 'از' }}، سایز ${size}`">
                                                <p class="{{ $err }}" x-show="error(`rules.table.${size}.{{ $measure }}.{{ $end }}`)" x-text="error(`rules.table.${size}.{{ $measure }}.{{ $end }}`)"></p>
                                            </td>
                                        @endforeach
                                    @endforeach
                                </tr>
                            </template>
                        </tbody>
                    </table>
                </div>
                <button type="button" @click="more = ! more" class="mt-2 text-xs font-medium text-brand-700 underline underline-offset-4" x-text="more ? 'کمتر' : 'بیشتر (XXXXL)'"></button>
            </section>

            @php
                $groups = [
                    ['پسند پوشش', 'کسی که «جذب» بزند این‌قدر از بدنش کم و کسی که «آزاد» بزند این‌قدر به آن اضافه می‌شود.', ['fit.chest' => 'سینه', 'fit.waist' => 'کمر', 'fit.hip' => 'باسن'], 'سانتی‌متر'],
                    ['لباس ضخیم زیر کت', 'جایی که برای لباس زیرِ کت و کاپشن در سینه در نظر گرفته می‌شود.', ['layers' => 'اضافهٔ دور سینه'], 'سانتی‌متر'],
                    ['کمترین آزادی لباس روی سینه', 'اگر لباسی تنگ‌تر از این دوخته شده باشد، یک سایز بزرگ‌تر پیشنهاد می‌شود.', ['minRoom.top' => 'تی‌شرت و بالاتنه', 'minRoom.coat' => 'کت و کاپشن', 'minRoom.dress' => 'پیراهن'], 'سانتی‌متر'],
                    ['اثر قد', 'برای هر ۱۰ سانتی‌متر قدِ بیشتر یا کمتر از ۱۷۵، دور سینه این‌قدر بیشتر یا کمتر حساب می‌شود تا قدبلندها لباس بلندتر بگیرند.', ['height' => 'سانتی‌متر سینه'], 'سانتی‌متر'],
                    ['اصلاح برآورد از قد و وزن، مردانه', "اگر مشتری‌ها می‌گویند سایز پیشنهادی بزرگ است، عدد منفی بنویسید (مثلاً \u{2066}-۲\u{2069}). اگر کوچک است، عدد مثبت.", ['correct.male.chest' => 'سینه', 'correct.male.waist' => 'کمر', 'correct.male.hip' => 'باسن'], 'سانتی‌متر'],
                    ['اصلاح برآورد از قد و وزن، زنانه', 'همان اصلاح برای فرم بدن زنانه.', ['correct.female.chest' => 'سینه', 'correct.female.waist' => 'کمر', 'correct.female.hip' => 'باسن'], 'سانتی‌متر'],
                ];
            @endphp
            <div class="grid gap-5 sm:grid-cols-2 lg:grid-cols-1 xl:grid-cols-2">
                @foreach ($groups as [$title, $text, $fields, $unit])
                    <section class="{{ $card }}">
                        <h2 class="{{ $heading }}">{{ $title }} <span class="font-normal text-brand-500">({{ $unit }})</span></h2>
                        <p class="{{ $help }}">{{ $text }}</p>
                        <div class="mt-3 flex gap-2">
                            @foreach ($fields as $path => $label)
                                <label class="min-w-0 flex-1 text-xs text-brand-700">{{ $label }}
                                    <input type="text" dir="ltr" inputmode="text" class="{{ $input }} mt-1" :class="{ '!border-red-500': error('rules.{{ $path }}') }"
                                           name="rules[{{ str_replace('.', '][', $path) }}]" x-model="form.{{ $path }}">
                                    <span class="{{ $err }} block" x-show="error('rules.{{ $path }}')" x-text="error('rules.{{ $path }}')"></span>
                                </label>
                            @endforeach
                        </div>
                    </section>
                @endforeach
            </div>

            <div class="flex flex-wrap items-center gap-3">
                <button type="submit" class="rounded-lg bg-brand-900 px-5 py-2.5 text-sm font-semibold text-white hover:bg-brand-800">ذخیره</button>
                <button type="button" @click="restore()" class="rounded-lg bg-brand-100 px-4 py-2.5 text-sm font-medium text-brand-700 hover:bg-brand-200">بازگشت به پیش‌فرض</button>
                <span class="text-xs text-brand-500">تا «ذخیره» نزنید چیزی در فروشگاه تغییر نمی‌کند.</span>
            </div>
        </form>

        <section class="{{ $card }} lg:sticky lg:top-4 lg:max-h-[calc(100vh-2rem)] lg:overflow-y-auto lg:p-4" data-try>
            <h2 class="{{ $heading }}">امتحان کنید</h2>
            <p class="{{ $help }}">پیش از ذخیره ببینید تغییر شما برای یک مشتریِ نمونه چه پیشنهادی می‌دهد.</p>
            <div role="status" class="mt-3 border-s-4 border-brand-900 ps-3">
                <p data-try-result class="text-base font-bold text-brand-900" x-text="verdict()"></p>
                <p class="mt-1 text-xs text-brand-500" x-text="estimate()"></p>
                <p class="mt-1 text-xs text-red-500" x-show="ignored()">بعضی خانه‌ها خالی یا نامعتبرند و به‌جای آن‌ها عدد پیش‌فرض حساب شده است.</p>
            </div>
            <div class="mt-3 grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-2">
                <label class="text-xs text-brand-700">قد (سانتی‌متر)<input type="text" inputmode="numeric" dir="ltr" x-model="test.height" name="try_height" class="{{ $input }} mt-1"></label>
                <label class="text-xs text-brand-700">وزن (کیلوگرم)<input type="text" inputmode="numeric" dir="ltr" x-model="test.weight" name="try_weight" class="{{ $input }} mt-1"></label>
                <label class="text-xs text-brand-700">دور سینه (اختیاری)<input type="text" inputmode="numeric" dir="ltr" x-model="test.chest" name="try_chest" class="{{ $input }} mt-1"></label>
                <label class="text-xs text-brand-700">فرم بدن
                    <select x-model="test.body" class="{{ $input }} mt-1"><option value="male">مردانه</option><option value="female">زنانه</option></select>
                </label>
                <label class="text-xs text-brand-700">پسند پوشش
                    <select x-model="test.fit" class="{{ $input }} mt-1"><option value="snug">جذب</option><option value="regular">معمولی</option><option value="loose">آزاد</option></select>
                </label>
                <label class="text-xs text-brand-700 lg:col-span-2">راهنمای سایز
                    <select x-model="test.chart" name="try_chart" class="{{ $input }} mt-1">
                        <template x-for="c in charts" :key="c.id"><option :value="c.id" x-text="c.name"></option></template>
                    </select>
                </label>
            </div>
            <label class="mt-3 flex items-center gap-2 text-xs text-brand-700" x-show="chosen().chart?.type === 'coat'"><input type="checkbox" x-model="test.layers">زیرش لباس ضخیم می‌پوشد</label>
        </section>
    </div>
    </template>
@endsection
