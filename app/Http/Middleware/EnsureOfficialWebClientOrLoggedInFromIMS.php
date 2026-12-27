<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Illuminate\Support\Facades\Http;

class EnsureOfficialWebClientOrLoggedInFromIMS
{
    public function handle($request, Closure $next)
    {
        // Array of allowed domain suffixes
        $allowedDomainSuffixes = [
            '.nstu.local',
            '.nstu.edu.bd',
            '.nstu.ac.bd',
        ];

        $apiSecretFromRequest = $request->header('X-Webclient-Secret');

        // Retrieve and normalize Origin and Referer
        $origin = strtolower($request->header('Origin', ''));
        $referer = strtolower($request->header('Referer', ''));

        $isOriginAllowed = $this->originMatchesAnySuffix($origin, $allowedDomainSuffixes);
        $isRefererAllowed = $this->originMatchesAnySuffix($referer, $allowedDomainSuffixes);

        // Check for secret key match
        $expectedSecret = env('OFFICIAL_WEBCLIENT_SECRET', '');
        $hasValidSecret = $expectedSecret !== '' && is_string($apiSecretFromRequest) && hash_equals($expectedSecret, $apiSecretFromRequest);

        // Allow if coming from an official web client
        if (($isOriginAllowed || $isRefererAllowed) && $hasValidSecret) {
            return $next($request);
        }

        if ($request->bearerToken()) {
            return app(EnsureLoggedInFromIMS::class)->handle($request, $next);
        }

        return response()->json([
            'status' => 'error',
            'message' => 'Unauthorized. You must be logged in or coming from an official website.'
        ], 403);
    }

    protected function originMatchesAnySuffix($url, $allowedSuffixes)
    {
        if (empty($url)) {
            return false;
        }

        $host = parse_url($url, PHP_URL_HOST);

        if (!$host) {
            return false;
        }

        $host = strtolower($host);

        foreach ($allowedSuffixes as $suffix) {
            if (str_ends_with($host, strtolower($suffix))) {
                return true;
            }
        }

        return false;
    }
}
