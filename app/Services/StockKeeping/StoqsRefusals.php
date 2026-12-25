<?php

namespace App\Services\StockKeeping;

use App\Models\IntegrationEvent;
use App\Services\Telegram\TelegramNotifier;
use App\Support\Jalali;
use App\Support\Money;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Throwable;

/**
 * Orders and returns StoqS answered «no» to: which ones stop being sent by themselves, and the one
 * message about them. `refusal` on the outbox row is StoqS's error code, `refusal_told_at` when the
 * managers heard of it. Both are in the database: every deploy empties the cache.
 */
class StoqsRefusals
{
    /** A sale StoqS refused is not sent by itself any more once it is this old. */
    public const DAYS = 3;

    private const TRIES_BEFORE_TELLING = 3;

    /** Orders named in one message; the rest is a number. */
    private const LINES = 15;

    private const NO_STOCK = ['out_of_stock'];

    public const NOT_LINKED = ['bad_item', 'sku_not_found'];

    /** StoqS takes no order at all for now. Nothing is wrong with this one, so it goes as soon as StoqS does. */
    private const NOT_THE_ORDER = ['month_closed', 'not_ready', 'not_found', 'forbidden_scope', 'ip_not_allowed', 'location_not_allowed',
        'subscription_read_only', 'brand_inactive', 'expired_key', 'invalid_key', 'unauthorized', 'method_not_allowed', 'rate_limited'];

    /** StoqS's error code when it answered and said no (4xx); null when it did not answer. 408/425/429 mean «later». */
    public static function code(Throwable $e): ?string
    {
        if ($e instanceof StoqsRefused) {
            return Str::limit(Str::before($e->getMessage(), ':') ?: 'refused', 60, '');
        }
        [$status, $code] = match (true) {
            $e instanceof RequestException => [$e->response->status(), $e->response->json('error.code')],
            $e instanceof StoqsApiError => [$e->status, $e->errorCode],
            default => [0, null],
        };
        if ($status < 400 || $status >= 500 || in_array($status, [401, 408, 425, 429], true)) {
            return null;
        }

        return is_string($code) && $code !== '' ? Str::limit($code, 60, '') : 'http_'.$status;
    }

    /**
     * Keep StoqS's «no» with the row. A lost connection leaves the last answer as it is, and «not now»
     * (closed month, subscription) never hides that StoqS refused this very order. An order that was
     * only told as «goes by itself later» and is then refused for itself is told again.
     */
    public static function record(IntegrationEvent $event, Throwable $e): void
    {
        $code = self::code($e);
        $before = (string) $event->refusal;
        if ($code === null || ($before !== '' && ! self::notTheOrder($before) && self::notTheOrder($code))) {
            return;
        }
        $again = $before !== '' && self::notTheOrder($before) && ! self::notTheOrder($code);
        try {
            $event->update(['refusal' => $code] + ($again ? ['refusal_told_at' => null] : []));
        } catch (Throwable $t) {
            // New code before its migration: the queue goes on as it did, without the mark.
            $event->syncOriginal();
            report($t);
        }
    }

    /** What is kept with the row. Laravel cuts StoqS's answer after 120 characters, often before the reason. */
    public static function text(Throwable $e): string
    {
        $error = $e instanceof RequestException ? $e->response->json('error') : null;

        return is_array($error) && is_string($error['code'] ?? null)
            ? 'HTTP '.$e->response->status().' '.$error['code'].': '.(is_string($error['message'] ?? null) ? $error['message'] : '')
            : $e->getMessage();
    }

    /**
     * True for a sale StoqS refused that is days old. Its goods left long ago or never will, so it
     * must not take today's stock on the day the item is back: someone presses «ارسال دوباره».
     */
    public static function waitsForPerson(IntegrationEvent $event): bool
    {
        return $event->type === IntegrationEvent::TYPE_SALE_CREATED
            && (string) $event->refusal !== '' && ! self::notTheOrder($event->refusal)
            && $event->created_at?->lt(now()->subDays(self::DAYS));
    }

    private static function notTheOrder(string $code): bool
    {
        return in_array($code, self::NOT_THE_ORDER, true) || str_starts_with($code, 'http_');
    }

    /** StoqS's reason in Persian (its own code when there is no word for it); null when it did not refuse this row. */
    public static function reason(?IntegrationEvent $event): ?string
    {
        $code = (string) $event?->refusal;

        return $code === '' ? null : match ($code) {
            'out_of_stock' => 'موجودی در StoqS کافی نیست',
            'bad_item', 'sku_not_found' => 'کالا به StoqS وصل نیست',
            'month_closed' => 'ماه جاری در StoqS بسته است',
            'subscription_read_only', 'brand_inactive' => 'اشتراک StoqS فعال نیست',
            'forbidden_scope', 'ip_not_allowed', 'location_not_allowed' => 'این سایت در StoqS اجازهٔ این کار را ندارد',
            'bad_price', 'price_out_of_band' => 'StoqS قیمت را نپذیرفت',
            'bad_discount', 'discount_exceeds_line' => 'StoqS تخفیف را نپذیرفت',
            'refused' => 'StoqS نپذیرفت',
            default => 'StoqS نپذیرفت: '.$code,
        };
    }

    /** One message for all that were refused since the last one, at most one an hour. Never throws. */
    public static function tell(): void
    {
        try {
            $rows = IntegrationEvent::whereIn('type', [IntegrationEvent::TYPE_SALE_CREATED, IntegrationEvent::TYPE_SALE_RETURNED])
                ->whereIn('status', ['failed', 'blocked', 'dead'])
                ->whereNotNull('refusal')->whereNull('refusal_told_at')
                ->where(fn ($q) => $q->where('attempts', '>=', self::TRIES_BEFORE_TELLING)->orWhere('status', 'dead'))
                ->orderBy('id')->get();
            if ($rows->isEmpty() || ! Cache::add('stoqs:refusals-message', 1, now()->addHour())) {
                return;
            }
            // Nobody got it (Telegram away): the rows stay untold and are in the next hour's message.
            if (app(TelegramNotifier::class)->notifyAdmins(self::message($rows)) > 0) {
                IntegrationEvent::whereKey($rows->modelKeys())->update(['refusal_told_at' => now()]);
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** @param Collection<int, IntegrationEvent> $rows */
    private static function message(Collection $rows): string
    {
        $shown = $rows->take(self::LINES);
        $groups = $shown->groupBy(fn (IntegrationEvent $e) => match (true) {
            $e->type === IntegrationEvent::TYPE_SALE_RETURNED => $e->status !== 'dead' && self::notTheOrder($e->refusal) ? 'closed' : 'return',
            in_array($e->refusal, self::NO_STOCK, true) => 'stock',
            in_array($e->refusal, self::NOT_LINKED, true) => 'link',
            self::notTheOrder($e->refusal) => 'closed',
            default => 'other',
        });
        $texts = [
            'stock' => ['موجودی کافی نیست', 'اگر کالا فرستاده شده، موجودی را در StoqS درست کنید و سفارش را از صفحهٔ خودش دوباره بفرستید.'],
            'link' => ['کالا به StoqS وصل نیست', 'کالا را در StoqS بسازید یا وصل کنید، بعد سفارش را از صفحهٔ خودش دوباره بفرستید.'],
            'closed' => ['فعلاً StoqS از این سایت چیزی ثبت نمی‌کند', 'اشتراک، ماه جاری و دسترسی این سایت را در StoqS بررسی کنید. این موارد بعد از آن خودکار فرستاده می‌شوند.'],
            'other' => ['دلیل دیگر', 'صفحهٔ سفارش را ببینید.'],
            'return' => ['لغو یا مرجوعی ثبت نشد', 'موجودی این کالاها را در StoqS بررسی کنید.'],
        ];
        $parts = ['<b>این سفارش‌ها در StoqS ثبت نشدند</b>'];
        foreach ($texts as $key => [$title, $advice]) {
            if ($groups->has($key)) {
                $parts[] = "<b>{$title}</b>\n".$groups[$key]->map(self::line(...))->implode("\n")."\n{$advice}";
            }
        }
        if ($more = $rows->count() - $shown->count()) {
            $parts[] = 'و '.Money::toPersianDigits((string) $more).' مورد دیگر، در بخش «اتصال به StoqS».';
        }
        if ($groups->hasAny(['stock', 'link', 'other'])) {
            $parts[] = 'سفارشی که نباید در StoqS ثبت شود، از بخش «اتصال به StoqS» حذفش کنید. سفارشی که پذیرفته نشده، بعد از '
                .Money::toPersianDigits((string) self::DAYS).' روز خودکار فرستاده نمی‌شود.';
        }

        return implode("\n\n", $parts);
    }

    private static function line(IntegrationEvent $event): string
    {
        $number = (string) ($event->payload['order_number'] ?? '');
        $error = (string) $event->last_error;
        $text = 'سفارش <a href="'.e(url('/admin/orders/'.rawurlencode($number))).'">'.e($number).'</a> ('.Jalali::format($event->created_at).')';

        // «Item #2» is the second line that was sent.
        $items = array_values((array) ($event->payload['items'] ?? []));
        $at = preg_match('/Item #(\d+)/', $error, $m) ? (int) $m[1] - 1 : 0;
        if ($event->type === IntegrationEvent::TYPE_SALE_CREATED && is_array($item = $items[$at] ?? null)) {
            $size = trim((string) ($item['size'] ?? ''));
            $name = implode('، ', array_filter([trim((string) ($item['name'] ?? '')), $size !== '' ? "سایز {$size}" : '', trim((string) ($item['color'] ?? ''))]));
            $text .= $name !== '' ? ': '.e(Str::limit($name, 70)) : '';
        }
        if (in_array($event->refusal, self::NO_STOCK, true) && preg_match('/only (-?\d+) left, requested (\d+)/', $error, $m)) {
            $text .= Money::toPersianDigits(" (موجودی {$m[1]}، لازم {$m[2]})");
        } elseif (! in_array($event->refusal, [...self::NO_STOCK, ...self::NOT_LINKED], true)) {
            $text .= '، '.e((string) self::reason($event));
        }

        return $text;
    }
}
