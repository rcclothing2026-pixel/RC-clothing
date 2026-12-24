<?php

namespace App\Services\Payment;

use Illuminate\Http\Client\RequestException;
use Throwable;

/**
 * A call to a gateway failed: did it answer «no», or did no usable answer come? After a timeout,
 * a lost connection or a server error the money may have moved, so that is never read as «no».
 */
final class GatewayAnswer
{
    /** Statuses that mean «later», not «no». */
    private const LATER = [408, 425, 429];

    public static function refused(Throwable $e): bool
    {
        return $e instanceof RequestException && self::isRefusal($e->response->status());
    }

    public static function isRefusal(int $status): bool
    {
        return $status >= 400 && $status < 500 && ! in_array($status, self::LATER, true);
    }
}
