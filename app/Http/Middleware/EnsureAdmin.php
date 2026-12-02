<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        $isActive = $user && (! $user->status || strtolower($user->status) === 'active');

        if (! $isActive || ! $user->hasAnyRole(['admin', 'super_admin'])) {
            return response()->json(['message' => 'Administrator access is required.'], 403);
        }

        return $next($request);
    }
}
