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
    private const ALLOWED_CHATBOT_NODE_TYPES = [
        'welcomeMessage',
        'waitForResponse',
        'interactiveMessage',
    ];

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
            'chatbot' => $this->createChatbot($name, $summary, $draft['flow'] ?? null, $prompt),
            'drip' => $this->createDrip($name, $summary),
            default => $this->createFlow($name, $summary),
        };
    }

    /**
     * @return array{name: string, summary: string, flow?: array<string, mixed>|null}
     */
    private function generateDraft(string $type, string $prompt): array
    {
        $apiKey = $this->platformTittuApiKey();

        $system = match ($type) {
            'chatbot' => $this->chatbotSystemPrompt(),
            'drip' => $this->simpleDraftSystemPrompt('WhatsApp drip marketing campaign'),
            default => $this->simpleDraftSystemPrompt('WhatsApp Flows form (Meta WhatsApp Flow)'),
        };

        $result = $this->tittuGateway->chat([
            ['role' => 'system', 'content' => $system],
            ['role' => 'user', 'content' => $prompt],
        ], [
            'api_key' => $apiKey,
            'model' => (string) config('automation-ai.model', 'auto'),
            'temperature' => 0.35,
            'max_tokens' => $type === 'chatbot' ? 2200 : 400,
        ]);

        $text = trim((string) ($result['text'] ?? ''));
        $parsed = $this->parseJsonObject($text);

        if ($parsed === null) {
            return [
                'name' => $this->fallbackName($type, $prompt),
                'summary' => $text !== '' ? mb_substr($text, 0, 400) : 'AI draft created from your prompt.',
                'flow' => null,
            ];
        }

        return [
            'name' => (string) ($parsed['name'] ?? $this->fallbackName($type, $prompt)),
            'summary' => (string) ($parsed['summary'] ?? ''),
            'flow' => is_array($parsed['flow'] ?? null) ? $parsed['flow'] : null,
        ];
    }

    private function chatbotSystemPrompt(): string
    {
        return <<<'PROMPT'
You design WhatsApp chatbot conversation drafts for a flow builder.
Return ONLY valid JSON (no markdown, no code fences) with keys:
- name: short English title (max 60 chars)
- summary: 1-2 sentence plain-English outline
- flow: object with nodes (array), edges (array), viewport {x,y,zoom}

Allowed node types ONLY:
1) welcomeMessage — data: {label, messageType:"text", triggerKeyword, welcomeMessage}
   - First node MUST be welcomeMessage with a non-empty triggerKeyword (e.g. "hi" or a topic word).
2) waitForResponse — data: {label, variableName}
3) interactiveMessage — data: {label, interactiveType:"button", bodyText, buttons:[{id,title}]}
   - Max 3 buttons. Button id must be short snake_case. Wire each button with an edge using sourceHandle = button id.

Rules:
- 3 to 8 nodes total.
- Every node needs unique string id, type, position {x,y}, and data.
- Connect nodes with edges: {id, source, target, sourceHandle, targetHandle:"default", type:"default"}.
- For non-button steps use sourceHandle "default".
- Lay nodes left-to-right (x increases by ~320).
- Write realistic WhatsApp message copy matching the user prompt.
- Do not invent other node types.
PROMPT;
    }

    private function simpleDraftSystemPrompt(string $label): string
    {
        return <<<PROMPT
You help create {$label} drafts for a WhatsApp Business automation product.
Return ONLY valid JSON with keys:
- name: short English title (max 60 chars)
- summary: 1-2 sentence plain-English outline of what the automation should do
No markdown. No code fences.
PROMPT;
    }

    private function platformTittuApiKey(): string
    {
        $apiKey = trim((string) config('services.tittu_gateway.api_key', ''));
        if ($apiKey === '') {
            throw ValidationException::withMessages([
                'prompt' => 'Create with AI is not configured yet.',
            ]);
        }

        return $apiKey;
    }

    /**
     * @param  array<string, mixed>|null  $flowData
     * @return array{type: string, name: string, summary: string, edit_url: string, id: string}
     */
    private function createChatbot(string $name, string $summary, ?array $flowData, string $prompt): array
    {
        /** @var ChatbotFlow $flow */
        $flow = $this->chatbotFlowService->create([
            'name' => $name,
            'created_by' => auth('web')->id() ?? auth('team')->id(),
        ]);

        $graph = $this->sanitizeChatbotFlow($flowData)
            ?? $this->fallbackChatbotFlow($name, $summary !== '' ? $summary : $prompt);

        $this->chatbotFlowService->saveLegacyFlowData($flow, $graph);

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

    /**
     * @param  array<string, mixed>|null  $flowData
     * @return array{nodes: list<array<string, mixed>>, edges: list<array<string, mixed>>, viewport: array{x: int, y: int, zoom: float}}|null
     */
    private function sanitizeChatbotFlow(?array $flowData): ?array
    {
        if ($flowData === null) {
            return null;
        }

        $rawNodes = is_array($flowData['nodes'] ?? null) ? $flowData['nodes'] : [];
        $rawEdges = is_array($flowData['edges'] ?? null) ? $flowData['edges'] : [];
        if ($rawNodes === []) {
            return null;
        }

        $nodes = [];
        $ids = [];
        $hasTrigger = false;
        $index = 0;

        foreach ($rawNodes as $rawNode) {
            if (! is_array($rawNode) || $index >= 10) {
                continue;
            }

            $type = (string) ($rawNode['type'] ?? '');
            if (! in_array($type, self::ALLOWED_CHATBOT_NODE_TYPES, true)) {
                continue;
            }

            $id = trim((string) ($rawNode['id'] ?? ''));
            if ($id === '' || isset($ids[$id])) {
                $id = $type.'_'.($index + 1);
            }

            $data = is_array($rawNode['data'] ?? null) ? $rawNode['data'] : [];
            $data = $this->sanitizeNodeData($type, $data);
            if ($type === 'welcomeMessage' && trim((string) ($data['triggerKeyword'] ?? '')) !== '') {
                $hasTrigger = true;
            }

            $position = is_array($rawNode['position'] ?? null) ? $rawNode['position'] : [];
            $x = is_numeric($position['x'] ?? null) ? (float) $position['x'] : (80 + ($index * 320));
            $y = is_numeric($position['y'] ?? null) ? (float) $position['y'] : 220.0;

            $nodes[] = [
                'id' => $id,
                'type' => $type,
                'position' => ['x' => $x, 'y' => $y],
                'data' => $data,
            ];
            $ids[$id] = true;
            $index++;
        }

        if ($nodes === []) {
            return null;
        }

        if (! $hasTrigger) {
            foreach ($nodes as $i => $node) {
                if ($node['type'] === 'welcomeMessage') {
                    $nodes[$i]['data']['triggerKeyword'] = 'hi';
                    $hasTrigger = true;
                    break;
                }
            }
        }

        if (! $hasTrigger) {
            array_unshift($nodes, [
                'id' => 'welcome_entry',
                'type' => 'welcomeMessage',
                'position' => ['x' => 80.0, 'y' => 80.0],
                'data' => [
                    'label' => 'Welcome',
                    'messageType' => 'text',
                    'triggerKeyword' => 'hi',
                    'welcomeMessage' => 'Hi! How can I help you today?',
                ],
            ]);
            $ids['welcome_entry'] = true;
        }

        $edges = [];
        $edgeIndex = 1;
        foreach ($rawEdges as $rawEdge) {
            if (! is_array($rawEdge)) {
                continue;
            }

            $source = trim((string) ($rawEdge['source'] ?? ''));
            $target = trim((string) ($rawEdge['target'] ?? ''));
            if ($source === '' || $target === '' || ! isset($ids[$source], $ids[$target]) || $source === $target) {
                continue;
            }

            $handle = trim((string) ($rawEdge['sourceHandle'] ?? 'default'));
            if ($handle === '' || strtolower($handle) === 'null') {
                $handle = 'default';
            }

            $edges[] = [
                'id' => trim((string) ($rawEdge['id'] ?? '')) ?: ('e'.$edgeIndex),
                'source' => $source,
                'target' => $target,
                'sourceHandle' => $handle,
                'targetHandle' => 'default',
                'type' => 'default',
            ];
            $edgeIndex++;
        }

        if ($edges === [] && count($nodes) > 1) {
            for ($i = 0; $i < count($nodes) - 1; $i++) {
                $edges[] = [
                    'id' => 'e'.($i + 1),
                    'source' => $nodes[$i]['id'],
                    'target' => $nodes[$i + 1]['id'],
                    'sourceHandle' => 'default',
                    'targetHandle' => 'default',
                    'type' => 'default',
                ];
            }
        }

        return [
            'nodes' => array_values($nodes),
            'edges' => array_values($edges),
            'viewport' => ['x' => 40, 'y' => 40, 'zoom' => 0.85],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function sanitizeNodeData(string $type, array $data): array
    {
        return match ($type) {
            'welcomeMessage' => [
                'label' => $this->clip((string) ($data['label'] ?? 'Message'), 60) ?: 'Message',
                'messageType' => 'text',
                'triggerKeyword' => $this->clip((string) ($data['triggerKeyword'] ?? ''), 40),
                'welcomeMessage' => $this->clip(
                    (string) ($data['welcomeMessage'] ?? $data['text'] ?? $data['message'] ?? 'Hello!'),
                    900
                ) ?: 'Hello!',
            ],
            'waitForResponse' => [
                'label' => $this->clip((string) ($data['label'] ?? 'Wait for reply'), 60) ?: 'Wait for reply',
                'variableName' => preg_replace(
                    '/[^a-z0-9_]/',
                    '',
                    strtolower((string) ($data['variableName'] ?? 'user_reply'))
                ) ?: 'user_reply',
            ],
            'interactiveMessage' => $this->sanitizeInteractiveData($data),
            default => $data,
        };
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function sanitizeInteractiveData(array $data): array
    {
        $buttons = [];
        $rawButtons = is_array($data['buttons'] ?? null) ? $data['buttons'] : [];
        foreach ($rawButtons as $index => $button) {
            if (! is_array($button) || count($buttons) >= 3) {
                continue;
            }

            $title = $this->clip((string) ($button['title'] ?? ''), 20);
            if ($title === '') {
                continue;
            }

            $id = preg_replace('/[^a-z0-9_]/', '', strtolower((string) ($button['id'] ?? ''))) ?: ('btn_'.($index + 1));
            $buttons[] = ['id' => $id, 'title' => $title];
        }

        if ($buttons === []) {
            $buttons = [
                ['id' => 'yes', 'title' => 'Yes'],
                ['id' => 'no', 'title' => 'No'],
            ];
        }

        return [
            'label' => $this->clip((string) ($data['label'] ?? 'Choices'), 60) ?: 'Choices',
            'interactiveType' => 'button',
            'bodyText' => $this->clip((string) ($data['bodyText'] ?? 'Please choose an option:'), 900) ?: 'Please choose an option:',
            'buttons' => $buttons,
        ];
    }

    /**
     * @return array{nodes: list<array<string, mixed>>, edges: list<array<string, mixed>>, viewport: array{x: int, y: int, zoom: float}}
     */
    private function fallbackChatbotFlow(string $name, string $summary): array
    {
        $trigger = 'hi';
        $welcome = trim($summary) !== ''
            ? $summary."\n\nReply with your question in one short message."
            : 'Hi! Welcome to '.$name.".\n\nHow can we help you today?";

        return [
            'nodes' => [
                [
                    'id' => 'welcome_1',
                    'type' => 'welcomeMessage',
                    'position' => ['x' => 80, 'y' => 220],
                    'data' => [
                        'label' => 'Welcome',
                        'messageType' => 'text',
                        'triggerKeyword' => $trigger,
                        'welcomeMessage' => $this->clip($welcome, 900),
                    ],
                ],
                [
                    'id' => 'wait_1',
                    'type' => 'waitForResponse',
                    'position' => ['x' => 400, 'y' => 220],
                    'data' => [
                        'label' => 'Wait for reply',
                        'variableName' => 'user_reply',
                    ],
                ],
                [
                    'id' => 'reply_1',
                    'type' => 'welcomeMessage',
                    'position' => ['x' => 720, 'y' => 220],
                    'data' => [
                        'label' => 'Follow-up',
                        'messageType' => 'text',
                        'triggerKeyword' => '',
                        'welcomeMessage' => 'Thanks — we received your message. A teammate can continue from here if needed.',
                    ],
                ],
                [
                    'id' => 'menu_1',
                    'type' => 'interactiveMessage',
                    'position' => ['x' => 1040, 'y' => 220],
                    'data' => [
                        'label' => 'Next step',
                        'interactiveType' => 'button',
                        'bodyText' => 'What would you like to do next?',
                        'buttons' => [
                            ['id' => 'done', 'title' => 'That helped'],
                            ['id' => 'agent', 'title' => 'Talk to agent'],
                        ],
                    ],
                ],
            ],
            'edges' => [
                ['id' => 'e1', 'source' => 'welcome_1', 'target' => 'wait_1', 'sourceHandle' => 'default', 'targetHandle' => 'default', 'type' => 'default'],
                ['id' => 'e2', 'source' => 'wait_1', 'target' => 'reply_1', 'sourceHandle' => 'default', 'targetHandle' => 'default', 'type' => 'default'],
                ['id' => 'e3', 'source' => 'reply_1', 'target' => 'menu_1', 'sourceHandle' => 'default', 'targetHandle' => 'default', 'type' => 'default'],
            ],
            'viewport' => ['x' => 40, 'y' => 40, 'zoom' => 0.85],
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

    private function clip(string $value, int $max): string
    {
        $value = trim(preg_replace("/[ \t]+/", ' ', $value) ?? $value);

        return mb_substr($value, 0, $max);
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
