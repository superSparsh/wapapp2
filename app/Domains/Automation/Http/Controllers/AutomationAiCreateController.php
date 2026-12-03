<?php

declare(strict_types=1);

namespace App\Domains\Automation\Http\Controllers;

use App\Domains\Automation\Services\AutomationAiCreateService;
use App\Domains\Automation\Support\AutomationAiCreateGate;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Throwable;

class AutomationAiCreateController extends Controller
{
    public function __invoke(Request $request, AutomationAiCreateService $service): JsonResponse
    {
        abort_unless(AutomationAiCreateGate::allows(), 403, 'Create with AI is not enabled for this account.');

        $validated = $request->validate([
            'type' => ['required', 'in:chatbot,drip,flow'],
            'prompt' => ['required', 'string', 'min:8', 'max:2000'],
        ]);

        try {
            $result = $service->create(
                (string) $validated['type'],
                (string) $validated['prompt'],
            );
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            report($exception);

            $message = $exception->getMessage();
            if ($message === '' || str_contains(strtolower($message), 'sqlstate')) {
                $message = 'Unable to create with AI right now. Please try again.';
            }

            return response()->json([
                'success' => false,
                'message' => $message,
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'Draft created with AI. Opening the editor…',
            'result' => $result,
        ]);
    }
}
