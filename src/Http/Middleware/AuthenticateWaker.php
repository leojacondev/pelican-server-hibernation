<?php

namespace LeoJacon\ServerHibernation\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use LeoJacon\ServerHibernation\Models\HibernationWaker;

/** Authenticates a node's waker agent by its bearer token and records when it was last seen. */
class AuthenticateWaker
{
    public function handle(Request $request, Closure $next): mixed
    {
        $waker = HibernationWaker::findByToken((string) $request->bearerToken());
        if (!$waker || !$waker->node) {
            return new JsonResponse(['error' => 'unauthenticated'], 401);
        }

        // heartbeat, written at most every 10 seconds
        if (!$waker->last_seen_at || $waker->last_seen_at->lt(now()->subSeconds(10))) {
            $waker->forceFill([
                'last_seen_at' => now(),
                'last_ip' => $request->ip(),
                'version' => mb_substr((string) $request->header('X-Waker-Version', ''), 0, 32) ?: null,
            ])->save();
        }

        $request->attributes->set('hibernation_waker', $waker);

        return $next($request);
    }
}
