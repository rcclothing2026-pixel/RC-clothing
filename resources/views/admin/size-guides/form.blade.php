@extends('admin.layout')

@section('title', $guide->exists ? 'ویرایش راهنمای سایز' : 'راهنمای سایز جدید')

@section('content')
    <div class="mb-6 flex items-center justify-between">
        <h1 class="text-xl font-bold text-brand-900">{{ $guide->exists ? 'ویرایش راهنمای سایز' : 'راهنمای سایز جدید' }}</h1>
        <a href="{{ route('admin.size-guides.index') }}" class="text-sm text-brand-500 hover:underline">بازگشت</a>
    </div>

    <form method="POST" action="{{ $guide->exists ? route('admin.size-guides.update', $guide) : route('admin.size-guides.store') }}"
          enctype="multipart/form-data"
          class="max-w-4xl space-y-5 rounded-card bg-white p-6 ring-1 ring-brand-100">
        @csrf
        @if ($guide->exists) @method('PATCH') @endif

        <div>
            <label class="mb-1 block text-sm font-medium text-brand-700">نام راهنما *</label>
            <input type="text" name="name" value="{{ old('name', $guide->name) }}" required placeholder="مثلاً راهنمای سایز تی‌شرت"
                   class="w-full rounded-lg border border-brand-200 px-3 py-2 text-sm">
            @error('name')<p class="mt-1 text-xs text-red-500">{{ $message }}</p>@enderror
        </div>

        <div>
            <label class="mb-1 block text-sm font-medium text-brand-700">تصویر راهنمای سایز (اختیاری)</label>
            <div class="flex items-start gap-4">
                <div class="grid h-28 w-28 shrink-0 place-items-center overflow-hidden rounded-lg bg-brand-50 text-center text-xs text-brand-300 ring-1 ring-brand-100">
                    @if ($guide->image_path)
                        <img src="{{ $guide->image_path }}" alt="" class="h-full w-full object-contain">
                    @else
                        بدون تصویر
                    @endif
                </div>
                <div class="space-y-2 pt-1">
                    <input type="file" name="image" accept="image/*"
                           class="block text-sm text-brand-600 file:mr-3 file:cursor-pointer file:rounded-lg file:border-0 file:bg-brand-100 file:px-3 file:py-2 file:text-sm file:font-medium file:text-brand-700 hover:file:bg-brand-200">
                    @if ($guide->image_path)
                        <label class="inline-flex items-center gap-2 text-xs text-red-500"><input type="checkbox" name="remove_image" value="1" class="rounded"> حذف تصویر فعلی</label>
                    @endif
                    <p class="text-xs text-brand-400">یک تصویر جدول سایز بگذارید. در پنجره روی صفحهٔ محصول نمایش داده می‌شود (می‌توانید به‌جای یا همراه با جدول HTML پایین استفاده کنید).</p>
                    @error('image')<p class="text-xs text-red-500">{{ $message }}</p>@enderror
                </div>
            </div>
        </div>

        <div>
            <label class="mb-1 block text-sm font-medium text-brand-700">محتوا (جدول سایز — HTML مجاز است، اختیاری)</label>
            <textarea name="content" rows="12" dir="auto"
                      class="w-full rounded-lg border border-brand-200 px-3 py-2 font-mono text-xs leading-6">{{ old('content', $guide->content) }}</textarea>
            <p class="mt-1 text-xs text-brand-400">می‌توانید یک جدول HTML بگذارید (table/tr/td). تگ‌های ناامن حذف می‌شوند. این محتوا در پنجرهٔ «راهنمای سایز» روی صفحهٔ محصول نمایش داده می‌شود.</p>
        </div>

        @php
            $chartRows = old('chart_present')
                ? array_values(old('chart', []))
                : collect($guide->chartRows())->map(function ($r) {
                    $row = \Illuminate\Support\Arr::only($r, ['size', 'width', 'length', 'inseam', 'insole']);
                    foreach (['chest', 'waist', 'hip', 'height', 'foot'] as $key) {
                        if (is_array($r[$key] ?? null) && count($r[$key]) === 2) {
                            [$row["{$key}_min"], $row["{$key}_max"]] = array_values($r[$key]);
                        }
                    }

                    return $row;
                })->all();
            $chartSetup = ['rows' => $chartRows, 'type' => old('chart_type', $guide->chart['type'] ?? null), 'saved' => \App\Models\Setting::get(\App\Http\Controllers\Admin\SizeAdvisorRulesController::KEY)];
        @endphp
        <template data-lazy="sizeChartForm">
        <fieldset x-data="sizeChartForm({{ \Illuminate\Support\Js::from($chartSetup) }})">
            <legend class="mb-1 text-sm font-medium text-brand-700">اندازه‌ها برای پیشنهاد سایز (سانتی‌متر، اختیاری)</legend>
            <p class="mb-3 text-xs leading-6 text-brand-500">«عرض»، «قد لباس» و «داخل پا» اندازهٔ خود لباس است وقتی صاف پهن شده (عرض از زیر بغل تا زیر بغل). «دور سینه، کمر، باسن»، «قد بدن» و «طول پا» اندازهٔ بدنِ مناسب آن سایز است. نام سایز آزاد است؛ نام‌هایی غیر از XS تا XXXXL دست‌کم یک اندازهٔ بدن لازم دارند.</p>
            {{-- Stays disabled without JS, so a save can never wipe the chart by accident. --}}
            <input type="hidden" name="chart_present" value="1" disabled x-init="$el.disabled = false">

            <label class="mb-2 flex flex-wrap items-center gap-2 text-sm text-brand-700">نوع کالا
                <select name="chart_type" x-model="type" x-init="$nextTick(() => $el.value = type)" class="rounded-lg border border-brand-200 px-3 py-2 text-sm">
                    <template x-for="(label, key) in types" :key="key"><option :value="key" x-text="label"></option></template>
                </select>
            </label>
            <div class="mb-2 flex flex-wrap items-center gap-2">
                <select aria-label="شروع از یک الگو" @change="usePreset($event.target.value); $event.target.value = ''" class="rounded-lg border border-brand-200 px-3 py-2 text-sm">
                    <option value="">شروع از یک الگو…</option>
                    <template x-for="preset in presets" :key="preset.id"><option :value="preset.id" x-text="preset.label"></option></template>
                </select>
                <select aria-label="افزودن اندازهٔ دیگر" @change="addField($event.target.value); $event.target.value = ''" class="rounded-lg border border-brand-200 px-3 py-2 text-sm">
                    <option value="">افزودن اندازهٔ دیگر…</option>
                    <template x-for="(label, key) in labels" :key="key"><option :value="key" x-text="label" :disabled="fields.includes(key)"></option></template>
                </select>
                <template x-for="field in fields" :key="field">
                    <span class="inline-flex items-center gap-1 rounded-lg bg-brand-50 ps-2 text-xs text-brand-700">
                        <span x-text="labels[field]"></span>
                        <button type="button" @click="removeField(field)" :aria-label="'حذف ستون ' + labels[field]" class="h-8 w-8 text-base text-red-500">&times;</button>
                    </span>
                </template>
            </div>
            <p x-show="note" x-text="note" role="status" class="mb-2 text-xs font-medium text-red-500"></p>

            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead>
                        <tr class="text-xs text-brand-500">
                            <th class="px-1 pb-1 text-start font-medium">سایز</th>
                            <template x-for="key in inputs()" :key="key"><th class="px-1 pb-1 text-start font-medium" x-text="heading(key)"></th></template>
                            <th><span class="sr-only">حذف</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        <template x-for="(row, i) in rows" :key="i">
                            <tr>
                                <td class="p-1"><input type="text" dir="auto" aria-label="سایز" x-model="row.size" :name="`chart[${i}][size]`" class="w-full min-w-20 rounded-lg border border-brand-200 px-2 py-1.5 text-center text-sm"></td>
                                <template x-for="key in inputs()" :key="key">
                                    <td class="p-1"><input type="text" dir="ltr" inputmode="decimal" :aria-label="heading(key)" x-model="row[key]" :name="`chart[${i}][${key}]`" class="w-full min-w-16 rounded-lg border border-brand-200 px-2 py-1.5 text-center text-sm"></td>
                                </template>
                                <td class="p-1"><button type="button" @click="rows.splice(i, 1)" aria-label="حذف ردیف" class="h-9 w-9 rounded-lg text-lg text-red-500 hover:bg-brand-50">&times;</button></td>
                            </tr>
                        </template>
                    </tbody>
                </table>
            </div>
            <button type="button" @click="addRow()" class="mt-2 rounded-lg bg-brand-100 px-3 py-2 text-sm font-medium text-brand-700 hover:bg-brand-200">افزودن ردیف</button>
            <p role="status" data-chart-status x-show="rows.length" x-text="status().text"
               :class="status().on ? 'border-green-600 text-green-700' : 'border-red-500 text-red-600'" class="mt-3 border-s-4 ps-3 text-xs font-medium leading-6"></p>
            @foreach (collect($errors->get('chart*'))->flatten()->unique() as $message)
                <p class="mt-1 text-xs text-red-500">{{ $message }}</p>
            @endforeach
        </fieldset>
        </template>

        <fieldset x-data="{ q: '' }">
            <legend class="mb-1 text-sm font-medium text-brand-700">کالاهای این راهنما</legend>
            <input type="hidden" name="products_present" value="1">
            <input type="search" x-model="q" @keydown.enter.prevent aria-label="جستجوی کالا" placeholder="جستجوی نام کالا…" class="w-full rounded-lg border border-brand-200 px-3 py-2 text-sm">
            <div class="mt-2 max-h-72 overflow-y-auto rounded-lg border border-brand-200">
                @forelse ($products as $product)
                    @php($mine = $guide->exists && $product->size_guide_id === $guide->id)
                    <label class="flex flex-wrap items-center gap-2 border-b border-brand-100 px-3 py-2 text-sm text-brand-800"
                           data-name="{{ mb_strtolower($product->name) }}" x-show="$el.dataset.name.includes(q.trim().toLowerCase())">
                        <input type="checkbox" name="product_ids[]" value="{{ $product->id }}" class="peer rounded"
                               @checked(old('products_present') ? in_array($product->id, old('product_ids', [])) : $mine)>
                        <span class="min-w-0 flex-1">{{ $product->name }}</span>
                        @if ($mine)
                            <input type="hidden" name="product_was[]" value="{{ $product->id }}">
                        @elseif ($product->sizeGuide)
                            <span class="text-xs text-brand-400">راهنمای فعلی: {{ $product->sizeGuide->name }}</span>
                            <span class="hidden w-full text-xs text-red-500 peer-checked:block">با ذخیره، از «{{ $product->sizeGuide->name }}» به این راهنما منتقل می‌شود.</span>
                        @endif
                    </label>
                @empty
                    <p class="px-3 py-2 text-sm text-brand-500">هنوز کالایی ثبت نشده.</p>
                @endforelse
            </div>
        </fieldset>

        <label class="inline-flex items-center gap-2 text-sm text-brand-700">
            <input type="checkbox" name="is_active" value="1" @checked(old('is_active', $guide->is_active)) class="rounded"> فعال
        </label>

        <div class="flex gap-3 pt-2">
            <button class="rounded-lg bg-brand-900 px-5 py-2 text-sm font-semibold text-white">ذخیره</button>
            <a href="{{ route('admin.size-guides.index') }}" class="rounded-lg px-5 py-2 text-sm text-brand-500 hover:bg-brand-50">انصراف</a>
        </div>
    </form>
@endsection
