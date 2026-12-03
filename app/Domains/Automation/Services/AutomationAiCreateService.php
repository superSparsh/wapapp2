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
     * Only node types that are enabled in the chatbot builder palette
     * (and safe for AI drafts — no commented-out / unreliable nodes).
     */
    private const ALLOWED_CHATBOT_NODE_TYPES = [
        'welcomeMessage',
        'interactiveMessage',
        'waitForResponse',
        'delay',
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
                'max_tokens' => $type === 'chatbot' ? 6000 : 400,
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
            Log::warning('Automation AI draft JSON parse failed', [
                'type' => $type,
                'text_preview' => mb_substr($text, 0, 500),
            ]);

            if ($type === 'chatbot') {
                $flow = $this->retryChatbotFlowOnly($apiKey, $prompt, $templates, '', '');
                if (is_array($flow) && is_array($flow['nodes'] ?? null) && $flow['nodes'] !== []) {
                    return [
                        'name' => $this->fallbackName($type, $prompt),
                        'summary' => $this->clip($prompt, 240),
                        'flow' => $flow,
                    ];
                }
            }

            return [
                'name' => $this->fallbackName($type, $prompt),
                'summary' => $text !== '' ? mb_substr($text, 0, 400) : $this->clip($prompt, 400),
                'flow' => null,
            ];
        }

        $flow = $this->extractFlowPayload($parsed);
        // If the model returned metadata but no usable graph, one focused retry helps quality.
        if ($type === 'chatbot' && (! is_array($flow) || ! is_array($flow['nodes'] ?? null) || $flow['nodes'] === [])) {
            Log::warning('Automation AI draft missing flow.nodes, retrying', [
                'keys' => array_keys($parsed),
            ]);
            $nameHint = is_string($parsed['name'] ?? null) ? (string) $parsed['name'] : '';
            $summaryHint = is_string($parsed['summary'] ?? null) ? (string) $parsed['summary'] : '';
            $flow = $this->retryChatbotFlowOnly($apiKey, $prompt, $templates, $nameHint, $summaryHint);
            if (is_array($flow)) {
                $flow = $this->extractFlowPayload($flow) ?? $flow;
            }
        }

        $name = $parsed['name'] ?? null;
        $summary = $parsed['summary'] ?? null;

        return [
            'name' => is_string($name) && trim($name) !== '' ? trim($name) : $this->fallbackName($type, $prompt),
            'summary' => is_string($summary) && trim($summary) !== '' ? trim($summary) : $this->clip($prompt, 240),
            'flow' => $flow,
        ];
    }

    /**
     * Accept common AI JSON shapes: {flow:{nodes}}, {nodes}, {data:{nodes}}, etc.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>|null
     */
    private function extractFlowPayload(array $payload): ?array
    {
        if (isset($payload['nodes']) && is_array($payload['nodes'])) {
            return [
                'nodes' => $payload['nodes'],
                'edges' => is_array($payload['edges'] ?? null) ? $payload['edges'] : [],
                'viewport' => is_array($payload['viewport'] ?? null) ? $payload['viewport'] : ['x' => 20, 'y' => 20, 'zoom' => 0.8],
            ];
        }

        foreach (['flow', 'data', 'result', 'graph', 'exported_data'] as $key) {
            if (! isset($payload[$key])) {
                continue;
            }
            if (is_string($payload[$key])) {
                $decoded = $this->parseJsonObject($payload[$key]);
                if (is_array($decoded)) {
                    $nested = $this->extractFlowPayload($decoded);
                    if ($nested !== null) {
                        return $nested;
                    }
                }

                continue;
            }
            if (is_array($payload[$key])) {
                $nested = $this->extractFlowPayload($payload[$key]);
                if ($nested !== null) {
                    return $nested;
                }
            }
        }

        return null;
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

Follow the customer's description EXACTLY for welcome copy, menu labels, questions, and branch order. Do not invent a generic support bot.

Use ONLY these enabled builder node types (never typingIndicator or dateTimeCondition):
1) welcomeMessage — data: {label, messageType:"text", triggerKeyword, welcomeMessage}
   - One entry node with triggerKeyword (e.g. hi). All other welcomeMessage nodes use triggerKeyword "".
   - Put the customer's exact welcome text in welcomeMessage when they provided it.
2) delay — data: {label, delaySeconds} (3-20) optional
3) waitForResponse — data: {label, variableName} — use when collecting free text (name, email, phone, requirement)
4) interactiveMessage — EITHER buttons OR list:
   - interactiveType "button" when there are 1-3 choices. data: {label, interactiveType:"button", bodyText, buttons:[{id,title}]}
     Edge sourceHandle MUST be "button-0", "button-1", "button-2" (index order of buttons array).
   - interactiveType "list" when there are 4+ choices (WhatsApp button limit is 3). data: {
       label, interactiveType:"list", bodyText, buttonText:"View options",
       sections:[{title:"Options", rows:[{id,title,description}]}]
     }
     Edge sourceHandle MUST be "interactive-0-0", "interactive-0-1", ... matching row order.
5) templateMessage — only if it clearly fits; {$templateRule}
   - Quick-reply edges use "reply-0", "reply-1", ...
6) jumpToStep — data: {label, targetNodeId} to return to main menu when asked

Structure:
- Implement EVERY branch the customer described (services, quote, talk to team, back/main menu, etc.).
- Ask one question at a time. Keep copy friendly and professional.
- 8 to 28 nodes is OK for detailed prompts. Wire EVERY branch. No orphan nodes.
- Every node: unique id, type, position {x,y}, data.
- Edges: {id, source, target, sourceHandle, targetHandle:"default", type:"default"}.
- Linear steps use sourceHandle "default". Layout left-to-right (x += ~280); branches change y.
- Do NOT use typingIndicator, dateTimeCondition, httpRequest, functionCall, naturalLanguage, mediaMessage, carousel.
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
                'max_tokens' => 6000,
            ]);
        } catch (\Throwable $exception) {
            $this->throwIfAiUnavailable($exception);

            Log::warning('Automation AI chatbot flow retry failed', [
                'error' => $exception->getMessage(),
            ]);

            return null;
        }

        $parsed = $this->parseJsonObject(trim((string) ($result['text'] ?? '')));
        if (! is_array($parsed)) {
            return null;
        }

        return $this->extractFlowPayload($parsed);
    }

    /**
     * Build a usable draft from the user's description when the model JSON is incomplete.
     *
     * @return array{nodes: list<array<string, mixed>>, edges: list<array<string, mixed>>, viewport: array{x: int, y: int, zoom: float}}
     */
    private function promptAwareChatbotFlow(string $name, string $summary, string $prompt): array
    {
        $welcome = $this->extractQuotedBlock($prompt)
            ?? ('Hello! Welcome to '.$name.".\n\nThank you for reaching out. How can I help you today?");

        $menuButtons = $this->extractBulletGroup($prompt, [
            'Add interactive buttons',
            'interactive buttons',
            'Main menu',
            'What are you looking for',
        ], [
            ['id' => 'services', 'title' => 'Our Services'],
            ['id' => 'quote', 'title' => 'Get a Quote'],
            ['id' => 'agent', 'title' => 'Talk to Team'],
        ]);

        // Keep WhatsApp button limit.
        $menuButtons = array_slice($menuButtons, 0, 3);

        $serviceRows = $this->extractBulletGroup($prompt, [
            'Our Services Flow',
            'services we offer',
            'Website Development',
        ], [
            ['id' => 'website', 'title' => 'Website Development'],
            ['id' => 'mobile', 'title' => 'Mobile App Development'],
            ['id' => 'marketing', 'title' => 'Digital Marketing'],
            ['id' => 'ecommerce', 'title' => 'E-commerce Solutions'],
        ]);

        $nodes = [
            [
                'id' => 'welcome_1',
                'type' => 'welcomeMessage',
                'position' => ['x' => 40, 'y' => 180],
                'data' => [
                    'label' => 'Welcome',
                    'messageType' => 'text',
                    'triggerKeyword' => 'hi',
                    'welcomeMessage' => $this->clip($welcome, 1500),
                ],
            ],
            [
                'id' => 'menu_1',
                'type' => 'interactiveMessage',
                'position' => ['x' => 360, 'y' => 180],
                'data' => [
                    'label' => 'Main menu',
                    'interactiveType' => 'button',
                    'interactive_type' => 'button',
                    'bodyText' => 'What are you looking for today?',
                    'buttons' => $menuButtons,
                ],
            ],
            [
                'id' => 'services_intro',
                'type' => 'welcomeMessage',
                'position' => ['x' => 700, 'y' => 20],
                'data' => [
                    'label' => 'Services intro',
                    'messageType' => 'text',
                    'triggerKeyword' => '',
                    'welcomeMessage' => 'Here are the services we offer. Please select one to know more.',
                ],
            ],
            [
                'id' => 'services_list',
                'type' => 'interactiveMessage',
                'position' => ['x' => 1000, 'y' => 20],
                'data' => count($serviceRows) > 3
                    ? [
                        'label' => 'Services',
                        'interactiveType' => 'list',
                        'interactive_type' => 'list',
                        'bodyText' => 'Choose a service:',
                        'buttonText' => 'View services',
                        'sections' => [[
                            'title' => 'Services',
                            'rows' => array_map(static function (array $row): array {
                                return [
                                    'id' => (string) $row['id'],
                                    'title' => (string) $row['title'],
                                    'description' => '',
                                ];
                            }, array_slice($serviceRows, 0, 10)),
                        ]],
                        'buttons' => [],
                    ]
                    : [
                        'label' => 'Services',
                        'interactiveType' => 'button',
                        'interactive_type' => 'button',
                        'bodyText' => 'Choose a service:',
                        'buttons' => array_slice($serviceRows, 0, 3),
                    ],
            ],
            [
                'id' => 'service_detail',
                'type' => 'welcomeMessage',
                'position' => ['x' => 1340, 'y' => 20],
                'data' => [
                    'label' => 'Service detail',
                    'messageType' => 'text',
                    'triggerKeyword' => '',
                    'welcomeMessage' => 'Great choice! Our team specializes in this area and can guide you with the right approach for your goals.',
                ],
            ],
            [
                'id' => 'service_followup',
                'type' => 'interactiveMessage',
                'position' => ['x' => 1680, 'y' => 20],
                'data' => [
                    'label' => 'Discuss service',
                    'interactiveType' => 'button',
                    'interactive_type' => 'button',
                    'bodyText' => 'Would you like to discuss this service with our team?',
                    'buttons' => [
                        ['id' => 'contact', 'title' => 'Yes, Contact Me'],
                        ['id' => 'explore', 'title' => 'Explore More'],
                        ['id' => 'main', 'title' => 'Main Menu'],
                    ],
                ],
            ],
            [
                'id' => 'quote_ask',
                'type' => 'welcomeMessage',
                'position' => ['x' => 700, 'y' => 260],
                'data' => [
                    'label' => 'Quote start',
                    'messageType' => 'text',
                    'triggerKeyword' => '',
                    'welcomeMessage' => 'Sure — I can help with a price quote. Please share your full name.',
                ],
            ],
            [
                'id' => 'quote_wait_name',
                'type' => 'waitForResponse',
                'position' => ['x' => 1000, 'y' => 260],
                'data' => ['label' => 'Wait name', 'variableName' => 'full_name'],
            ],
            [
                'id' => 'quote_email',
                'type' => 'welcomeMessage',
                'position' => ['x' => 1340, 'y' => 260],
                'data' => [
                    'label' => 'Ask email',
                    'messageType' => 'text',
                    'triggerKeyword' => '',
                    'welcomeMessage' => 'Thanks! Please share your email address.',
                ],
            ],
            [
                'id' => 'quote_wait_email',
                'type' => 'waitForResponse',
                'position' => ['x' => 1680, 'y' => 260],
                'data' => ['label' => 'Wait email', 'variableName' => 'email'],
            ],
            [
                'id' => 'quote_phone',
                'type' => 'welcomeMessage',
                'position' => ['x' => 2020, 'y' => 260],
                'data' => [
                    'label' => 'Ask phone',
                    'messageType' => 'text',
                    'triggerKeyword' => '',
                    'welcomeMessage' => 'Please share your contact number.',
                ],
            ],
            [
                'id' => 'quote_wait_phone',
                'type' => 'waitForResponse',
                'position' => ['x' => 2360, 'y' => 260],
                'data' => ['label' => 'Wait phone', 'variableName' => 'phone'],
            ],
            [
                'id' => 'quote_thanks',
                'type' => 'welcomeMessage',
                'position' => ['x' => 2700, 'y' => 260],
                'data' => [
                    'label' => 'Quote thanks',
                    'messageType' => 'text',
                    'triggerKeyword' => '',
                    'welcomeMessage' => 'Thank you for sharing your details! Our team will get in touch with you shortly.',
                ],
            ],
            [
                'id' => 'agent_ask',
                'type' => 'welcomeMessage',
                'position' => ['x' => 700, 'y' => 500],
                'data' => [
                    'label' => 'Agent ask',
                    'messageType' => 'text',
                    'triggerKeyword' => '',
                    'welcomeMessage' => 'Please briefly describe your requirement, and we can connect you with our team.',
                ],
            ],
            [
                'id' => 'agent_wait',
                'type' => 'waitForResponse',
                'position' => ['x' => 1000, 'y' => 500],
                'data' => ['label' => 'Wait requirement', 'variableName' => 'requirement'],
            ],
            [
                'id' => 'agent_menu',
                'type' => 'interactiveMessage',
                'position' => ['x' => 1340, 'y' => 500],
                'data' => [
                    'label' => 'Agent options',
                    'interactiveType' => 'button',
                    'interactive_type' => 'button',
                    'bodyText' => 'What would you like to do next?',
                    'buttons' => [
                        ['id' => 'connect', 'title' => 'Connect Agent'],
                        ['id' => 'main', 'title' => 'Main Menu'],
                    ],
                ],
            ],
            [
                'id' => 'agent_handoff',
                'type' => 'welcomeMessage',
                'position' => ['x' => 1680, 'y' => 500],
                'data' => [
                    'label' => 'Handoff',
                    'messageType' => 'text',
                    'triggerKeyword' => '',
                    'welcomeMessage' => 'Thanks! A teammate will assist you shortly.',
                ],
            ],
            [
                'id' => 'jump_menu',
                'type' => 'jumpToStep',
                'position' => ['x' => 2020, 'y' => 500],
                'data' => [
                    'label' => 'Back to menu',
                    'targetNodeId' => 'menu_1',
                    'targetNode' => 'menu_1',
                ],
            ],
        ];

        $edges = [
            ['id' => 'e1', 'source' => 'welcome_1', 'target' => 'menu_1', 'sourceHandle' => 'default', 'targetHandle' => 'default', 'type' => 'default'],
            ['id' => 'e2', 'source' => 'menu_1', 'target' => 'services_intro', 'sourceHandle' => 'button-0', 'targetHandle' => 'default', 'type' => 'default'],
            ['id' => 'e3', 'source' => 'menu_1', 'target' => 'quote_ask', 'sourceHandle' => 'button-1', 'targetHandle' => 'default', 'type' => 'default'],
            ['id' => 'e4', 'source' => 'menu_1', 'target' => 'agent_ask', 'sourceHandle' => 'button-2', 'targetHandle' => 'default', 'type' => 'default'],
            ['id' => 'e5', 'source' => 'services_intro', 'target' => 'services_list', 'sourceHandle' => 'default', 'targetHandle' => 'default', 'type' => 'default'],
            ['id' => 'e6', 'source' => 'services_list', 'target' => 'service_detail', 'sourceHandle' => count($serviceRows) > 3 ? 'interactive-0-0' : 'button-0', 'targetHandle' => 'default', 'type' => 'default'],
            ['id' => 'e7', 'source' => 'service_detail', 'target' => 'service_followup', 'sourceHandle' => 'default', 'targetHandle' => 'default', 'type' => 'default'],
            ['id' => 'e8', 'source' => 'service_followup', 'target' => 'quote_ask', 'sourceHandle' => 'button-0', 'targetHandle' => 'default', 'type' => 'default'],
            ['id' => 'e9', 'source' => 'service_followup', 'target' => 'services_list', 'sourceHandle' => 'button-1', 'targetHandle' => 'default', 'type' => 'default'],
            ['id' => 'e10', 'source' => 'service_followup', 'target' => 'jump_menu', 'sourceHandle' => 'button-2', 'targetHandle' => 'default', 'type' => 'default'],
            ['id' => 'e11', 'source' => 'quote_ask', 'target' => 'quote_wait_name', 'sourceHandle' => 'default', 'targetHandle' => 'default', 'type' => 'default'],
            ['id' => 'e12', 'source' => 'quote_wait_name', 'target' => 'quote_email', 'sourceHandle' => 'default', 'targetHandle' => 'default', 'type' => 'default'],
            ['id' => 'e13', 'source' => 'quote_email', 'target' => 'quote_wait_email', 'sourceHandle' => 'default', 'targetHandle' => 'default', 'type' => 'default'],
            ['id' => 'e14', 'source' => 'quote_wait_email', 'target' => 'quote_phone', 'sourceHandle' => 'default', 'targetHandle' => 'default', 'type' => 'default'],
            ['id' => 'e15', 'source' => 'quote_phone', 'target' => 'quote_wait_phone', 'sourceHandle' => 'default', 'targetHandle' => 'default', 'type' => 'default'],
            ['id' => 'e16', 'source' => 'quote_wait_phone', 'target' => 'quote_thanks', 'sourceHandle' => 'default', 'targetHandle' => 'default', 'type' => 'default'],
            ['id' => 'e17', 'source' => 'agent_ask', 'target' => 'agent_wait', 'sourceHandle' => 'default', 'targetHandle' => 'default', 'type' => 'default'],
            ['id' => 'e18', 'source' => 'agent_wait', 'target' => 'agent_menu', 'sourceHandle' => 'default', 'targetHandle' => 'default', 'type' => 'default'],
            ['id' => 'e19', 'source' => 'agent_menu', 'target' => 'agent_handoff', 'sourceHandle' => 'button-0', 'targetHandle' => 'default', 'type' => 'default'],
            ['id' => 'e20', 'source' => 'agent_menu', 'target' => 'jump_menu', 'sourceHandle' => 'button-1', 'targetHandle' => 'default', 'type' => 'default'],
        ];

        // Wire remaining service list rows to the same detail node.
        if (count($serviceRows) > 3) {
            for ($i = 1, $n = min(10, count($serviceRows)); $i < $n; $i++) {
                $edges[] = [
                    'id' => 'es'.$i,
                    'source' => 'services_list',
                    'target' => 'service_detail',
                    'sourceHandle' => 'interactive-0-'.$i,
                    'targetHandle' => 'default',
                    'type' => 'default',
                ];
            }
        } elseif (count($serviceRows) > 1) {
            for ($i = 1, $n = min(3, count($serviceRows)); $i < $n; $i++) {
                $edges[] = [
                    'id' => 'es'.$i,
                    'source' => 'services_list',
                    'target' => 'service_detail',
                    'sourceHandle' => 'button-'.$i,
                    'targetHandle' => 'default',
                    'type' => 'default',
                ];
            }
        }

        return [
            'nodes' => $nodes,
            'edges' => $edges,
            'viewport' => ['x' => 0, 'y' => 0, 'zoom' => 0.55],
        ];
    }

    private function extractQuotedBlock(string $prompt): ?string
    {
        if (preg_match('/"([\s\S]{20,800}?)"/', $prompt, $matches) !== 1) {
            return null;
        }

        $text = trim(str_replace(["\r\n", "\r"], "\n", $matches[1]));

        return $text !== '' ? $text : null;
    }

    /**
     * @param  list<string>  $anchors
     * @param  list<array{id: string, title: string}>  $defaults
     * @return list<array{id: string, title: string}>
     */
    private function extractBulletGroup(string $prompt, array $anchors, array $defaults): array
    {
        $lines = preg_split('/\R/', $prompt) ?: [];
        $start = null;
        foreach ($lines as $index => $line) {
            foreach ($anchors as $anchor) {
                if (stripos($line, $anchor) !== false) {
                    $start = $index;
                    break 2;
                }
            }
        }

        if ($start === null) {
            return $defaults;
        }

        $items = [];
        for ($i = $start + 1; $i < count($lines); $i++) {
            $line = trim($lines[$i]);
            if ($line === '') {
                if ($items !== []) {
                    break;
                }

                continue;
            }
            if (! preg_match('/^(?:[-*]|\d+\.)\s+(.+)$/', $line, $matches)) {
                if ($items !== []) {
                    break;
                }

                continue;
            }
            $title = $this->clip(trim($matches[1], " \t\"'"), 20);
            if ($title === '') {
                continue;
            }
            $id = preg_replace('/[^a-z0-9_]/', '', strtolower($title)) ?: ('opt_'.(count($items) + 1));
            $items[] = ['id' => mb_substr($id, 0, 20), 'title' => $title];
            if (count($items) >= 8) {
                break;
            }
        }

        return $items !== [] ? $items : $defaults;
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
    private function createChatbot(string $name, string $summary, ?array $flowData, string $prompt = ''): array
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

        $rawNodeCount = is_array($flowData['nodes'] ?? null) ? count($flowData['nodes']) : 0;
        $graph = $this->sanitizeChatbotFlow($flowData, $templatesById);

        if ($graph === null || count($graph['nodes']) < 3) {
            Log::warning('Automation AI chatbot sanitize produced incomplete graph; using prompt-aware fallback', [
                'raw_nodes' => $rawNodeCount,
                'sanitized_nodes' => is_array($graph['nodes'] ?? null) ? count($graph['nodes']) : 0,
                'name' => $name,
            ]);
            $fallback = $this->promptAwareChatbotFlow($name, $summary, $prompt !== '' ? $prompt : $summary);
            $graph = $this->sanitizeChatbotFlow($fallback, $templatesById) ?? $fallback;
        }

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
            if (! is_array($rawNode) || $index >= 28) {
                continue;
            }

            $type = $this->normalizeNodeType((string) ($rawNode['type'] ?? ''));
            // Map disabled palette nodes to a safe substitute when the model still emits them.
            if ($type === 'typingIndicator') {
                $type = 'delay';
                $rawNode['data'] = array_merge(
                    is_array($rawNode['data'] ?? null) ? $rawNode['data'] : [],
                    ['label' => 'Short pause', 'delaySeconds' => 3],
                );
            }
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

            // Map button/list titles onto React Flow handle ids (button-0 / interactive-0-0).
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

            foreach ($this->interactiveHandleIds($node) as $buttonIndex => $handleId) {
                $handleKey = $node['id'].'|'.strtolower($handleId);
                if (isset($seen[$handleKey])) {
                    continue;
                }

                $target = $this->pickBranchTarget($ordered, $node, $edges, $entryId, $buttonIndex);
                if ($target !== null) {
                    $addEdge($node['id'], $target, $handleId);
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

    private function normalizeNodeType(string $type): string
    {
        $type = trim($type);
        if ($type === '') {
            return '';
        }

        $compact = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', $type) ?? $type);
        $aliases = [
            'welcomemessage' => 'welcomeMessage',
            'welcome' => 'welcomeMessage',
            'textmessage' => 'welcomeMessage',
            'interactivemessage' => 'interactiveMessage',
            'interactive' => 'interactiveMessage',
            'waitforresponse' => 'waitForResponse',
            'wait' => 'waitForResponse',
            'delay' => 'delay',
            'templatemessage' => 'templateMessage',
            'template' => 'templateMessage',
            'jumptostep' => 'jumpToStep',
            'jump' => 'jumpToStep',
            'typingindicator' => 'typingIndicator',
        ];

        return $aliases[$compact] ?? $type;
    }

    /**
     * React Flow canvas handle ids for an interactive node.
     *
     * @param  array<string, mixed>  $node
     * @return list<string>
     */
    private function interactiveHandleIds(array $node): array
    {
        $data = is_array($node['data'] ?? null) ? $node['data'] : [];
        $type = strtolower((string) ($data['interactiveType'] ?? 'button'));

        if ($type === 'list') {
            $handles = [];
            $sections = is_array($data['sections'] ?? null) ? $data['sections'] : [];
            foreach ($sections as $sectionIndex => $section) {
                if (! is_array($section)) {
                    continue;
                }
                $rows = is_array($section['rows'] ?? null) ? $section['rows'] : [];
                foreach ($rows as $rowIndex => $row) {
                    if (! is_array($row)) {
                        continue;
                    }
                    $handles[] = 'interactive-'.$sectionIndex.'-'.$rowIndex;
                }
            }

            return $handles;
        }

        $buttons = is_array($data['buttons'] ?? null) ? $data['buttons'] : [];
        $handles = [];
        foreach (array_values($buttons) as $index => $button) {
            if (is_array($button)) {
                $handles[] = 'button-'.$index;
            }
        }

        return $handles;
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

        $lower = strtolower($handle);
        $handles = $this->interactiveHandleIds($node);
        if ($handles === []) {
            return $handle;
        }

        if (in_array($handle, $handles, true) || in_array($lower, array_map('strtolower', $handles), true)) {
            foreach ($handles as $candidate) {
                if (strtolower($candidate) === $lower) {
                    return $candidate;
                }
            }
        }

        $data = is_array($node['data'] ?? null) ? $node['data'] : [];
        $interactiveType = strtolower((string) ($data['interactiveType'] ?? 'button'));

        if ($interactiveType === 'list') {
            $sections = is_array($data['sections'] ?? null) ? $data['sections'] : [];
            foreach ($sections as $sectionIndex => $section) {
                if (! is_array($section)) {
                    continue;
                }
                foreach (array_values(is_array($section['rows'] ?? null) ? $section['rows'] : []) as $rowIndex => $row) {
                    if (! is_array($row)) {
                        continue;
                    }
                    $id = strtolower(trim((string) ($row['id'] ?? '')));
                    $title = strtolower(trim((string) ($row['title'] ?? '')));
                    if ($lower === $id || $lower === $title) {
                        return 'interactive-'.$sectionIndex.'-'.$rowIndex;
                    }
                }
            }
        } else {
            foreach (array_values(is_array($data['buttons'] ?? null) ? $data['buttons'] : []) as $index => $button) {
                if (! is_array($button)) {
                    continue;
                }
                $id = strtolower(trim((string) ($button['id'] ?? '')));
                $title = strtolower(trim((string) ($button['title'] ?? '')));
                if ($lower === $id || $lower === $title) {
                    return 'button-'.$index;
                }
            }
        }

        if (preg_match('/^(?:button-|output_|btn_|reply-?)(\d+)$/i', $handle, $matches) === 1) {
            $n = (int) $matches[1];
            if (! str_starts_with($lower, 'button-') && ! str_starts_with($lower, 'reply')) {
                $n = max(0, $n - 1);
            }
            if (isset($handles[$n])) {
                return $handles[$n];
            }
        }

        if (preg_match('/^interactive-(\d+)-(\d+)$/i', $handle) === 1) {
            return $handle;
        }

        return $handles[0] ?? $handle;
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
        $used = [];
        foreach ($edges as $edge) {
            if ((string) ($edge['source'] ?? '') !== (string) $node['id']) {
                continue;
            }
            $used[strtolower((string) ($edge['sourceHandle'] ?? ''))] = true;
        }

        foreach ($this->interactiveHandleIds($node) as $handleId) {
            if (! isset($used[strtolower($handleId)])) {
                return $handleId;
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
                    1500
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
        $label = $this->clip((string) ($data['label'] ?? 'Choices'), 60) ?: 'Choices';
        $bodyText = $this->clip((string) ($data['bodyText'] ?? 'Please choose an option:'), 900) ?: 'Please choose an option:';
        $requestedType = strtolower((string) ($data['interactiveType'] ?? $data['interactive_type'] ?? 'button'));

        $rows = [];
        $sections = is_array($data['sections'] ?? null) ? $data['sections'] : [];
        foreach ($sections as $section) {
            if (! is_array($section)) {
                continue;
            }
            foreach (is_array($section['rows'] ?? null) ? $section['rows'] : [] as $row) {
                if (! is_array($row)) {
                    continue;
                }
                $title = $this->clip((string) ($row['title'] ?? ''), 24);
                if ($title === '') {
                    continue;
                }
                $id = preg_replace('/[^a-z0-9_]/', '', strtolower((string) ($row['id'] ?? ''))) ?: ('row_'.(count($rows) + 1));
                $rows[] = [
                    'id' => $id,
                    'title' => $title,
                    'description' => $this->clip((string) ($row['description'] ?? ''), 60),
                ];
            }
        }

        $buttons = [];
        $rawButtons = is_array($data['buttons'] ?? null) ? $data['buttons'] : [];
        foreach ($rawButtons as $index => $button) {
            if (! is_array($button)) {
                continue;
            }
            $title = $this->clip((string) ($button['title'] ?? ''), 20);
            if ($title === '') {
                continue;
            }
            $id = preg_replace('/[^a-z0-9_]/', '', strtolower((string) ($button['id'] ?? ''))) ?: ('btn_'.($index + 1));
            $buttons[] = ['id' => $id, 'title' => $title];
        }

        // WhatsApp allows max 3 reply buttons — promote extras to a list.
        $useList = $requestedType === 'list' || count($buttons) > 3 || count($rows) > 3;
        if ($useList) {
            if ($rows === [] && $buttons !== []) {
                foreach ($buttons as $button) {
                    $rows[] = [
                        'id' => (string) $button['id'],
                        'title' => (string) $button['title'],
                        'description' => '',
                    ];
                }
            }
            if ($rows === []) {
                $rows = [
                    ['id' => 'option_1', 'title' => 'Option 1', 'description' => ''],
                    ['id' => 'option_2', 'title' => 'Option 2', 'description' => ''],
                ];
            }
            $rows = array_slice($rows, 0, 10);

            return [
                'label' => $label,
                'interactiveType' => 'list',
                'interactive_type' => 'list',
                'bodyText' => $bodyText,
                'buttonText' => $this->clip((string) ($data['buttonText'] ?? 'View options'), 20) ?: 'View options',
                'sections' => [[
                    'title' => $this->clip((string) ($sections[0]['title'] ?? 'Options'), 24) ?: 'Options',
                    'rows' => $rows,
                ]],
                'buttons' => [],
            ];
        }

        if ($buttons === []) {
            $buttons = [
                ['id' => 'yes', 'title' => 'Yes'],
                ['id' => 'menu', 'title' => 'Main Menu'],
            ];
        }
        $buttons = array_slice($buttons, 0, 3);

        return [
            'label' => $label,
            'interactiveType' => 'button',
            'interactive_type' => 'button',
            'bodyText' => $bodyText,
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
                'id' => 'menu_1',
                'type' => 'interactiveMessage',
                'position' => ['x' => 360, 'y' => 180],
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
                'position' => ['x' => 680, 'y' => 40],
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
                'position' => ['x' => 680, 'y' => 220],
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
                'position' => ['x' => 980, 'y' => 220],
                'data' => ['label' => 'Wait for details', 'variableName' => 'customer_details'],
            ],
            [
                'id' => 'help_reply',
                'type' => 'welcomeMessage',
                'position' => ['x' => 1280, 'y' => 220],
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
                'position' => ['x' => 680, 'y' => 400],
                'data' => [
                    'label' => 'Human handoff',
                    'messageType' => 'text',
                    'triggerKeyword' => '',
                    'welcomeMessage' => $agentCopy,
                ],
            ],
        ];

        $edges = [
            ['id' => 'e1', 'source' => 'welcome_1', 'target' => 'menu_1', 'sourceHandle' => 'default', 'targetHandle' => 'default', 'type' => 'default'],
            ['id' => 'e2', 'source' => 'menu_1', 'target' => 'info_reply', 'sourceHandle' => 'info', 'targetHandle' => 'default', 'type' => 'default'],
            ['id' => 'e3', 'source' => 'menu_1', 'target' => 'help_ask', 'sourceHandle' => 'help', 'targetHandle' => 'default', 'type' => 'default'],
            ['id' => 'e4', 'source' => 'help_ask', 'target' => 'help_wait', 'sourceHandle' => 'default', 'targetHandle' => 'default', 'type' => 'default'],
            ['id' => 'e5', 'source' => 'help_wait', 'target' => 'help_reply', 'sourceHandle' => 'default', 'targetHandle' => 'default', 'type' => 'default'],
            ['id' => 'e6', 'source' => 'menu_1', 'target' => 'agent_reply', 'sourceHandle' => 'agent', 'targetHandle' => 'default', 'type' => 'default'],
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
