<?php

declare(strict_types=1);

namespace App\Domains\Automation\Services;

use App\Domains\AiBot\Services\Providers\TittuGatewayProvider;
use App\Domains\AiBot\Support\AiTestBotUserMessage;
use App\Domains\Chatbot\Services\ChatbotFlowService;
use App\Domains\Drip\Services\DripCampaignService;
use App\Domains\Templates\Enums\TemplateStatus;
use App\Domains\WhatsappFlow\Services\WhatsappFlowService;
use App\Models\ChatbotFlow;
use App\Models\DripCampaign;
use App\Models\Template;
use App\Models\WhatsappFlow;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class AutomationAiCreateService
{
    /**
     * Safe builder node types for AI drafts (no external APIs / AI keys required).
     */
    private const ALLOWED_CHATBOT_NODE_TYPES = [
        'welcomeMessage',
        'interactiveMessage',
        'waitForResponse',
        'delay',
        'typingIndicator',
        'templateMessage',
        'jumpToStep',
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
        $templates = $type === 'chatbot' ? $this->availableTemplates() : [];

        $system = match ($type) {
            'chatbot' => $this->chatbotSystemPrompt($templates),
            'drip' => $this->simpleDraftSystemPrompt('WhatsApp drip marketing campaign'),
            default => $this->simpleDraftSystemPrompt('WhatsApp Flows form (Meta WhatsApp Flow)'),
        };

        $userContent = $type === 'chatbot'
            ? $this->chatbotUserPrompt($prompt, $templates)
            : $prompt;

        try {
            $result = $this->tittuGateway->chat([
                ['role' => 'system', 'content' => $system],
                ['role' => 'user', 'content' => $userContent],
            ], [
                'api_key' => $apiKey,
                'model' => (string) config('automation-ai.model', 'auto'),
                'temperature' => $type === 'chatbot' ? 0.45 : 0.3,
                'max_tokens' => $type === 'chatbot' ? 3500 : 400,
            ]);
        } catch (\Throwable $exception) {
            $this->throwIfAiUnavailable($exception);

            Log::warning('Automation AI draft generation failed', [
                'type' => $type,
                'error' => $exception->getMessage(),
            ]);

            return [
                'name' => $this->fallbackName($type, $prompt),
                'summary' => $this->clip($prompt, 400),
                'flow' => null,
            ];
        }

        $text = trim((string) ($result['text'] ?? ''));
        $parsed = $this->parseJsonObject($text);

        if ($parsed === null) {
            return [
                'name' => $this->fallbackName($type, $prompt),
                'summary' => $text !== '' ? mb_substr($text, 0, 400) : $this->clip($prompt, 400),
                'flow' => null,
            ];
        }

        $flow = is_array($parsed['flow'] ?? null) ? $parsed['flow'] : null;
        // If the model returned metadata but no usable graph, one focused retry helps quality.
        if ($type === 'chatbot' && (! is_array($flow) || ! is_array($flow['nodes'] ?? null) || $flow['nodes'] === [])) {
            $flow = $this->retryChatbotFlowOnly($apiKey, $prompt, $templates, (string) ($parsed['name'] ?? ''), (string) ($parsed['summary'] ?? ''));
        }

        return [
            'name' => (string) ($parsed['name'] ?? $this->fallbackName($type, $prompt)),
            'summary' => (string) ($parsed['summary'] ?? $this->clip($prompt, 400)),
            'flow' => $flow,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $templates
     */
    private function chatbotSystemPrompt(array $templates): string
    {
        $templateRule = $templates === []
            ? 'No approved templates are available. Do NOT create templateMessage nodes.'
            : 'You MAY use templateMessage nodes only with templateId values from the provided approved template list. Use a template only when it clearly fits the customer goal (offer, booking confirm, reminder, etc.).';

        return <<<PROMPT
You are an expert WhatsApp chatbot designer for Indian businesses.
Your job: turn the customer's description into a ready-to-edit chatbot draft that feels custom-built for THEIR use case — so they feel satisfied when they open the canvas.

Return ONLY valid JSON (no markdown, no code fences) with keys:
- name: short title matching the use case (max 60 chars)
- summary: 1-2 sentences describing what this bot does for the end customer
- flow: { nodes: [], edges: [], viewport: {x,y,zoom} }

Follow the customer's description closely:
- Cover the goals, options, questions, tone, and language they asked for.
- If they write in Hindi / Hinglish / English, write ALL customer-facing messages in that same language.
- Use their business context (product, service, city, pricing ask, lead capture, support, booking, etc.) in the copy — do not invent a generic support bot.
- Menu buttons and branch replies must match the description (not generic Yes/No unless they asked for that).
- Ask only for info they need (name, city, budget, issue, etc.) when relevant.
- End each useful path with a clear next step (thank you / team will contact / how to continue).

Allowed node types ONLY:
1) welcomeMessage — data: {label, messageType:"text", triggerKeyword, welcomeMessage}
   - Exactly one entry welcomeMessage with a sensible triggerKeyword from the use case (e.g. hi, book, price, support).
   - Other welcomeMessage reply nodes must use triggerKeyword "".
2) typingIndicator — data: {label, delaySeconds} (2-4)
3) delay — data: {label, delaySeconds} (3-20)
4) waitForResponse — data: {label, variableName}
5) interactiveMessage — data: {label, interactiveType:"button", bodyText, buttons:[{id,title}]}
   - Max 3 buttons. ids short snake_case. Wire each button with edge sourceHandle = button id.
6) templateMessage — data: {label, messageType:"template", templateId, templateCode, template_name}
   - {$templateRule}
   - Template quick replies use sourceHandle "reply-0", "reply-1", ...
7) jumpToStep — data: {label, targetNodeId} (existing node id only; useful to return to main menu)

Structure for a satisfying draft:
- greeting that matches the business → short typing → main choices from the description → each branch with helpful copy → wait-for-reply where collecting info → polite closing.
- 6 to 12 nodes. Keep wiring correct and simple. No broken branches.
- Every node: unique id, type, position {x,y}, data.
- Edges: {id, source, target, sourceHandle, targetHandle:"default", type:"default"}.
- CRITICAL: every node except end/jump targets must be wired. No orphan nodes.
- Every interactiveMessage button MUST have exactly one outgoing edge (sourceHandle = that button id).
- Linear steps (welcome/typing/delay/wait/template) MUST have a default outgoing edge to the next step.
- Non-button steps: sourceHandle "default". Layout left-to-right (x += ~300), branches change y.
- Do NOT invent node types like httpRequest, functionCall, naturalLanguage, mediaMessage, carousel.
- Prefer a complete helpful conversation over a clever but empty skeleton.
PROMPT;
    }

    /**
     * @param  list<array<string, mixed>>  $templates
     */
    private function chatbotUserPrompt(string $prompt, array $templates): string
    {
        $parts = [
            'Build a WhatsApp chatbot draft from this customer description.',
            'Make it feel tailored to this exact request — not a generic template.',
            '',
            'CUSTOMER DESCRIPTION:',
            $prompt,
            '',
            'Remember: match language, goals, menu options, and collected fields to the description.',
            'The draft stays disabled (draft). Focus on excellent canvas content.',
        ];

        if ($templates !== []) {
            $parts[] = '';
            $parts[] = 'Approved templates you may optionally use (templateMessage only with these ids):';
            $parts[] = json_encode($templates, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        return implode("\n", $parts);
    }

    /**
     * @param  list<array<string, mixed>>  $templates
     * @return array<string, mixed>|null
     */
    private function retryChatbotFlowOnly(string $apiKey, string $prompt, array $templates, string $name, string $summary): ?array
    {
        $hintName = $name !== '' ? $name : 'Chatbot';
        $hintSummary = $summary !== '' ? $summary : $this->clip($prompt, 240);

        try {
            $result = $this->tittuGateway->chat([
                ['role' => 'system', 'content' => $this->chatbotSystemPrompt($templates)],
                ['role' => 'user', 'content' => implode("\n", [
                    'Your previous answer missed a usable flow.graph.nodes array.',
                    'Return ONLY JSON with keys name, summary, flow — and flow MUST include nodes + edges.',
                    'Name: '.$hintName,
                    'Summary: '.$hintSummary,
                    '',
                    $this->chatbotUserPrompt($prompt, $templates),
                ])],
            ], [
                'api_key' => $apiKey,
                'model' => (string) config('automation-ai.model', 'auto'),
                'temperature' => 0.35,
                'max_tokens' => 3500,
            ]);
        } catch (\Throwable $exception) {
            $this->throwIfAiUnavailable($exception);

            Log::warning('Automation AI chatbot flow retry failed', [
                'error' => $exception->getMessage(),
            ]);

            return null;
        }

        $parsed = $this->parseJsonObject(trim((string) ($result['text'] ?? '')));
        if (! is_array($parsed) || ! is_array($parsed['flow'] ?? null)) {
            return null;
        }

        return $parsed['flow'];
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

    /**
     * @return list<array{id: int, name: string, code: string, category: string, preview: string, buttons: list<string>}>
     */
    private function availableTemplates(): array
    {
        try {
            $rows = Template::query()
                ->where('status', TemplateStatus::Approved)
                ->orderByDesc('updated_at')
                ->limit(12)
                ->get(['id', 'name', 'code', 'category', 'payload', 'body_preview']);
        } catch (\Throwable) {
            return [];
        }

        $out = [];
        foreach ($rows as $template) {
            $buttons = [];
            $payloadButtons = is_array($template->payload['buttons'] ?? null) ? $template->payload['buttons'] : [];
            foreach ($payloadButtons as $button) {
                if (! is_array($button)) {
                    continue;
                }
                $text = trim((string) ($button['text'] ?? $button['title'] ?? ''));
                $type = strtoupper((string) ($button['type'] ?? 'QUICK_REPLY'));
                if ($text !== '' && str_contains($type, 'QUICK_REPLY')) {
                    $buttons[] = $text;
                }
            }

            $out[] = [
                'id' => (int) $template->id,
                'name' => (string) $template->name,
                'code' => (string) ($template->whatsappCode() ?: $template->code),
                'category' => (string) ($template->category ?? ''),
                'preview' => $this->clip((string) ($template->body_preview ?? ''), 160),
                'buttons' => array_slice($buttons, 0, 3),
            ];
        }

        return $out;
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
     * Surface provider cooldown / exhaustion clearly in the Create with AI popup.
     */
    private function throwIfAiUnavailable(\Throwable $exception): void
    {
        $raw = $this->exceptionErrorText($exception);
        if ($raw === '' || ! AiTestBotUserMessage::isProviderUnavailable($raw)) {
            return;
        }

        $seconds = AiTestBotUserMessage::extractCooldownSeconds($raw);
        $message = 'AI is in cooldown phase right now. Please try again in a little while.';
        if ($seconds !== null && $seconds > 0) {
            $message = 'AI is in cooldown phase right now. Please try again in about '
                .AiTestBotUserMessage::formatDuration($seconds)
                .'.';
        }

        throw ValidationException::withMessages([
            'prompt' => $message,
        ]);
    }

    private function exceptionErrorText(\Throwable $exception): string
    {
        $parts = [$exception->getMessage()];

        if ($exception instanceof RequestException) {
            $parts[] = (string) $exception->response?->body();
        }

        $previous = $exception->getPrevious();
        if ($previous instanceof \Throwable) {
            $parts[] = $previous->getMessage();
            if ($previous instanceof RequestException) {
                $parts[] = (string) $previous->response?->body();
            }
        }

        return trim(implode("\n", array_filter($parts)));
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

        $templatesById = [];
        foreach ($this->availableTemplates() as $template) {
            $templatesById[(int) $template['id']] = $template;
        }

        $graph = $this->sanitizeChatbotFlow($flowData, $templatesById)
            ?? $this->fallbackChatbotFlow($name, $summary !== '' ? $summary : $prompt, $templatesById);

        // Keep draft — do not auto-enable after AI create.
        $this->chatbotFlowService->saveDraftFlowData($flow, $graph);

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
     * @param  array<int, array<string, mixed>>  $templatesById
     * @return array{nodes: list<array<string, mixed>>, edges: list<array<string, mixed>>, viewport: array{x: int, y: int, zoom: float}}|null
     */
    private function sanitizeChatbotFlow(?array $flowData, array $templatesById): ?array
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
            if (! is_array($rawNode) || $index >= 12) {
                continue;
            }

            $type = (string) ($rawNode['type'] ?? '');
            if (! in_array($type, self::ALLOWED_CHATBOT_NODE_TYPES, true)) {
                continue;
            }

            if ($type === 'templateMessage' && $templatesById === []) {
                continue;
            }

            $id = trim((string) ($rawNode['id'] ?? ''));
            if ($id === '' || isset($ids[$id])) {
                $id = $type.'_'.($index + 1);
            }

            $data = is_array($rawNode['data'] ?? null) ? $rawNode['data'] : [];
            $data = $this->sanitizeNodeData($type, $data, $templatesById);
            if ($data === null) {
                continue;
            }

            if ($type === 'welcomeMessage' && trim((string) ($data['triggerKeyword'] ?? '')) !== '') {
                $hasTrigger = true;
            }

            $position = is_array($rawNode['position'] ?? null) ? $rawNode['position'] : [];
            $x = is_numeric($position['x'] ?? null) ? (float) $position['x'] : (80 + ($index * 300));
            $y = is_numeric($position['y'] ?? null) ? (float) $position['y'] : 200.0;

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

        // Resolve jump targets after all ids exist.
        foreach ($nodes as $i => $node) {
            if ($node['type'] !== 'jumpToStep') {
                continue;
            }
            $target = trim((string) ($node['data']['targetNodeId'] ?? ''));
            if ($target === '' || ! isset($ids[$target]) || $target === $node['id']) {
                // Drop invalid jumps — they break the canvas.
                unset($nodes[$i], $ids[$node['id']]);
            }
        }
        $nodes = array_values($nodes);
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
                'position' => ['x' => 40.0, 'y' => 80.0],
                'data' => [
                    'label' => 'Welcome',
                    'messageType' => 'text',
                    'triggerKeyword' => 'hi',
                    'welcomeMessage' => 'Hi! How can I help you today?',
                ],
            ]);
            $ids['welcome_entry'] = true;
        }

        $edges = $this->repairChatbotEdges($nodes, is_array($rawEdges) ? $rawEdges : []);

        return [
            'nodes' => array_values($nodes),
            'edges' => array_values($edges),
            'viewport' => ['x' => 20, 'y' => 20, 'zoom' => 0.8],
        ];
    }

    /**
     * Ensure AI drafts don't leave orphan / unwired nodes on the canvas.
     *
     * @param  list<array<string, mixed>>  $nodes
     * @param  list<mixed>  $rawEdges
     * @return list<array<string, mixed>>
     */
    private function repairChatbotEdges(array $nodes, array $rawEdges): array
    {
        if (count($nodes) <= 1) {
            return [];
        }

        $validIds = [];
        $nodesById = [];
        foreach ($nodes as $node) {
            $validIds[$node['id']] = true;
            $nodesById[$node['id']] = $node;
        }

        $edges = [];
        $seen = [];
        $edgeIndex = 1;

        $addEdge = function (string $source, string $target, string $handle, bool $allowDefaultFanOut = false) use (&$edges, &$seen, &$edgeIndex, $validIds): void {
            if ($source === '' || $target === '' || $source === $target) {
                return;
            }
            if (! isset($validIds[$source], $validIds[$target])) {
                return;
            }
            $handle = trim($handle);
            if ($handle === '' || strtolower($handle) === 'null') {
                $handle = 'default';
            }
            $normalizedHandle = strtolower($handle);
            $key = $source.'|'.$normalizedHandle.'|'.$target;
            if (isset($seen[$key])) {
                return;
            }

            // Button / named handles: only one target each. Default may fan-out to catch orphans.
            $handleKey = $source.'|'.$normalizedHandle;
            if ($normalizedHandle !== 'default' && isset($seen[$handleKey])) {
                return;
            }
            if ($normalizedHandle === 'default' && ! $allowDefaultFanOut && isset($seen[$handleKey])) {
                return;
            }

            $seen[$key] = true;
            $seen[$handleKey] = true;
            $edges[] = [
                'id' => 'e'.$edgeIndex,
                'source' => $source,
                'target' => $target,
                'sourceHandle' => $handle,
                'targetHandle' => 'default',
                'type' => 'default',
            ];
            $edgeIndex++;
        };

        foreach ($rawEdges as $rawEdge) {
            if (! is_array($rawEdge)) {
                continue;
            }

            $source = trim((string) ($rawEdge['source'] ?? ''));
            $target = trim((string) ($rawEdge['target'] ?? ''));
            $handle = trim((string) ($rawEdge['sourceHandle'] ?? 'default'));

            // Map button title / loose handles onto real button ids when possible.
            if (isset($nodesById[$source]) && ($nodesById[$source]['type'] ?? '') === 'interactiveMessage') {
                $handle = $this->normalizeInteractiveHandle($nodesById[$source], $handle);
            }

            $addEdge($source, $target, $handle);
        }

        // Sort nodes left-to-right, top-to-bottom for sensible auto-wiring.
        $ordered = $nodes;
        usort($ordered, static function (array $a, array $b): int {
            $ax = (float) ($a['position']['x'] ?? 0);
            $bx = (float) ($b['position']['x'] ?? 0);
            if ($ax === $bx) {
                return ((float) ($a['position']['y'] ?? 0)) <=> ((float) ($b['position']['y'] ?? 0));
            }

            return $ax <=> $bx;
        });

        $entryId = $this->chatbotEntryNodeId($ordered);

        // Wire interactive buttons that are missing targets.
        foreach ($ordered as $node) {
            if (($node['type'] ?? '') !== 'interactiveMessage') {
                continue;
            }

            $buttons = is_array($node['data']['buttons'] ?? null) ? $node['data']['buttons'] : [];
            foreach ($buttons as $buttonIndex => $button) {
                if (! is_array($button)) {
                    continue;
                }
                $buttonId = trim((string) ($button['id'] ?? ''));
                if ($buttonId === '') {
                    continue;
                }
                $handleKey = $node['id'].'|'.strtolower($buttonId);
                if (isset($seen[$handleKey])) {
                    continue;
                }

                $target = $this->pickBranchTarget($ordered, $node, $edges, $entryId, $buttonIndex);
                if ($target !== null) {
                    $addEdge($node['id'], $target, $buttonId);
                }
            }
        }

        // Wire linear nodes that have no outgoing edge.
        foreach ($ordered as $index => $node) {
            $type = (string) ($node['type'] ?? '');
            if (in_array($type, ['interactiveMessage', 'jumpToStep'], true)) {
                continue;
            }

            if ($this->nodeHasOutgoing($node['id'], $edges)) {
                continue;
            }

            $next = $this->pickLinearNext($ordered, $index, $edges, $entryId);
            if ($next !== null) {
                $addEdge($node['id'], $next, 'default');
            }
        }

        // Attach orphan nodes (no incoming, not entry) from the nearest previous linear node.
        foreach ($ordered as $index => $node) {
            if ($node['id'] === $entryId) {
                continue;
            }
            if ($this->nodeHasIncoming($node['id'], $edges)) {
                continue;
            }

            $donor = $this->pickDonorForOrphan($ordered, $index, $edges);
            if ($donor === null) {
                continue;
            }

            $donorNode = $nodesById[$donor] ?? null;
            if ($donorNode !== null && ($donorNode['type'] ?? '') === 'interactiveMessage') {
                $freeHandle = $this->firstFreeButtonHandle($donorNode, $edges);
                if ($freeHandle !== null) {
                    $addEdge($donor, $node['id'], $freeHandle);
                }

                continue;
            }

            if (! $this->nodeHasOutgoing($donor, $edges)) {
                $addEdge($donor, $node['id'], 'default');

                continue;
            }

            // Last resort: fan-out from nearest previous linear node so nothing stays disconnected.
            $type = (string) (($nodesById[$donor]['type'] ?? ''));
            if (! in_array($type, ['interactiveMessage', 'jumpToStep'], true)) {
                $addEdge($donor, $node['id'], 'default', true);
            }
        }

        return array_values($edges);
    }

    /**
     * @param  array<string, mixed>  $node
     */
    private function normalizeInteractiveHandle(array $node, string $handle): string
    {
        $handle = trim($handle);
        if ($handle === '' || strtolower($handle) === 'null') {
            return 'default';
        }

        $buttons = is_array($node['data']['buttons'] ?? null) ? $node['data']['buttons'] : [];
        $ids = [];
        $titles = [];
        foreach ($buttons as $button) {
            if (! is_array($button)) {
                continue;
            }
            $id = trim((string) ($button['id'] ?? ''));
            $title = strtolower(trim((string) ($button['title'] ?? '')));
            if ($id !== '') {
                $ids[strtolower($id)] = $id;
                if ($title !== '') {
                    $titles[$title] = $id;
                }
            }
        }

        $lower = strtolower($handle);
        if (isset($ids[$lower])) {
            return $ids[$lower];
        }
        if (isset($titles[$lower])) {
            return $titles[$lower];
        }

        // output_1 / reply-0 style fallbacks → first/Nth button.
        if (preg_match('/^(?:output_|btn_|reply-?)(\d+)$/i', $handle, $matches) === 1) {
            $n = max(0, ((int) $matches[1]) - (str_starts_with(strtolower($handle), 'reply') ? 0 : 1));
            $list = array_values($ids);
            if (isset($list[$n])) {
                return $list[$n];
            }
            if (str_starts_with(strtolower($handle), 'reply') && isset($list[(int) $matches[1]])) {
                return $list[(int) $matches[1]];
            }
        }

        return $handle;
    }

    /**
     * @param  list<array<string, mixed>>  $ordered
     */
    private function chatbotEntryNodeId(array $ordered): string
    {
        foreach ($ordered as $node) {
            if (($node['type'] ?? '') === 'welcomeMessage'
                && trim((string) ($node['data']['triggerKeyword'] ?? '')) !== ''
            ) {
                return (string) $node['id'];
            }
        }

        return (string) ($ordered[0]['id'] ?? '');
    }

    /**
     * @param  list<array<string, mixed>>  $edges
     */
    private function nodeHasOutgoing(string $nodeId, array $edges): bool
    {
        foreach ($edges as $edge) {
            if ((string) ($edge['source'] ?? '') === $nodeId) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<array<string, mixed>>  $edges
     */
    private function nodeHasIncoming(string $nodeId, array $edges): bool
    {
        foreach ($edges as $edge) {
            if ((string) ($edge['target'] ?? '') === $nodeId) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<array<string, mixed>>  $ordered
     * @param  list<array<string, mixed>>  $edges
     */
    private function pickBranchTarget(array $ordered, array $sourceNode, array $edges, string $entryId, int $buttonIndex): ?string
    {
        $sourceId = (string) $sourceNode['id'];
        $sourceX = (float) ($sourceNode['position']['x'] ?? 0);
        $sourceY = (float) ($sourceNode['position']['y'] ?? 0);

        $candidates = [];
        foreach ($ordered as $node) {
            $id = (string) $node['id'];
            if ($id === $sourceId || $id === $entryId) {
                continue;
            }
            if (($node['type'] ?? '') === 'jumpToStep') {
                continue;
            }
            // Prefer still-unwired branch destinations.
            if ($this->nodeHasIncoming($id, $edges)) {
                continue;
            }
            $x = (float) ($node['position']['x'] ?? 0);
            $y = (float) ($node['position']['y'] ?? 0);
            if ($x + 20 < $sourceX) {
                continue;
            }
            $candidates[] = [
                'id' => $id,
                'score' => abs($y - ($sourceY + ($buttonIndex * 160))) + max(0, $x - $sourceX) * 0.25,
            ];
        }

        if ($candidates === []) {
            // Fall back to any node to the right, even if already targeted.
            foreach ($ordered as $node) {
                $id = (string) $node['id'];
                if ($id === $sourceId || $id === $entryId) {
                    continue;
                }
                $x = (float) ($node['position']['x'] ?? 0);
                if ($x >= $sourceX) {
                    return $id;
                }
            }

            return null;
        }

        usort($candidates, static fn (array $a, array $b): int => $a['score'] <=> $b['score']);

        return $candidates[0]['id'];
    }

    /**
     * @param  list<array<string, mixed>>  $ordered
     * @param  list<array<string, mixed>>  $edges
     */
    private function pickLinearNext(array $ordered, int $index, array $edges, string $entryId): ?string
    {
        $source = $ordered[$index];
        $sourceId = (string) $source['id'];
        $sourceX = (float) ($source['position']['x'] ?? 0);
        $sourceY = (float) ($source['position']['y'] ?? 0);

        $bestId = null;
        $bestScore = null;
        foreach ($ordered as $j => $node) {
            if ($j === $index) {
                continue;
            }
            $id = (string) $node['id'];
            if ($id === $entryId && $sourceId !== $entryId) {
                // Don't loop back to entry as the default linear next.
                continue;
            }
            if (($node['type'] ?? '') === 'jumpToStep') {
                continue;
            }
            $x = (float) ($node['position']['x'] ?? 0);
            $y = (float) ($node['position']['y'] ?? 0);
            if ($x + 10 < $sourceX) {
                continue;
            }
            $score = ($x - $sourceX) + abs($y - $sourceY) * 1.5;
            // Prefer unwired destinations slightly.
            if (! $this->nodeHasIncoming($id, $edges)) {
                $score -= 40;
            }
            if ($bestScore === null || $score < $bestScore) {
                $bestScore = $score;
                $bestId = $id;
            }
        }

        return $bestId;
    }

    /**
     * @param  list<array<string, mixed>>  $ordered
     * @param  list<array<string, mixed>>  $edges
     */
    private function pickDonorForOrphan(array $ordered, int $orphanIndex, array $edges): ?string
    {
        $orphan = $ordered[$orphanIndex];
        $orphanX = (float) ($orphan['position']['x'] ?? 0);
        $orphanY = (float) ($orphan['position']['y'] ?? 0);

        $bestFreeId = null;
        $bestFreeScore = null;
        $bestAnyId = null;
        $bestAnyScore = null;

        for ($i = $orphanIndex - 1; $i >= 0; $i--) {
            $candidate = $ordered[$i];
            $type = (string) ($candidate['type'] ?? '');
            if ($type === 'jumpToStep') {
                continue;
            }
            $id = (string) $candidate['id'];
            $x = (float) ($candidate['position']['x'] ?? 0);
            $y = (float) ($candidate['position']['y'] ?? 0);
            $score = ($orphanX - $x) + abs($orphanY - $y) * 1.25;

            $hasFreeSlot = $type === 'interactiveMessage'
                ? $this->firstFreeButtonHandle($candidate, $edges) !== null
                : ! $this->nodeHasOutgoing($id, $edges);

            if ($hasFreeSlot && ($bestFreeScore === null || $score < $bestFreeScore)) {
                $bestFreeScore = $score;
                $bestFreeId = $id;
            }

            if ($type !== 'interactiveMessage' && ($bestAnyScore === null || $score < $bestAnyScore)) {
                $bestAnyScore = $score;
                $bestAnyId = $id;
            }
        }

        return $bestFreeId ?? $bestAnyId;
    }

    /**
     * @param  array<string, mixed>  $node
     * @param  list<array<string, mixed>>  $edges
     */
    private function firstFreeButtonHandle(array $node, array $edges): ?string
    {
        $buttons = is_array($node['data']['buttons'] ?? null) ? $node['data']['buttons'] : [];
        $used = [];
        foreach ($edges as $edge) {
            if ((string) ($edge['source'] ?? '') !== (string) $node['id']) {
                continue;
            }
            $used[strtolower((string) ($edge['sourceHandle'] ?? ''))] = true;
        }

        foreach ($buttons as $button) {
            if (! is_array($button)) {
                continue;
            }
            $id = trim((string) ($button['id'] ?? ''));
            if ($id !== '' && ! isset($used[strtolower($id)])) {
                return $id;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<int, array<string, mixed>>  $templatesById
     * @return array<string, mixed>|null
     */
    private function sanitizeNodeData(string $type, array $data, array $templatesById): ?array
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
            'delay' => [
                'label' => $this->clip((string) ($data['label'] ?? 'Delay'), 60) ?: 'Delay',
                'delaySeconds' => max(3, min(30, (int) ($data['delaySeconds'] ?? $data['delay_seconds'] ?? 5))),
            ],
            'typingIndicator' => [
                'label' => $this->clip((string) ($data['label'] ?? 'Typing'), 60) ?: 'Typing',
                'delaySeconds' => max(2, min(5, (int) ($data['delaySeconds'] ?? $data['delay_seconds'] ?? 3))),
            ],
            'templateMessage' => $this->sanitizeTemplateData($data, $templatesById),
            'jumpToStep' => [
                'label' => $this->clip((string) ($data['label'] ?? 'Jump'), 60) ?: 'Jump',
                'targetNodeId' => trim((string) (
                    $data['targetNodeId']
                    ?? $data['target_node']
                    ?? $data['targetNode']
                    ?? ''
                )),
                'targetNode' => trim((string) (
                    $data['targetNodeId']
                    ?? $data['target_node']
                    ?? $data['targetNode']
                    ?? ''
                )),
            ],
            default => null,
        };
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<int, array<string, mixed>>  $templatesById
     * @return array<string, mixed>|null
     */
    private function sanitizeTemplateData(array $data, array $templatesById): ?array
    {
        $templateId = (int) ($data['templateId'] ?? $data['template_id'] ?? 0);
        if ($templateId <= 0 || ! isset($templatesById[$templateId])) {
            // Try match by code/name against catalog.
            $code = trim((string) ($data['templateCode'] ?? $data['template_code'] ?? ''));
            $name = trim((string) ($data['template_name'] ?? $data['templateName'] ?? ''));
            foreach ($templatesById as $id => $template) {
                if (($code !== '' && strcasecmp((string) $template['code'], $code) === 0)
                    || ($name !== '' && strcasecmp((string) $template['name'], $name) === 0)
                ) {
                    $templateId = $id;
                    break;
                }
            }
        }

        if ($templateId <= 0 || ! isset($templatesById[$templateId])) {
            return null;
        }

        $template = $templatesById[$templateId];

        return [
            'label' => $this->clip((string) ($data['label'] ?? $template['name'] ?? 'Template'), 60) ?: 'Template',
            'messageType' => 'template',
            'templateId' => $templateId,
            'templateCode' => (string) ($template['code'] ?? ''),
            'template_code' => (string) ($template['code'] ?? ''),
            'template_name' => (string) ($template['name'] ?? ''),
        ];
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
                ['id' => 'agent', 'title' => 'Talk to agent'],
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
     * @param  array<int, array<string, mixed>>  $templatesById
     * @return array{nodes: list<array<string, mixed>>, edges: list<array<string, mixed>>, viewport: array{x: int, y: int, zoom: float}}
     */
    /**
     * @param  array<int, array<string, mixed>>  $templatesById
     * @return array{nodes: list<array<string, mixed>>, edges: list<array<string, mixed>>, viewport: array{x: int, y: int, zoom: float}}
     */
    private function fallbackChatbotFlow(string $name, string $summary, array $templatesById): array
    {
        $brief = trim($summary) !== '' ? $summary : $name;
        $welcome = "Hi! Thanks for messaging us about {$brief}.\n\nI'm here to help — pick an option below.";
        $infoCopy = "Quick info about {$brief}:\n\nTell us what you need and we'll guide you. Reply hi anytime to reopen this menu.";
        $helpAsk = "Please share a few details about what you need regarding {$brief}.";
        $helpThanks = 'Thanks — we received your details. Our team will follow up shortly.';
        $agentCopy = 'Sure — please type your question and a teammate will assist you.';

        $nodes = [
            [
                'id' => 'welcome_1',
                'type' => 'welcomeMessage',
                'position' => ['x' => 60, 'y' => 180],
                'data' => [
                    'label' => 'Welcome',
                    'messageType' => 'text',
                    'triggerKeyword' => 'hi',
                    'welcomeMessage' => $this->clip($welcome, 900),
                ],
            ],
            [
                'id' => 'typing_1',
                'type' => 'typingIndicator',
                'position' => ['x' => 360, 'y' => 180],
                'data' => ['label' => 'Typing', 'delaySeconds' => 2],
            ],
            [
                'id' => 'menu_1',
                'type' => 'interactiveMessage',
                'position' => ['x' => 660, 'y' => 180],
                'data' => [
                    'label' => 'Main menu',
                    'interactiveType' => 'button',
                    'bodyText' => $this->clip('What would you like help with for '.$name.'?', 900),
                    'buttons' => [
                        ['id' => 'info', 'title' => 'Know more'],
                        ['id' => 'help', 'title' => 'Share details'],
                        ['id' => 'agent', 'title' => 'Talk to us'],
                    ],
                ],
            ],
            [
                'id' => 'info_reply',
                'type' => 'welcomeMessage',
                'position' => ['x' => 980, 'y' => 40],
                'data' => [
                    'label' => 'Info',
                    'messageType' => 'text',
                    'triggerKeyword' => '',
                    'welcomeMessage' => $this->clip($infoCopy, 900),
                ],
            ],
            [
                'id' => 'help_ask',
                'type' => 'welcomeMessage',
                'position' => ['x' => 980, 'y' => 220],
                'data' => [
                    'label' => 'Ask details',
                    'messageType' => 'text',
                    'triggerKeyword' => '',
                    'welcomeMessage' => $this->clip($helpAsk, 900),
                ],
            ],
            [
                'id' => 'help_wait',
                'type' => 'waitForResponse',
                'position' => ['x' => 1280, 'y' => 220],
                'data' => ['label' => 'Wait for details', 'variableName' => 'customer_details'],
            ],
            [
                'id' => 'help_reply',
                'type' => 'welcomeMessage',
                'position' => ['x' => 1580, 'y' => 220],
                'data' => [
                    'label' => 'Details received',
                    'messageType' => 'text',
                    'triggerKeyword' => '',
                    'welcomeMessage' => $helpThanks,
                ],
            ],
            [
                'id' => 'agent_reply',
                'type' => 'welcomeMessage',
                'position' => ['x' => 980, 'y' => 400],
                'data' => [
                    'label' => 'Human handoff',
                    'messageType' => 'text',
                    'triggerKeyword' => '',
                    'welcomeMessage' => $agentCopy,
                ],
            ],
        ];

        $edges = [
            ['id' => 'e1', 'source' => 'welcome_1', 'target' => 'typing_1', 'sourceHandle' => 'default', 'targetHandle' => 'default', 'type' => 'default'],
            ['id' => 'e2', 'source' => 'typing_1', 'target' => 'menu_1', 'sourceHandle' => 'default', 'targetHandle' => 'default', 'type' => 'default'],
            ['id' => 'e3', 'source' => 'menu_1', 'target' => 'info_reply', 'sourceHandle' => 'info', 'targetHandle' => 'default', 'type' => 'default'],
            ['id' => 'e4', 'source' => 'menu_1', 'target' => 'help_ask', 'sourceHandle' => 'help', 'targetHandle' => 'default', 'type' => 'default'],
            ['id' => 'e5', 'source' => 'help_ask', 'target' => 'help_wait', 'sourceHandle' => 'default', 'targetHandle' => 'default', 'type' => 'default'],
            ['id' => 'e6', 'source' => 'help_wait', 'target' => 'help_reply', 'sourceHandle' => 'default', 'targetHandle' => 'default', 'type' => 'default'],
            ['id' => 'e7', 'source' => 'menu_1', 'target' => 'agent_reply', 'sourceHandle' => 'agent', 'targetHandle' => 'default', 'type' => 'default'],
        ];

        if ($templatesById !== []) {
            $template = reset($templatesById);
            $nodes[] = [
                'id' => 'template_1',
                'type' => 'templateMessage',
                'position' => ['x' => 1280, 'y' => 40],
                'data' => [
                    'label' => (string) ($template['name'] ?? 'Template'),
                    'messageType' => 'template',
                    'templateId' => (int) $template['id'],
                    'templateCode' => (string) $template['code'],
                    'template_code' => (string) $template['code'],
                    'template_name' => (string) $template['name'],
                ],
            ];
            $edges[] = [
                'id' => 'e8',
                'source' => 'info_reply',
                'target' => 'template_1',
                'sourceHandle' => 'default',
                'targetHandle' => 'default',
                'type' => 'default',
            ];
        }

        return [
            'nodes' => $nodes,
            'edges' => $edges,
            'viewport' => ['x' => 20, 'y' => 20, 'zoom' => 0.75],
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
