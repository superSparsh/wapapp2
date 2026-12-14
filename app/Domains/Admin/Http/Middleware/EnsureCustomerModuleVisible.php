<?php

declare(strict_types=1);

namespace App\Domains\Admin\Http\Middleware;

use App\Domains\Admin\Services\CustomerModuleAccessService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureCustomerModuleVisible
{
    public function __construct(
        private readonly CustomerModuleAccessService $modules,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->is('admin') || $request->is('admin/*')) {
            return $next($request);
        }

        $tenantId = $this->modules->currentTenantId();

        if ($tenantId === null) {
            return $next($request);
        }

        $routeName = $request->route()?->getName();
        $aiType = $routeName === 'automation.ai-create' ? (string) $request->input('type', 'chatbot') : null;

        if ($this->modules->visibleRoute($routeName, $tenantId, $aiType)) {
            return $next($request);
        }

        $moduleKey = $this->modules->moduleForRoute($routeName, $aiType);
        $label = (string) (config('customer-modules.modules.'.$moduleKey.'.label') ?? 'This module');

        if ($request->expectsJson() || $request->ajax() || $request->is('api/*')) {
            return response()->json([
                'message' => $label.' is currently unavailable.',
            ], 403);
        }

        return response()->view('modules.unavailable', [
            'moduleLabel' => $label,
        ], 403);
    }
}
