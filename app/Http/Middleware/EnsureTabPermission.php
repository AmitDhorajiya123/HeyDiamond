<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureTabPermission
{
    /**
     * Allow the request when the authenticated user has at least one of the
     * supplied tab permissions (e.g. "inventory" or "imports.view").
     *
     * Super admins always bypass the check, matching the server-side role
     * hierarchy used across the application.
     */
    public function handle(Request $request, Closure $next, string ...$tabs): Response
    {
        $user = $request->user();

        if (! $user || ($user->status && strtolower($user->status) !== 'active')) {
            return response()->json(['message' => 'Authentication is required.'], 403);
        }

        if ($user->hasRole('super_admin')) {
            return $next($request);
        }

        $granted = $user->getAllPermissions()->pluck('name')->all();

        $wanted = collect($tabs)
            ->flatMap(fn (string $tab) => explode(',', $tab))
            ->map(fn (string $tab) => trim($tab))
            ->filter()
            ->map(fn (string $tab) => str_contains($tab, '.') ? $tab : $tab.'.view')
            ->values()
            ->all();

        if ($wanted === [] || array_intersect($wanted, $granted) === []) {
            return response()->json([
                'message' => 'You do not have permission to access this resource.',
            ], 403);
        }

        return $next($request);
    }
}
