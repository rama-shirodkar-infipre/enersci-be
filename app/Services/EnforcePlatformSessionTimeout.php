<?php

namespace App\Services;

use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

class EnforcePlatformSessionTimeout
{
    public function handle(Request $request, Closure $next): Response
    {
        $plainTextToken = $request->bearerToken();
        if (! $plainTextToken) {
            return $next($request);
        }

        $accessToken = PersonalAccessToken::findToken($plainTextToken);
        if (! $accessToken || (! in_array('platform', $accessToken->abilities ?? [], true) && ! in_array('*', $accessToken->abilities ?? [], true))) {
            return $next($request);
        }

        if (! app(PlatformConfigurationService::class)->privacyEnabled('session_timeout_enabled', true)) {
            return $next($request);
        }

        $lastActivityAt = $accessToken->last_used_at ?? $accessToken->created_at;
        if ($lastActivityAt && $lastActivityAt->copy()->addMinutes(15)->lessThanOrEqualTo(now())) {
            $accessToken->delete();

            return response()->json(['message' => 'Your session expired after 15 minutes of inactivity. Sign in again.'], 401);
        }

        return $next($request);
    }
}
