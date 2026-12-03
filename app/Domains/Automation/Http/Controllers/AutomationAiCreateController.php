<?php

declare(strict_types=1);

namespace App\Domains\Automation\Http\Controllers;

use App\Domains\AiBot\Support\AiTestBotUserMessage;
use App\Domains\Automation\Services\AutomationAiCreateService;
use App\Domains\Automation\Support\AutomationAiCreateGate;
use App\Http\Controllers\Controller;
use Illuminate\Http\Client\RequestException;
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
            'prompt' => ['required', 'string', 'min:8', 'max:3500'],
        ]);

        $wordCount = str_word_count(trim(strip_tags((string) $validated['prompt'])));
        if ($wordCount > 400) {
            throw ValidationException::withMessages([
                'prompt' => 'Please keep your description within 400 words (currently '.$wordCount.').',
            ]);
        }

        try {
            $result = $service->create(
                (string) $validated['type'],
                (string) $validated['prompt'],
            );
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            report($exception);

            $cooldown = $this->cooldownMessage($exception);
            if ($cooldown !== null) {
                return response()->json([
                    'success' => false,
                    'message' => $cooldown,
                ], 422);
            }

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

    private function cooldownMessage(Throwable $exception): ?string
    {
        $raw = trim($exception->getMessage());
        if ($exception instanceof RequestException) {
            $raw = trim($raw."\n".(string) $exception->response?->body());
        }

        if ($raw === '' || ! AiTestBotUserMessage::isProviderUnavailable($raw)) {
            return null;
        }

        $seconds = AiTestBotUserMessage::extractCooldownSeconds($raw);
        if ($seconds !== null && $seconds > 0) {
            return 'AI is in cooldown phase right now. Please try again in about '
                .AiTestBotUserMessage::formatDuration($seconds)
                .'.';
        }

        return 'AI is in cooldown phase right now. Please try again in a little while.';
    }
}
