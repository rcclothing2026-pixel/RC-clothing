@props(['src', 'alt' => '', 'sizes' => '100vw', 'eager' => false, 'hoverOnly' => false])
{{-- Responsive image: WebP srcset when variants exist, real width/height, lazy by default.
     eager      the one image visible first on the page (hero, main product photo).
     hoverOnly  a photo shown only on mouse hover: touch devices never download it. --}}
@php($srcset = \App\Support\ImageOptimizer::srcsetFor($src))
@php($dim = \App\Support\ImageOptimizer::dimensions($src))
<picture class="contents">
    @if ($hoverOnly)
        <source media="(hover: none)" srcset="data:image/gif;base64,R0lGODlhAQABAAAAACH5BAEKAAEALAAAAAABAAEAAAICTAEAOw==">
    @endif
    @if ($srcset)
        <source type="image/webp" srcset="{{ $srcset }}" sizes="{{ $sizes }}">
    @endif
    <img src="{{ $src }}" alt="{{ $alt }}" @if ($dim) width="{{ $dim[0] }}" height="{{ $dim[1] }}" @endif
         @if ($eager) fetchpriority="high" @else loading="lazy" @endif decoding="async" {{ $attributes }}>
</picture>
