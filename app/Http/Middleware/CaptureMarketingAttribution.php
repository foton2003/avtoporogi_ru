<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\Analytics\MarketingAttribution;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class CaptureMarketingAttribution
{
    public function handle(Request $request, Closure $next): Response
    {
        // This middleware runs after StartSession in the standard web group.
        // The YML feed routes intentionally exclude StartSession.
        MarketingAttribution::capture($request);

        return $next($request);
    }
}
