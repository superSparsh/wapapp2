<?php

declare(strict_types=1);

namespace App\Domains\Automation\Services;

use App\Domains\AiBot\Services\Providers\TittuGatewayProvider;
use App\Domains\AiBot\Support\AiTestBotUserMessage;
use App\Domains\Chatbot\Services\ChatbotFlowService;
use App\Domains\Drip\Services\DripCampaignService;
use App\Domains\Drip\Services\DripFlowService;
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

    private const ALLOWED_DRIP_NODE_TYPES = [
        'welcomeMessage',
        'templateMessage',
        'delay',
    ];

    public function __construct(
        private readonly ChatbotFlowService $chatbotFlowService,
        private readonly DripCampaignService $dripCampaignService,
        private readonly DripFlowService $dripFlowService,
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
            'drip' => $this->createDrip($name, $summary, $draft['flow'] ?? null, $prompt),
            default => $this->createWhatsappFlow($name, $summary, $draft['flow_json'] ?? $draft['flow'] ?? null, $prompt),
        };
    }

    /**
     * @return array{name: string, summary: string, flow?: array<string, mixed>|null, flow_json?: array<string, mixed>|null}
     */
    private function generateDraft(string $type, string $prompt): array
    {
        $apiKey = $this->platformTittuApiKey();
        $templates = in_array($type, ['chatbot', 'drip'], true) ? $this->availableTemplates() : [];

        $system = match ($type) {
            'drip' => $this->dripSystemPrompt($templates),
            'flow' => $this->whatsappFlowSystemPrompt(),
            default => $this->chatbotSystemPrompt($templates),
        };
        $userContent = match ($type) {
            'drip' => $this->moduleUserPrompt('drip marketing sequence', $prompt, $templates),
            'flow' => $this->moduleUserPrompt('WhatsApp Flow form', $prompt, []),
            default => $this->chatbotUserPrompt($prompt, $templates),
        };

        try {
            $result = $this->tittuGateway->chat([
                ['role' => 'system', 'content' => $system],
                ['role' => 'user', 'content' => $userContent],
            ], [
                'api_key' => $apiKey,
                'model' => (string) config('automation-ai.model', 'auto'),
                'temperature' => 0.4,
                'max_tokens' => match ($type) {
                    'chatbot' => 6000,
                    'flow' => 3500,
                    default => 2500,
                },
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
                'flow_json' => null,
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
                        'flow_json' => null,
                    ];
                }
            }

            return [
                'name' => $this->fallbackName($type, $prompt),
                'summary' => $text !== '' ? mb_substr($text, 0, 400) : $this->clip($prompt, 400),
                'flow' => null,
                'flow_json' => null,
            ];
        }

        $flow = $this->extractFlowPayload($parsed);
        $flowJson = is_array($parsed['flow_json'] ?? null) ? $parsed['flow_json'] : null;
        if ($flowJson === null && is_array($parsed['screens'] ?? null)) {
            $flowJson = [
                'screens' => $parsed['screens'],
                'first_screen' => $parsed['first_screen'] ?? ($parsed['screens'][0]['id'] ?? null),
            ];
        }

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
            'flow_json' => $flowJson,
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

Language rule (required):
- Write ALL customer-facing copy in clear English only (welcome text, buttons, questions, confirmations).
- Even if the user prompt mixes other languages, output English message text.

Follow the customer's description EXACTLY for welcome copy, menu labels, questions, and branch order. Do not invent a generic support bot.
- Cover the goals, options, and questions they asked for.
- Use their business context (product, service, city, pricing, lead capture, support, booking, etc.).
- Menu buttons and branch replies must match the description.
- Ask only for info they need (name, city, budget, issue, etc.) when relevant.
- End each useful path with a clear next step (thank you / team will contact / how to continue).

Use ONLY these enabled builder node types (never typingIndicator or dateTimeCondition):
1) welcomeMessage — data: {label, messageType:"text", triggerKeyword, welcomeMessage}
   - One entry node with triggerKeyword (e.g. hi). All other welcomeMessage nodes use triggerKeyword "".
   - Use the customer's welcome intent in welcomeMessage; keep the wording in English.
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
        return $this->moduleUserPrompt('WhatsApp chatbot conversation flow', $prompt, $templates);
    }

    /**
     * @param  list<array<string, mixed>>  $templates
     */
    private function moduleUserPrompt(string $label, string $prompt, array $templates): string
    {
        $parts = [
            "Build a {$label} draft from this customer description.",
            'Make it feel tailored to this exact request — not a generic template.',
            'All customer-facing messages and labels must be in English only.',
            '',
            'CUSTOMER DESCRIPTION:',
            $prompt,
            '',
            'The draft stays disabled (draft). Focus on excellent editor content.',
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
     */
    private function dripSystemPrompt(array $templates): string
    {
        $templateRule = $templates === []
            ? 'No approved templates are available. Do NOT create templateMessage nodes — use welcomeMessage text steps instead.'
            : 'You MAY use templateMessage only with templateId / exact name / code from the provided approved template list. If the customer names a template in the prompt, prefer that matching approved template.';

        return <<<PROMPT
You design WhatsApp drip marketing sequences (time-delayed campaigns), NOT chatbots and NOT WhatsApp Flow forms.
Return ONLY valid JSON (no markdown) with keys:
- name: short English title (max 60 chars)
- summary: 1-2 English sentences
- flow: { nodes: [], edges: [], viewport: {x,y,zoom} }

Language: ALL message copy in English only.

Allowed node types ONLY:
1) welcomeMessage — data: {label, messageType:"text", welcomeMessage, triggerKeyword:""}
2) delay — data: {label, delay_seconds} (use seconds; e.g. 3600=1 hour, 86400=1 day)
3) templateMessage — data: {label, messageType:"template", templateId, templateCode, template_name}
   - {$templateRule}
   - Never invent a template name that is not in the approved list.

Sequence rules:
- Build a linear drip: message/template → delay → message/template → ... (3 to 8 nodes).
- If the customer asks to use a named WhatsApp template, use templateMessage for that step.
- Otherwise welcomeMessage text steps are fine.
- Do not use interactive menus or waitForResponse.
- Wire every step with edges using sourceHandle "default".
- Every node needs unique id, type, position {x,y}, data.
- Do NOT invent chatbot-only nodes (interactiveMessage, waitForResponse, jumpToStep, typingIndicator).
PROMPT;
    }

    private function whatsappFlowSystemPrompt(): string
    {
        return <<<'PROMPT'
You design Meta WhatsApp Flow forms (multi-screen data collection), NOT chatbots and NOT drip campaigns.
Return ONLY valid JSON (no markdown) with keys:
- name: short English title (max 60 chars)
- summary: 1-2 English sentences
- flow_json: { first_screen: string, screens: [] }

Language: ALL labels/text/options in English only.

Each screen object:
{
  "id": "welcome",
  "title": "Welcome",
  "fields": [ ... ],
  "next_screen": "details_or_null",
  "conditions": []
}

Allowed field types ONLY:
- large-heading {type, text}
- small-heading {type, text}
- caption {type, text}
- text-display {type, text}
- text {type, name, label, required}
- email {type, name, label, required}
- phone {type, name, label, required}
- number {type, name, label, required}
- paragraph {type, name, label, required}
- date {type, name, label, required}
- radio {type, name, label, options:[], required}
- checkbox {type, name, label, options:[]}
- dropdown {type, name, label, options:[], required}
- opt-in {type, name, label, required}
- footer {type, label}  (required on every screen)

Rules:
- 2 to 5 screens. Chain with next_screen; last screen next_screen = null.
- first_screen must equal the first screen id.
- Ask one clear purpose per screen. Include a footer button on each screen.
- Do NOT create chatbot nodes or drip delay sequences.
PROMPT;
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
     * @param  array<string, mixed>|null  $flowData
     * @return array{type: string, name: string, summary: string, edit_url: string, id: string}
     */
    private function createDrip(string $name, string $summary, ?array $flowData, string $prompt): array
    {
        /** @var DripCampaign $campaign */
        $campaign = $this->dripCampaignService->create([
            'name' => $name,
        ]);

        $templatesById = [];
        foreach ($this->availableTemplates() as $template) {
            $templatesById[(int) $template['id']] = $template;
        }

        $graph = $this->sanitizeDripFlow($flowData, $templatesById);
        if ($graph === null || count($graph['nodes']) < 2) {
            $graph = $this->promptAwareDripFlow($name, $summary !== '' ? $summary : $prompt);
        }

        $this->dripFlowService->saveFlowData($campaign, $graph);

        return [
            'type' => 'drip',
            'name' => $campaign->name,
            'summary' => $summary,
            'edit_url' => route('automation.drip.design', $campaign),
            'id' => (string) ($campaign->uuid ?? $campaign->id),
        ];
    }

    /**
     * @param  array<string, mixed>|null  $flowJson
     * @return array{type: string, name: string, summary: string, edit_url: string, id: string}
     */
    private function createWhatsappFlow(string $name, string $summary, ?array $flowJson, string $prompt): array
    {
        /** @var WhatsappFlow $flow */
        $flow = $this->whatsappFlowService->create([
            'name' => $name,
            'categories' => ['OTHER'],
        ]);

        $json = $this->sanitizeWhatsappFlowJson($flowJson);
        if ($json === null || ($json['screens'] ?? []) === []) {
            $json = $this->promptAwareWhatsappFlowJson($name, $summary !== '' ? $summary : $prompt);
        }

        $this->whatsappFlowService->saveFlowJson($flow, $json);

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
    private function sanitizeDripFlow(?array $flowData, array $templatesById): ?array
    {
        if ($flowData === null) {
            return null;
        }

        $rawNodes = is_array($flowData['nodes'] ?? null) ? $flowData['nodes'] : [];
        if ($rawNodes === []) {
            return null;
        }

        $nodes = [];
        $ids = [];
        $index = 0;
        foreach ($rawNodes as $rawNode) {
            if (! is_array($rawNode) || $index >= 10) {
                continue;
            }

            $type = $this->normalizeNodeType((string) ($rawNode['type'] ?? ''));
            if ($type === 'interactiveMessage' || $type === 'waitForResponse' || $type === 'jumpToStep') {
                // Drip is a sequence module — convert chatbot-y nodes into plain messages.
                $type = 'welcomeMessage';
            }
            if ($type === 'typingIndicator') {
                $type = 'delay';
            }
            if (! in_array($type, self::ALLOWED_DRIP_NODE_TYPES, true)) {
                continue;
            }

            $id = trim((string) ($rawNode['id'] ?? ''));
            if ($id === '' || isset($ids[$id])) {
                $id = $type.'_'.($index + 1);
            }

            $data = is_array($rawNode['data'] ?? null) ? $rawNode['data'] : [];
            if ($type === 'welcomeMessage') {
                $data = [
                    'label' => $this->clip((string) ($data['label'] ?? 'Message'), 60) ?: 'Message',
                    'messageType' => 'text',
                    'triggerKeyword' => '',
                    'welcomeMessage' => $this->clip(
                        (string) ($data['welcomeMessage'] ?? $data['text'] ?? $data['message'] ?? 'Hello!'),
                        900
                    ) ?: 'Hello!',
                ];
            } elseif ($type === 'delay') {
                $seconds = (int) ($data['delay_seconds'] ?? $data['delaySeconds'] ?? 86400);
                $seconds = max(60, min(604800, $seconds > 0 ? $seconds : 86400));
                $data = [
                    'label' => $this->clip((string) ($data['label'] ?? 'Wait'), 60) ?: 'Wait',
                    'delay_seconds' => $seconds,
                    'delaySeconds' => $seconds,
                ];
            } else {
                $templateData = $this->sanitizeTemplateData($data, $templatesById);
                if ($templateData === null) {
                    continue;
                }
                $data = $templateData;
            }

            $position = is_array($rawNode['position'] ?? null) ? $rawNode['position'] : [];
            $nodes[] = [
                'id' => $id,
                'type' => $type,
                'position' => [
                    'x' => is_numeric($position['x'] ?? null) ? (float) $position['x'] : (80 + ($index * 280.0)),
                    'y' => is_numeric($position['y'] ?? null) ? (float) $position['y'] : 180.0,
                ],
                'data' => $data,
            ];
            $ids[$id] = true;
            $index++;
        }

        if (count($nodes) < 2) {
            return null;
        }

        $edges = [];
        $rawEdges = is_array($flowData['edges'] ?? null) ? $flowData['edges'] : [];
        foreach ($rawEdges as $i => $rawEdge) {
            if (! is_array($rawEdge)) {
                continue;
            }
            $source = trim((string) ($rawEdge['source'] ?? ''));
            $target = trim((string) ($rawEdge['target'] ?? ''));
            if ($source === '' || $target === '' || ! isset($ids[$source], $ids[$target]) || $source === $target) {
                continue;
            }
            $edges[] = [
                'id' => 'e'.($i + 1),
                'source' => $source,
                'target' => $target,
                'sourceHandle' => 'default',
                'targetHandle' => 'default',
                'type' => 'default',
            ];
        }

        if ($edges === []) {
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
            'viewport' => ['x' => 20, 'y' => 20, 'zoom' => 0.85],
        ];
    }

    /**
     * @return array{nodes: list<array<string, mixed>>, edges: list<array<string, mixed>>, viewport: array{x: int, y: int, zoom: float}}
     */
    private function promptAwareDripFlow(string $name, string $summary): array
    {
        $intro = $this->clip(
            $summary !== '' ? $summary : ('Welcome to '.$name.'. Thanks for joining — helpful updates are on the way.'),
            900
        );
        $followUp = 'Quick follow-up from '.$name.': if you need help, reply to this chat and our team will assist you.';
        $closing = 'Thanks again for connecting with '.$name.'. We look forward to helping you.';

        $nodes = [
            [
                'id' => 'msg_1',
                'type' => 'welcomeMessage',
                'position' => ['x' => 80, 'y' => 180],
                'data' => [
                    'label' => 'Day 0 message',
                    'messageType' => 'text',
                    'triggerKeyword' => '',
                    'welcomeMessage' => $intro,
                ],
            ],
            [
                'id' => 'delay_1',
                'type' => 'delay',
                'position' => ['x' => 380, 'y' => 180],
                'data' => ['label' => 'Wait 1 day', 'delay_seconds' => 86400, 'delaySeconds' => 86400],
            ],
            [
                'id' => 'msg_2',
                'type' => 'welcomeMessage',
                'position' => ['x' => 680, 'y' => 180],
                'data' => [
                    'label' => 'Day 1 message',
                    'messageType' => 'text',
                    'triggerKeyword' => '',
                    'welcomeMessage' => $followUp,
                ],
            ],
            [
                'id' => 'delay_2',
                'type' => 'delay',
                'position' => ['x' => 980, 'y' => 180],
                'data' => ['label' => 'Wait 2 days', 'delay_seconds' => 172800, 'delaySeconds' => 172800],
            ],
            [
                'id' => 'msg_3',
                'type' => 'welcomeMessage',
                'position' => ['x' => 1280, 'y' => 180],
                'data' => [
                    'label' => 'Day 3 message',
                    'messageType' => 'text',
                    'triggerKeyword' => '',
                    'welcomeMessage' => $closing,
                ],
            ],
        ];

        return [
            'nodes' => $nodes,
            'edges' => [
                ['id' => 'e1', 'source' => 'msg_1', 'target' => 'delay_1', 'sourceHandle' => 'default', 'targetHandle' => 'default', 'type' => 'default'],
                ['id' => 'e2', 'source' => 'delay_1', 'target' => 'msg_2', 'sourceHandle' => 'default', 'targetHandle' => 'default', 'type' => 'default'],
                ['id' => 'e3', 'source' => 'msg_2', 'target' => 'delay_2', 'sourceHandle' => 'default', 'targetHandle' => 'default', 'type' => 'default'],
                ['id' => 'e4', 'source' => 'delay_2', 'target' => 'msg_3', 'sourceHandle' => 'default', 'targetHandle' => 'default', 'type' => 'default'],
            ],
            'viewport' => ['x' => 20, 'y' => 20, 'zoom' => 0.8],
        ];
    }

    /**
     * @param  array<string, mixed>|null  $flowJson
     * @return array{first_screen: string, screens: list<array<string, mixed>>}|null
     */
    private function sanitizeWhatsappFlowJson(?array $flowJson): ?array
    {
        if ($flowJson === null) {
            return null;
        }

        $screensIn = is_array($flowJson['screens'] ?? null) ? $flowJson['screens'] : [];
        if ($screensIn === []) {
            return null;
        }

        $allowedFields = [
            'large-heading', 'small-heading', 'caption', 'text-display',
            'text', 'email', 'phone', 'number', 'paragraph', 'date',
            'radio', 'checkbox', 'dropdown', 'opt-in', 'footer',
        ];

        $screens = [];
        $ids = [];
        foreach ($screensIn as $index => $screen) {
            if (! is_array($screen) || count($screens) >= 5) {
                continue;
            }

            $id = preg_replace('/[^a-zA-Z_]/', '', (string) ($screen['id'] ?? '')) ?: ('screen'.($index === 0 ? '' : '_'.strtoupper(chr(65 + min(25, $index - 1)))));
            if ($id === '' || isset($ids[$id])) {
                $id = 'screen'.($index === 0 ? '' : chr(65 + min(25, $index)));
            }

            $fields = [];
            $rawFields = is_array($screen['fields'] ?? null) ? $screen['fields'] : [];
            $hasFooter = false;
            foreach ($rawFields as $field) {
                if (! is_array($field)) {
                    continue;
                }
                $type = strtolower((string) ($field['type'] ?? ''));
                if (! in_array($type, $allowedFields, true)) {
                    continue;
                }

                if (in_array($type, ['large-heading', 'small-heading', 'caption', 'text-display'], true)) {
                    $text = $this->clip((string) ($field['text'] ?? $field['label'] ?? ''), 200);
                    if ($text === '') {
                        continue;
                    }
                    $fields[] = ['type' => $type, 'text' => $text, 'label' => $text];

                    continue;
                }

                if ($type === 'footer') {
                    $fields[] = [
                        'type' => 'footer',
                        'label' => $this->clip((string) ($field['label'] ?? 'Continue'), 30) ?: 'Continue',
                    ];
                    $hasFooter = true;

                    continue;
                }

                $name = preg_replace('/[^a-z0-9_]/', '', strtolower((string) ($field['name'] ?? ''))) ?: ('field_'.(count($fields) + 1));
                $label = $this->clip((string) ($field['label'] ?? $name), 60) ?: $name;
                $entry = [
                    'type' => $type,
                    'name' => $name,
                    'label' => $label,
                    'required' => (bool) ($field['required'] ?? false),
                ];
                if (in_array($type, ['radio', 'checkbox', 'dropdown'], true)) {
                    $options = [];
                    foreach (is_array($field['options'] ?? null) ? $field['options'] : [] as $option) {
                        $optionText = $this->clip(is_string($option) ? $option : (string) ($option['label'] ?? $option['title'] ?? ''), 40);
                        if ($optionText !== '') {
                            $options[] = $optionText;
                        }
                    }
                    if ($options === []) {
                        $options = ['Option 1', 'Option 2'];
                    }
                    $entry['options'] = array_slice($options, 0, 8);
                }
                $fields[] = $entry;
            }

            if ($fields === []) {
                $fields[] = ['type' => 'large-heading', 'text' => 'Tell us more', 'label' => 'Tell us more'];
                $fields[] = ['type' => 'text', 'name' => 'details', 'label' => 'Your details', 'required' => true];
            }
            if (! $hasFooter) {
                $fields[] = ['type' => 'footer', 'label' => $index === count($screensIn) - 1 ? 'Submit' : 'Continue'];
            }

            $screens[] = [
                'id' => $id,
                'title' => $this->clip((string) ($screen['title'] ?? 'Screen'), 40) ?: 'Screen',
                'fields' => $fields,
                'next_screen' => null,
                'conditions' => [],
            ];
            $ids[$id] = true;
        }

        if ($screens === []) {
            return null;
        }

        for ($i = 0; $i < count($screens) - 1; $i++) {
            $screens[$i]['next_screen'] = $screens[$i + 1]['id'];
        }
        $screens[count($screens) - 1]['next_screen'] = null;

        $first = trim((string) ($flowJson['first_screen'] ?? ''));
        if ($first === '' || ! isset($ids[$first])) {
            $first = $screens[0]['id'];
        }

        return [
            'first_screen' => $first,
            'screens' => $screens,
        ];
    }

    /**
     * @return array{first_screen: string, screens: list<array<string, mixed>>}
     */
    private function promptAwareWhatsappFlowJson(string $name, string $summary): array
    {
        $intro = $this->clip(
            $summary !== '' ? $summary : ('Welcome to '.$name.'. Please share a few details so we can help you.'),
            200
        );

        return [
            'first_screen' => 'welcome',
            'screens' => [
                [
                    'id' => 'welcome',
                    'title' => 'Welcome',
                    'fields' => [
                        ['type' => 'large-heading', 'text' => $name, 'label' => $name],
                        ['type' => 'text-display', 'text' => $intro, 'label' => $intro],
                        ['type' => 'radio', 'name' => 'interest', 'label' => 'What are you looking for?', 'options' => ['Learn more', 'Get a quote', 'Talk to us'], 'required' => true],
                        ['type' => 'footer', 'label' => 'Continue'],
                    ],
                    'next_screen' => 'details',
                    'conditions' => [],
                ],
                [
                    'id' => 'details',
                    'title' => 'Your details',
                    'fields' => [
                        ['type' => 'small-heading', 'text' => 'Contact details', 'label' => 'Contact details'],
                        ['type' => 'text', 'name' => 'full_name', 'label' => 'Full name', 'required' => true],
                        ['type' => 'email', 'name' => 'email', 'label' => 'Email address', 'required' => true],
                        ['type' => 'phone', 'name' => 'phone', 'label' => 'Phone number', 'required' => true],
                        ['type' => 'footer', 'label' => 'Continue'],
                    ],
                    'next_screen' => 'confirm',
                    'conditions' => [],
                ],
                [
                    'id' => 'confirm',
                    'title' => 'Confirm',
                    'fields' => [
                        ['type' => 'large-heading', 'text' => 'Thank you', 'label' => 'Thank you'],
                        ['type' => 'text-display', 'text' => 'Please confirm and submit. Our team will get back to you shortly.', 'label' => 'Please confirm and submit. Our team will get back to you shortly.'],
                        ['type' => 'opt-in', 'name' => 'consent', 'label' => 'I agree to be contacted about my request', 'required' => true],
                        ['type' => 'footer', 'label' => 'Submit'],
                    ],
                    'next_screen' => null,
                    'conditions' => [],
                ],
            ],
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
            $code = trim((string) ($data['templateCode'] ?? $data['template_code'] ?? ''));
            $name = trim((string) ($data['template_name'] ?? $data['templateName'] ?? $data['label'] ?? ''));
            $templateId = $this->resolveTemplateIdFromCatalog($templatesById, $code, $name);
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
     * Match approved templates by id/code/exact name, then by contains.
     *
     * @param  array<int, array<string, mixed>>  $templatesById
     */
    private function resolveTemplateIdFromCatalog(array $templatesById, string $code, string $name): int
    {
        $code = trim($code);
        $name = trim($name);
        if ($code === '' && $name === '') {
            return 0;
        }

        foreach ($templatesById as $id => $template) {
            if ($code !== '' && strcasecmp((string) ($template['code'] ?? ''), $code) === 0) {
                return (int) $id;
            }
            if ($name !== '' && strcasecmp((string) ($template['name'] ?? ''), $name) === 0) {
                return (int) $id;
            }
        }

        if ($name === '') {
            return 0;
        }

        $needle = strtolower($name);
        foreach ($templatesById as $id => $template) {
            $candidate = strtolower(trim((string) ($template['name'] ?? '')));
            if ($candidate !== '' && (str_contains($candidate, $needle) || str_contains($needle, $candidate))) {
                return (int) $id;
            }
        }

        return 0;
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
