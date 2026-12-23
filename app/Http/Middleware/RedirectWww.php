<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Canonicalise the host: send www.racketclub.ir → racketclub.ir (301, https). One
 * canonical host avoids the whole class of "wrong host" bugs (e.g. SnappPay
 * rejecting a www return URL) and duplicate-content SEO.
 *
 * Only safe methods (GET/HEAD) are redirected — a 30x on a POST would drop the
 * body, so webhooks/form posts that land on www pass through untouched (rare;
 * the customer's first page load already lands them on the canonical host).
 */
class RedirectWww
{
    public function handle(Request $request, Closure $next): Response
    {
        $host = $request->getHost();
        // Cron callers may not follow redirects.
        if ($request->isMethodSafe() && str_starts_with($host, 'www.') && ! $request->is('cron/*')) {
            $canonical = substr($host, 4);

            return redirect()->to('https://'.$canonical.$request->getRequestUri(), 301);
        }

        return $next($request);
    }
}
