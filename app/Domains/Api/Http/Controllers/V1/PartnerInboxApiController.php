<?php

declare(strict_types=1);

namespace App\Domains\Api\Http\Controllers\V1;

use App\Domains\Api\Services\PartnerInboxService;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PartnerInboxApiController extends Controller
{
    public function phones(PartnerInboxService $service): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $service->phones(),
        ]);
    }

    public function conversations(Request $request, PartnerInboxService $service): JsonResponse
    {
        $validated = $request->validate([
            'whatsapp_number' => ['required', 'string', 'max:32'],
            'search' => ['nullable', 'string', 'max:191'],
            'unread_only' => ['nullable', 'boolean'],
            'cursor' => ['nullable', 'string', 'max:191'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        return response()->json([
            'success' => true,
            'data' => $service->conversations(
                whatsappNumber: (string) $validated['whatsapp_number'],
                search: $validated['search'] ?? null,
                unreadOnly: (bool) ($validated['unread_only'] ?? false),
                cursor: $validated['cursor'] ?? null,
                limit: (int) ($validated['limit'] ?? 50),
            ),
        ]);
    }

    public function messages(Request $request, PartnerInboxService $service): JsonResponse
    {
        $validated = $request->validate([
            'whatsapp_number' => ['required', 'string', 'max:32'],
            'to' => ['nullable', 'string', 'max:32'],
            'conversation_id' => ['nullable', 'string', 'max:64'],
            'mark_read' => ['nullable', 'boolean'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:500'],
        ]);

        return response()->json([
            'success' => true,
            'data' => $service->messages(
                whatsappNumber: (string) $validated['whatsapp_number'],
                to: $validated['to'] ?? null,
                conversationId: isset($validated['conversation_id'])
                    ? (string) $validated['conversation_id']
                    : null,
                markRead: (bool) ($validated['mark_read'] ?? true),
                limit: (int) ($validated['limit'] ?? 200),
            ),
        ]);
    }

    public function unreadCount(Request $request, PartnerInboxService $service): JsonResponse
    {
        $validated = $request->validate([
            'whatsapp_number' => ['required', 'string', 'max:32'],
        ]);

        return response()->json([
            'success' => true,
            'data' => $service->unreadCount((string) $validated['whatsapp_number']),
        ]);
    }

    public function windowStatus(Request $request, PartnerInboxService $service): JsonResponse
    {
        $validated = $request->validate([
            'whatsapp_number' => ['required', 'string', 'max:32'],
            'to' => ['nullable', 'string', 'max:32'],
            'conversation_id' => ['nullable', 'string', 'max:64'],
        ]);

        return response()->json([
            'success' => true,
            'data' => $service->windowStatus(
                whatsappNumber: (string) $validated['whatsapp_number'],
                to: $validated['to'] ?? null,
                conversationId: isset($validated['conversation_id'])
                    ? (string) $validated['conversation_id']
                    : null,
            ),
        ]);
    }

    public function sendMessage(Request $request, PartnerInboxService $service): JsonResponse
    {
        $validated = $request->validate([
            'whatsapp_number' => ['required', 'string', 'max:32'],
            'to' => ['required', 'string', 'max:32'],
            'message' => ['required', 'string', 'max:4096'],
            'contact_name' => ['nullable', 'string', 'max:100'],
        ]);

        return response()->json($service->sendText(
            whatsappNumber: (string) $validated['whatsapp_number'],
            to: (string) $validated['to'],
            body: (string) $validated['message'],
            contactName: $validated['contact_name'] ?? null,
        ));
    }

    public function sendMedia(Request $request, PartnerInboxService $service): JsonResponse
    {
        $validated = $request->validate([
            'whatsapp_number' => ['required', 'string', 'max:32'],
            'to' => ['required', 'string', 'max:32'],
            'file' => ['required', 'file', 'max:16384'],
            'media_type' => ['nullable', 'string', 'in:image,video,audio,document'],
            'caption' => ['nullable', 'string', 'max:1024'],
            'contact_name' => ['nullable', 'string', 'max:100'],
        ]);

        return response()->json($service->sendMedia(
            whatsappNumber: (string) $validated['whatsapp_number'],
            to: (string) $validated['to'],
            file: $request->file('file'),
            mediaType: (string) ($validated['media_type'] ?? 'image'),
            caption: $validated['caption'] ?? null,
            contactName: $validated['contact_name'] ?? null,
        ));
    }

    public function sendTemplate(Request $request, PartnerInboxService $service): JsonResponse
    {
        $validated = $request->validate([
            'template_uid' => ['required', 'string', 'max:64'],
            'to' => ['required', 'string', 'max:32'],
            'whatsapp_number' => ['nullable', 'string', 'max:32'],
            'from' => ['nullable', 'string', 'max:32'],
            'first_name' => ['nullable', 'string', 'max:100'],
            'last_name' => ['nullable', 'string', 'max:100'],
            'variable_name' => ['nullable', 'array'],
            'variables' => ['nullable', 'array'],
            'template_variables' => ['nullable', 'array'],
        ]);

        $from = trim((string) ($validated['from'] ?? $validated['whatsapp_number'] ?? ''));
        if ($from === '') {
            return response()->json([
                'message' => 'The from / whatsapp_number field is required.',
                'errors' => [
                    'from' => ['from (WhatsApp number) is required.'],
                ],
            ], 422);
        }

        $payload = array_merge($request->all(), $validated, [
            'from' => $from,
            'whatsapp_number' => $from,
        ]);

        return response()->json($service->sendTemplate($payload));
    }
}
