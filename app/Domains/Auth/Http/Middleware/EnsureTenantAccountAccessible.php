<?php

declare(strict_types=1);

namespace App\Domains\Auth\Http\Middleware;

use App\Domains\Auth\Exceptions\AccountInactiveException;
use App\Domains\Auth\Services\TenantAccessGuard;
use App\Domains\Auth\Services\TenantResolver;
use App\Domains\Auth\Support\RememberTenantCookie;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Kick out signed-in customer users when the tenant is suspended or expired.
 */
final class EnsureTenantAccountAccessible
{
    public function __construct(
        private readonly TenantAccessGuard $tenantAccessGuard,
        private readonly TenantResolver $tenantResolver,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (Auth::guard('admin')->check()) {
            return $next($request);
        }

        $guard = Auth::guard('web')->check()
            ? 'web'
            : (Auth::guard('team')->check() ? 'team' : null);

        if ($guard === null) {
            return $next($request);
        }

        try {
            $this->tenantAccessGuard->assertAccessible();
        } catch (AccountInactiveException $e) {
            Auth::guard($guard)->logout();
            RememberTenantCookie::forget();
            $this->tenantResolver->forgetTenantScopedAuthSession();

            if ($request->expectsJson() || $request->ajax()) {
                return response()->json(['message' => $e->getMessage()], 403);
            }

            return redirect()
                ->route('login')
                ->withErrors(['email' => $e->getMessage()]);
        }

        return $next($request);
    }
}
