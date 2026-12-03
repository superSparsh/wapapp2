<?php

declare(strict_types=1);

namespace App\Domains\Automation\Services;

use App\Domains\AiBot\Services\Providers\TittuGatewayProvider;
use App\Domains\Chatbot\Services\ChatbotFlowService;
use App\Domains\Drip\Services\DripCampaignService;
use App\Domains\WhatsappFlow\Services\WhatsappFlowService;
use App\Models\ChatbotFlow;
use App\Models\DripCampaign;
use App\Models\WhatsappFlow;
use Illuminate\Validation\ValidationException;

class AutomationAiCreateService
{
    public function __construct(
        private readonly ChatbotFlowService $chatbotFlowService,
        private readonly DripCampaignService $dripCampaignService,
        private readonly WhatsappFlowService $whatsappFlowService,
        private readonly TittuGatewayProvider $tittuGateway,
    ) {}

    /**
     * @return array{type: string, name: string, summary: string, edit_url: string, id: string}
     */
    public function create(string $type, string $prompt): array
    {
        $type = strtolower(trim($type));
        if (! in_array($type, ['chatbot', 'drip', 'flow'], true)) {
            throw ValidationException::withMessages([
                'type' => 'Choose chatbot, drip, or flow.',
            ]);
        }

        $prompt = trim($prompt);
        if ($prompt === '') {
            throw ValidationException::withMessages([
                'prompt' => 'Describe what you want to create.',
            ]);
        }

        $draft = $this->generateDraft($type, $prompt);
        $name = $this->safeName((string) ($draft['name'] ?? ''), $type);
        $summary = trim((string) ($draft['summary'] ?? ''));

        return match ($type) {
            'chatbot' => $this->createChatbot($name, $summary),
            'drip' => $this->createDrip($name, $summary),
            default => $this->createFlow($name, $summary),
        };
    }

    /**
     * @return array{name: string, summary: string}
     */
    private function generateDraft(string $type, string $prompt): array
    {
        $apiKey = $this->platformTittuApiKey();

        $label = match ($type) {
            'chatbot' => 'WhatsApp chatbot conversation flow',
            'drip' => 'WhatsApp drip marketing campaign',
            default => 'WhatsApp Flows form (Meta WhatsApp Flow)',
        };

        $system = <<<PROMPT
You help create {$label} drafts for a WhatsApp Business automation product.
Return ONLY valid JSON with keys:
- name: short English title (max 60 chars)
- summary: 1-2 sentence plain-English outline of what the automation should do
No markdown. No code fences.
PROMPT;

        $result = $this->tittuGateway->chat([
            ['role' => 'system', 'content' => $system],
            ['role' => 'user', 'content' => $prompt],
        ], [
            'api_key' => $apiKey,
            'model' => (string) config('automation-ai.model', 'auto'),
            'temperature' => 0.4,
            'max_tokens' => 400,
        ]);

        $text = trim((string) ($result['text'] ?? ''));
        $parsed = $this->parseJsonObject($text);

        if ($parsed === null) {
            return [
                'name' => $this->fallbackName($type, $prompt),
                'summary' => $text !== '' ? mb_substr($text, 0, 400) : 'AI draft created from your prompt.',
            ];
        }

        return [
            'name' => (string) ($parsed['name'] ?? $this->fallbackName($type, $prompt)),
            'summary' => (string) ($parsed['summary'] ?? ''),
        ];
    }

    private function platformTittuApiKey(): string
    {
        $apiKey = trim((string) config('services.tittu_gateway.api_key', ''));
        if ($apiKey === '') {
            throw ValidationException::withMessages([
                'prompt' => 'Create with AI is not configured yet. Set TITTU_GATEWAY_API_KEY on the server.',
            ]);
        }

        return $apiKey;
    }

    /**
     * @return array{type: string, name: string, summary: string, edit_url: string, id: string}
     */
    private function createChatbot(string $name, string $summary): array
    {
        /** @var ChatbotFlow $flow */
        $flow = $this->chatbotFlowService->create([
            'name' => $name,
            'created_by' => auth('web')->id() ?? auth('team')->id(),
        ]);

        return [
            'type' => 'chatbot',
            'name' => $flow->name,
            'summary' => $summary,
            'edit_url' => route('chatbot.edit', $flow),
            'id' => (string) ($flow->uuid ?? $flow->id),
        ];
    }

    /**
     * @return array{type: string, name: string, summary: string, edit_url: string, id: string}
     */
    private function createDrip(string $name, string $summary): array
    {
        /** @var DripCampaign $campaign */
        $campaign = $this->dripCampaignService->create([
            'name' => $name,
        ]);

        return [
            'type' => 'drip',
            'name' => $campaign->name,
            'summary' => $summary,
            'edit_url' => route('automation.drip.design', $campaign),
            'id' => (string) ($campaign->uuid ?? $campaign->id),
        ];
    }

    /**
     * @return array{type: string, name: string, summary: string, edit_url: string, id: string}
     */
    private function createFlow(string $name, string $summary): array
    {
        /** @var WhatsappFlow $flow */
        $flow = $this->whatsappFlowService->create([
            'name' => $name,
            'categories' => ['OTHER'],
        ]);

        return [
            'type' => 'flow',
            'name' => $flow->name,
            'summary' => $summary,
            'edit_url' => route('whatsapp-flows.edit', $flow),
            'id' => (string) ($flow->uuid ?? $flow->id),
        ];
    }

    private function safeName(string $name, string $type): string
    {
        $name = trim(preg_replace('/\s+/', ' ', $name) ?? $name);
        if ($name === '') {
            $name = $this->fallbackName($type, 'New automation');
        }

        return mb_substr($name, 0, 80);
    }

    private function fallbackName(string $type, string $prompt): string
    {
        $base = match ($type) {
            'chatbot' => 'AI Chatbot',
            'drip' => 'AI Drip Campaign',
            default => 'AI WhatsApp Flow',
        };

        $snippet = trim(mb_substr(preg_replace('/\s+/', ' ', $prompt) ?? $prompt, 0, 32));

        return $snippet !== '' ? $base.': '.$snippet : $base;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function parseJsonObject(string $text): ?array
    {
        if ($text === '') {
            return null;
        }

        $trimmed = trim($text);
        if (str_starts_with($trimmed, '```')) {
            $trimmed = preg_replace('/^```(?:json)?\s*/i', '', $trimmed) ?? $trimmed;
            $trimmed = preg_replace('/\s*```$/', '', $trimmed) ?? $trimmed;
            $trimmed = trim($trimmed);
        }

        $decoded = json_decode($trimmed, true);
        if (is_array($decoded)) {
            return $decoded;
        }

        if (preg_match('/\{.*\}/s', $trimmed, $matches) === 1) {
            $decoded = json_decode($matches[0], true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        return null;
    }
}
