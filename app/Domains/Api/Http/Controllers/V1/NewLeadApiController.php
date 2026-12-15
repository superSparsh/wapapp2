<?php

declare(strict_types=1);

namespace App\Domains\Api\Http\Controllers\V1;

use App\Domains\Api\Services\NewLeadApiService;
use App\Http\Controllers\Controller;
use App\Models\Message;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class NewLeadApiController extends Controller
{
    public function index(Request $request, NewLeadApiService $service): JsonResponse
    {
        $validated = $request->validate([
            'from_date' => ['nullable', 'date'],
            'to_date' => ['nullable', 'date'],
            'start_date' => ['nullable', 'date'],
            'end_date' => ['nullable', 'date'],
            'business_phone' => ['nullable', 'string', 'max:32'],
            'phone' => ['nullable', 'string', 'max:32'],
            'search' => ['nullable', 'string', 'max:191'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $fromDate = $validated['from_date'] ?? $validated['start_date'] ?? null;
        $toDate = $validated['to_date'] ?? $validated['end_date'] ?? null;

        $from = $service->boundary($fromDate, false);
        $to = $service->boundary($toDate, true);

        if ($from !== null && $to !== null && $from->greaterThan($to)) {
            throw ValidationException::withMessages([
                'from_date' => 'from_date must be before or equal to to_date.',
            ]);
        }

        $result = $service->list([
            'from_date' => is_string($fromDate) ? $fromDate : null,
            'to_date' => is_string($toDate) ? $toDate : null,
            'business_phone' => $validated['business_phone'] ?? null,
            'phone' => $validated['phone'] ?? null,
            'search' => $validated['search'] ?? null,
            'per_page' => (int) ($validated['per_page'] ?? 25),
            'page' => (int) ($validated['page'] ?? $request->integer('page', 1)),
        ]);

        $paginator = $result['paginator'];

        return response()->json([
            'success' => true,
            'data' => collect($paginator->items())
                ->map(fn (Message $message): array => $service->present($message))
                ->values(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
                'from_date' => $result['from_date'],
                'to_date' => $result['to_date'],
            ],
        ]);
    }
}
