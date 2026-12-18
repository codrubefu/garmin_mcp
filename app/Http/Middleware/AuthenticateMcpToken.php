<?php

namespace App\Http\Middleware;

use App\Garmin\GarminClient;
use App\OAuth\SealedTokens;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateMcpToken
{
    public function __construct(private SealedTokens $tokens) {}

    public function handle(Request $request, Closure $next): Response
    {
        $claims = $this->tokens->open($request->bearerToken(), SealedTokens::ACCESS);

        if ($claims === null || ($claims['aud'] ?? null) !== url('/mcp')) {
            return response()->json(['error' => 'invalid_token'], 401);
        }

        // Always rebound, so a long-lived worker can never hand one person's client to the next request.
        $garminKey = is_string($claims['garmin_key'] ?? null) ? $claims['garmin_key'] : config('garmin.api_key');
        app()->instance(GarminClient::class, new GarminClient($garminKey));

        return $next($request);
    }
}
