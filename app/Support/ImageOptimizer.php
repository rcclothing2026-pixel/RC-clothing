<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Lightweight GD-based image pipeline. Generates WebP siblings for an
 * uploaded image at three widths (original, 1200, 600) so the front-end
 * can serve responsive srcsets. No external dependencies — everything is
 * stdlib (intentional, since the Iran host can't always pull composer
 * packages). All errors are swallowed: a bad image must never fail the
 * upload itself.
 *
 * Naming convention next to a `foo.jpg` source:
 *   foo.jpg.webp          ← full-size WebP, same dimensions
 *   foo.jpg.1200.webp     ← max-width 1200px WebP
 *   foo.jpg.600.webp      ← max-width 600px WebP
 */
class ImageOptimizer
{
    public const WIDTHS = [600, 1200];

    public const QUALITY = 82;

    /**
     * Generate the WebP variants for a stored file path on the public disk.
     * Returns true on full success, false on any failure (logged).
     */
    public static function optimize(string $relativePath, string $disk = 'public'): bool
    {
        if (! function_exists('imagewebp')) {
            return false; // GD without WebP — opt out silently
        }
        try {
            $abs = Storage::disk($disk)->path($relativePath);
            if (! is_file($abs) || ! is_readable($abs)) {
                return false;
            }
            $src = self::loadGd($abs);
            if ($src === null) {
                return false;
            }

            // Full-size .webp sibling
            if (! imagewebp($src, $abs.'.webp', self::QUALITY) || ! filesize($abs.'.webp')) {
                @unlink($abs.'.webp');
                Log::warning('[image-optimizer] empty webp', ['path' => $relativePath]);

                return false;
            }

            // Downscaled variants
            $srcW = imagesx($src);
            $srcH = imagesy($src);
            foreach (self::WIDTHS as $w) {
                if ($srcW <= $w) {
                    continue;
                }
                $h = (int) round($srcH * ($w / $srcW));
                $dst = imagecreatetruecolor($w, $h);
                imagealphablending($dst, false);
                imagesavealpha($dst, true);
                imagecopyresampled($dst, $src, 0, 0, 0, 0, $w, $h, $srcW, $srcH);
                imagewebp($dst, $abs.'.'.$w.'.webp', self::QUALITY);
                imagedestroy($dst);
            }
            imagedestroy($src);

            // Bust the per-image existence cache so subsequent renders pick
            // up the freshly written variants without a server restart.
            Cache::memo()->forget(self::cacheKey($relativePath));

            return true;
        } catch (Throwable $e) {
            Log::warning('[image-optimizer] failed', ['path' => $relativePath, 'error' => $e->getMessage()]);

            return false;
        }
    }

    /**
     * Given a public URL (e.g. /storage/products/foo.jpg), return a
     * Tailwind-friendly srcset string when WebP variants exist on disk,
     * or null otherwise. The result is cached for a day per image — the
     * filesystem checks are cheap individually but a 24-card listing
     * would otherwise hit 96 stats per request.
     */
    public static function srcsetFor(string $url): ?string
    {
        $rel = self::urlToRelativePath($url);
        if ($rel === null) {
            return self::staticSrcset($url);
        }

        return self::info($rel)['srcset'];
    }

    /**
     * srcset and pixel size of a stored image, in one cache entry (<x-img> needs both, on every image).
     * @return array{srcset: ?string, dim: ?array{int, int}}
     */
    private static function info(string $rel): array
    {
        // Incomplete answers are kept only briefly: the WebP files may still be on their way.
        $ttl = fn (array $info) => $info['srcset'] && $info['dim'] ? 86400 : 300;

        return Cache::memo()->remember(self::cacheKey($rel), $ttl, function () use ($rel) {
            $disk = Storage::disk('public');
            $parts = [];
            foreach (self::WIDTHS as $w) {
                if (self::usable($disk, $rel.'.'.$w.'.webp')) {
                    $parts[] = $disk->url($rel.'.'.$w.'.webp').' '.$w.'w';
                }
            }
            if (self::usable($disk, $rel.'.webp')) {
                $parts[] = $disk->url($rel.'.webp').' 1600w';
            }

            return [
                'srcset' => $parts ? implode(', ', $parts) : null,
                'dim' => self::measure($disk->path($rel)),
            ];
        });
    }

    /** Same as srcsetFor() for images shipped in public/img (same naming, committed files). */
    private static function staticSrcset(string $url): ?string
    {
        $file = self::staticPath($url);
        if ($file === null) {
            return null;
        }
        $path = parse_url($url, PHP_URL_PATH);
        $parts = [];
        foreach (self::WIDTHS as $w) {
            if (is_file($file.'.'.$w.'.webp')) {
                $parts[] = $path.'.'.$w.'.webp '.$w.'w';
            }
        }
        if (is_file($file.'.webp')) {
            $parts[] = $path.'.webp 1920w';
        }

        return $parts ? implode(', ', $parts) : null;
    }

    /**
     * Pixel size of a local image as [width, height], or null when it is not on
     * this server. Goes in the width/height attributes so the page does not jump
     * while images load. File names are hashes, so the answer can be kept long.
     */
    public static function dimensions(string $url): ?array
    {
        $rel = self::urlToRelativePath($url);
        if ($rel !== null) {
            return self::info($rel)['dim'];
        }
        $file = self::staticPath($url);

        return $file === null ? null
            : Cache::memo()->remember('image-opt:dim:'.md5($file), now()->addDays(30), fn () => self::measure($file));
    }

    /** @return array{int, int}|null */
    private static function measure(string $file): ?array
    {
        $size = is_file($file) ? @getimagesize($file) : false;

        return $size && $size[0] > 0 && $size[1] > 0 ? [$size[0], $size[1]] : null;
    }

    /** Absolute path of an image under public/img, or null for anything else. */
    private static function staticPath(string $url): ?string
    {
        $path = (string) parse_url($url, PHP_URL_PATH);

        return str_starts_with($path, '/img/') && ! str_contains($path, '..') ? public_path($path) : null;
    }

    /** Return the full-size .webp URL if it exists, or null. */
    public static function webpUrl(string $url): ?string
    {
        $rel = self::urlToRelativePath($url);
        if ($rel === null) {
            return null;
        }
        $disk = Storage::disk('public');
        if (self::usable($disk, $rel.'.webp')) {
            return $disk->url($rel.'.webp');
        }

        return null;
    }

    /**
     * Best small thumbnail URL for a stored image URL: the width-$w WebP
     * variant if it exists, else the full-size WebP, else the original URL
     * unchanged. Used by the StoqS thumbnail API so the POS pulls a ~600w
     * WebP instead of the full-res original.
     */
    public static function thumbUrl(string $url, int $w = 600): string
    {
        $rel = self::urlToRelativePath($url);
        if ($rel !== null) {
            $disk = Storage::disk('public');
            if (self::usable($disk, $rel.'.'.$w.'.webp')) {
                return $disk->url($rel.'.'.$w.'.webp');
            }
            if (self::usable($disk, $rel.'.webp')) {
                return $disk->url($rel.'.webp');
            }
        }

        return $url;
    }

    /** A 0-byte variant is a failed conversion. */
    private static function usable(\Illuminate\Contracts\Filesystem\Filesystem $disk, string $path): bool
    {
        return $disk->exists($path) && $disk->size($path) > 0;
    }

    private static function loadGd(string $abs): ?\GdImage
    {
        $mime = mime_content_type($abs) ?: '';
        $img = match ($mime) {
            'image/jpeg', 'image/jpg' => @imagecreatefromjpeg($abs),
            'image/png' => @imagecreatefrompng($abs),
            'image/webp' => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($abs) : null,
            default => null,
        };

        if (! $img) {
            return null;
        }
        // GD cannot write a palette PNG as WebP: it saves 0 bytes and still returns true.
        imagepalettetotruecolor($img);
        imagealphablending($img, false);
        imagesavealpha($img, true);

        return $img;
    }

    /** Translate a public URL (or absolute path) into a disk-relative path. */
    private static function urlToRelativePath(string $url): ?string
    {
        if ($url === '' || str_starts_with($url, 'data:')) {
            return null;
        }
        // Strip scheme+host so http(s)://site/storage/x.jpg → /storage/x.jpg
        $path = parse_url($url, PHP_URL_PATH) ?: $url;
        $prefix = '/storage/';
        if (! str_starts_with($path, $prefix)) {
            return null;
        }

        return substr($path, strlen($prefix));
    }

    private static function cacheKey(string $rel): string
    {
        return 'image-opt:info:'.md5($rel);
    }
}
