<?php

declare(strict_types=1);

namespace App\Domains\Chatbot\Services;

use App\Domains\AiBot\Services\AiInboundReplyService;
use App\Domains\Billing\Services\WalletService;
use App\Domains\Chatbot\Enums\NodeProcessResult;
use App\Domains\Chatbot\Support\FlowVariableResolver;
use App\Domains\Chatbot\Support\OfflineHoursEvaluator;
use App\Domains\Chatbot\Support\OptionNodeWaitHydrator;
use App\Domains\Chatbot\Support\TemplateMessageWaitHydrator;
use App\Domains\Inbox\Services\InboxOutboundService;
use App\Domains\Inbox\Support\InboxConversationWrites;
use App\Domains\TriggerTemplate\Enums\TriggerFireResult;
use App\Enums\ChatbotFlowStateStatus;
use App\Enums\MessageDirection;
use App\Enums\MessageType;
use App\Models\ChatbotFlow;
use App\Models\ChatbotFlowState;
use App\Models\Conversation;
use App\Models\Message;
use Illuminate\Support\Facades\Log;

class ChatbotFlowEngine
{
    /**
     * Maximum iterations per flow execution to prevent infinite loops.
     */
    private const MAX_ITERATIONS = 50;

    /**
     * Track processed node IDs within a single execution to detect cycles.
     *
     * @var array<string, bool>
     */
    private array $processedNodeIds = [];

    public function __construct(
        private readonly ChatbotNodeProcessor $nodeProcessor,
        private readonly FlowDataNormalizer $normalizer,
        private readonly FlowVariableResolver $variableResolver,
        private readonly WalletService $walletService,
    ) {}

    /**
     * Main entry point: process an inbound message through the chatbot engine.
     *
     * Called from InboundMessageHandler after recording the inbound message.
     */
    public function processInbound(Conversation $conversation, Message $inboundMessage): TriggerFireResult
    {
        if ($inboundMessage->direction !== MessageDirection::Inbound) {
            return TriggerFireResult::NoMatch;
        }

        $body = trim((string) $inboundMessage->body);

        if ($body === '') {
            return TriggerFireResult::NoMatch;
        }

        try {
            return $this->runInbound($conversation, $inboundMessage, $body);
        } catch (\Throwable $e) {
            Log::error('Chatbot inbound failed', [
                'conversation_id' => $conversation->id,
                'error' => $e->getMessage(),
            ]);

            if ($this->demoFlowWouldHandle($conversation, $body)) {
                $this->sendDemoFallback($conversation);

                return TriggerFireResult::Fired;
            }

            return TriggerFireResult::SendFailed;
        }
    }

    private function runInbound(Conversation $conversation, Message $inboundMessage, string $body): TriggerFireResult
    {
        // Wallet balance check. Demo flows still run so a low balance
        // does not kill a client demo.
        if (! $this->walletAllowsChatbot() && ! $this->demoFlowWouldHandle($conversation, $body)) {
            return TriggerFireResult::WalletBlocked;
        }

        // 1. "start" command → reset any existing states
        if ($this->isStartCommand($body)) {
            $this->resetConversationStates($conversation);
        }

        $isInteractiveReply = $this->inboundLooksLikeInteractiveReply($inboundMessage);

        // 2. Button/list/QR tap on a prior *chatbot-sent* message (has chatbot_* metadata).
        // List replies often omit ContextMessageId - recent tagged outbound fallback covers that.
        if ($isInteractiveReply) {
            $contextRouted = $this->tryContextNodeReply($conversation, $inboundMessage, $body);
            if ($contextRouted !== TriggerFireResult::NoMatch) {
                return $contextRouted;
            }

            $recentRouted = $this->tryRecentChatbotOptionReply($conversation, $inboundMessage, $body);
            if ($recentRouted !== TriggerFireResult::NoMatch) {
                return $recentRouted;
            }
        }

        // 3. If an interactive tap clearly matches the current waiting node options,
        // handle it before keywords (avoids option-title == trigger restarting the menu).
        if ($isInteractiveReply) {
            $matchedWait = $this->tryMatchedWaitingInteractiveReply($conversation, $inboundMessage, $body);
            if ($matchedWait !== TriggerFireResult::NoMatch) {
                return $matchedWait;
            }
        }

        // 4. Keyword trigger (legacy order). Still runs for interactive so welcome keywords
        // can beat Inbox/Campaign template-entry when the tap body is itself a trigger word.
        $triggered = $this->matchAndTriggerFlow($conversation, $inboundMessage, $body, exactOnly: false);
        if ($triggered !== TriggerFireResult::NoMatch) {
            return $triggered;
        }

        // 5. Inbox/Campaign (and other external) template button → enter matching chatbot.
        // Before waiting-state so a stale unmatched wait cannot swallow campaign/inbox taps.
        if ($isInteractiveReply) {
            $templateEntry = $this->tryTemplateEntryFromInbound($conversation, $inboundMessage, $body);
            if ($templateEntry !== TriggerFireResult::NoMatch) {
                return $templateEntry;
            }
        }

        // 6. Continue waiting reply if any (unmatched interactive stays here)
        $waitingState = $this->findWaitingState($conversation);

        if ($waitingState !== null) {
            return $this->processReply($conversation, $inboundMessage, $waitingState, $body);
        }

        // 7. Or resume an active (non-waiting) state
        $activeState = $this->findActiveState($conversation);

        if ($activeState !== null) {
            return $this->continueFromState($conversation, $activeState);
        }

        return TriggerFireResult::NoMatch;
    }

    /**
     * Process an interactive reply only when it matches the live waiting node's options/handles.
     */
    private function tryMatchedWaitingInteractiveReply(
        Conversation $conversation,
        Message $inboundMessage,
        string $body,
    ): TriggerFireResult {
        $waitingState = $this->findWaitingState($conversation);
        if ($waitingState === null) {
            return TriggerFireResult::NoMatch;
        }

        $flow = ChatbotFlow::query()->find($waitingState->chatbot_flow_id);
        if ($flow === null || ! $flow->isActive() || ! $flow->hasFlowData()) {
            return TriggerFireResult::NoMatch;
        }

        $nodeMap = $this->normalizer->normalize($flow);
        $node = $nodeMap[$waitingState->current_node_id] ?? null;
        if ($node === null) {
            return TriggerFireResult::NoMatch;
        }

        $replyId = (string) (($inboundMessage->metadata['interactive_reply_id'] ?? null)
            ?: ($inboundMessage->metadata['reply_id'] ?? ''));

        $variables = is_array($waitingState->variables) ? $waitingState->variables : [];
        $matches = $this->resolveMatchedReplyHandle($node, $body, $variables, $replyId) !== null
            || $this->resolveNextNodeFromReply($node, $body, $variables, $replyId) !== null
            || $this->replyMatchesOptionNode($node, $body, $replyId);

        if (! $matches) {
            return TriggerFireResult::NoMatch;
        }

        return $this->processReply($conversation, $inboundMessage, $waitingState, $body);
    }

    /**
     * Continue flow execution from a given state (used by delayed jobs too).
     */
    public function continueFromState(Conversation $conversation, ChatbotFlowState $state): TriggerFireResult
    {
        $flow = ChatbotFlow::query()->find($state->chatbot_flow_id);

        if ($flow === null || ! $flow->isActive() || ! $flow->hasFlowData()) {
            $this->completeState($state);

            return TriggerFireResult::NoMatch;
        }

        $nodeMap = $this->normalizer->normalize($flow);

        if ($nodeMap === []) {
            $this->completeState($state);

            return TriggerFireResult::NoMatch;
        }

        $this->processedNodeIds = [];

        return $this->executeFlowFromNode($flow, $nodeMap, $conversation, $state);
    }

    /**
     * After Inbox/Campaign sends a no-button template that matches an active flow,
     * continue from that node's Next Node (skip re-sending the template).
     * Button templates stay on the inbound tap entry path.
     */
    public function startFromOutboundTemplate(Conversation $conversation, Message $outbound): TriggerFireResult
    {
        if ($outbound->direction !== MessageDirection::Outbound) {
            return TriggerFireResult::NoMatch;
        }

        if ($outbound->message_type !== MessageType::Template) {
            return TriggerFireResult::NoMatch;
        }

        $metadata = is_array($outbound->metadata) ? $outbound->metadata : [];

        // Templates already sent by the chatbot itself must not re-enter the flow.
        if (filled($metadata['chatbot_flow_id'] ?? null)) {
            return TriggerFireResult::NoMatch;
        }

        if (! $this->walletAllowsChatbot()) {
            return TriggerFireResult::WalletBlocked;
        }

        $templateCode = trim((string) ($metadata['template_code'] ?? ''));
        $templateIdRaw = $metadata['template_id'] ?? $outbound->template_id ?? null;
        $templateId = filled($templateIdRaw) && is_numeric($templateIdRaw) ? (int) $templateIdRaw : null;

        if ($templateCode === '' && $templateId === null) {
            return TriggerFireResult::NoMatch;
        }

        $match = $this->findBestOutboundTemplateContinueMatch($conversation, $templateCode, $templateId);
        if ($match === null) {
            return TriggerFireResult::NoMatch;
        }

        /** @var ChatbotFlow $flow */
        $flow = $match['flow'];
        /** @var array<string, array<string, mixed>> $nodeMap */
        $nodeMap = $match['node_map'];
        $nodeId = (string) $match['node_id'];
        $node = $nodeMap[$nodeId] ?? null;

        if ($node === null || TemplateMessageWaitHydrator::isWaitable($node)) {
            return TriggerFireResult::NoMatch;
        }

        $nextId = $this->defaultNextNodeId($node);
        if ($nextId === null || ! isset($nodeMap[$nextId])) {
            return TriggerFireResult::NoMatch;
        }

        Log::info('Chatbot outbound template continue matched', [
            'conversation_id' => $conversation->id,
            'flow_id' => $flow->id,
            'node_id' => $nodeId,
            'next_node_id' => $nextId,
            'template_code' => $templateCode,
            'template_id' => $templateId,
            'outbound_message_id' => $outbound->id,
        ]);

        try {
            $this->resetConversationStates($conversation);

            $state = ChatbotFlowState::query()->create([
                'conversation_id' => $conversation->id,
                'chatbot_flow_id' => $flow->id,
                'current_node_id' => $nextId,
                'variables' => $this->variableResolver->withConversationContext([
                    '_flow_name' => $flow->name,
                    '_start_node' => $nodeId,
                    '_template_entry' => true,
                    '_template_outbound_continue' => true,
                    '_template_outbound_message_id' => $outbound->id,
                ], $conversation),
                'status' => ChatbotFlowStateStatus::Active,
                'expires_at' => now()->addMinutes((int) config('chatbot.state_ttl_minutes', 2)),
            ]);

            $this->processedNodeIds = [];

            return $this->executeFlowFromNode($flow, $nodeMap, $conversation, $state);
        } catch (\Throwable $e) {
            Log::error('Chatbot outbound template continue error', [
                'flow_id' => $flow->id,
                'node_id' => $nodeId,
                'error' => $e->getMessage(),
            ]);

            return TriggerFireResult::SendFailed;
        }
    }

    // ─── Private: Start Command ─────────────────────────────────────

    private function isStartCommand(string $body): bool
    {
        $command = (string) config('chatbot.start_command', 'start');

        return mb_strtolower(trim($body)) === mb_strtolower($command);
    }

    private function resetConversationStates(Conversation $conversation): void
    {
        ChatbotFlowState::query()
            ->forConversation($conversation->id)
            ->whereIn('status', [
                ChatbotFlowStateStatus::Active->value,
                ChatbotFlowStateStatus::Waiting->value,
                ChatbotFlowStateStatus::Delayed->value,
            ])
            ->update([
                'status' => ChatbotFlowStateStatus::Expired,
                'processed_at' => now(),
            ]);
    }

    // ─── Private: State Lookups ──────────────────────────────────────

    private function findWaitingState(Conversation $conversation): ?ChatbotFlowState
    {
        return ChatbotFlowState::query()
            ->forConversation($conversation->id)
            ->waiting()
            ->where('expires_at', '>', now())
            ->orderByDesc('id')
            ->first();
    }

    private function findActiveState(Conversation $conversation): ?ChatbotFlowState
    {
        return ChatbotFlowState::query()
            ->forConversation($conversation->id)
            ->active()
            ->where('expires_at', '>', now())
            ->orderByDesc('id')
            ->first();
    }

    // ─── Private: Reply Processing ──────────────────────────────────

    private function processReply(
        Conversation $conversation,
        Message $inboundMessage,
        ChatbotFlowState $state,
        string $replyBody,
    ): TriggerFireResult {
        $flow = ChatbotFlow::query()->find($state->chatbot_flow_id);

        if ($flow === null || ! $flow->isActive()) {
            $state->markExpired();

            return TriggerFireResult::NoMatch;
        }

        $nodeMap = $this->normalizer->normalize($flow);
        $currentNodeId = $state->current_node_id;
        $currentNode = $nodeMap[$currentNodeId] ?? null;

        if ($currentNode === null) {
            $state->markExpired();

            return TriggerFireResult::NoMatch;
        }

        // Store the user's response in variables
        $waitVariableName = (string) ($state->variables['_wait_variable_name'] ?? 'user_response');
        if ($waitVariableName === '') {
            $waitVariableName = 'user_response';
        }
        $variables = $state->variables ?? [];

        // Interactive button/list replies must not overwrite a prior Wait custom key
        // (e.g. selected_Date) when _wait_variable_name was left stale.
        $isInteractiveOptionReply = is_array($variables['_interactive_options'] ?? null)
            && $variables['_interactive_options'] !== [];
        if ($isInteractiveOptionReply) {
            $variables['user_response'] = $replyBody;
        } else {
            $variables[$waitVariableName] = $replyBody;
        }
        $variables['_last_reply'] = $replyBody;
        $variables['_last_reply_type'] = (string) $inboundMessage->message_type->value;
        $replyId = (string) (($inboundMessage->metadata['interactive_reply_id'] ?? null)
            ?: ($inboundMessage->metadata['reply_id'] ?? ''));
        if ($replyId !== '') {
            $variables['_last_reply_id'] = $replyId;
        }

        // WhatsApp Flow form submit (nfm_reply): merge field values for later $(field) use.
        $isFlowCompletion = $this->isWhatsappFlowCompletionReply($inboundMessage);
        $flowFormVars = $this->extractWhatsappFlowFormVariables($inboundMessage);
        if ($flowFormVars !== []) {
            foreach ($flowFormVars as $key => $value) {
                $variables[$key] = $value;
            }
            $variables['_whatsapp_flow_form'] = $flowFormVars;
        }

        $state->forceFill([
            'variables' => $variables,
            'status' => ChatbotFlowStateStatus::Active,
        ])->save();

        // Find the next node based on the reply
        $matchedHandle = $this->resolveMatchedReplyHandle($currentNode, $replyBody, $variables, $replyId);
        $nextNodeId = $matchedHandle !== null
            ? $this->nextNodeIdFromHandle($currentNode, $matchedHandle)
            : $this->resolveNextNodeFromReply($currentNode, $replyBody, $variables, $replyId);

        $waitingOnFlow = $this->isWhatsappFlowWaitNode($currentNode, $variables);
        // Fallback: some BSPs deliver Flow submit as plain "Sent" without nfm metadata.
        if (! $isFlowCompletion && $waitingOnFlow && $this->looksLikeWhatsappFlowSentBody($replyBody)) {
            $isFlowCompletion = true;
        }

        // Flow completion is not a button/list match - continue via default / delivered / sole edge.
        if ($nextNodeId === null && $isFlowCompletion && $waitingOnFlow) {
            $nextNodeId = $this->nextNodeAfterWhatsappFlow($currentNode);
            $matchedHandle = null;
        }

        if ($nextNodeId === null && $this->nodeRequiresMatchedReply($currentNode, $variables)) {
            // Waiting on interactive / QR - do NOT default-continue on random text
            // (that ate "pikaboo" and jumped into a broken WhatsApp Flow send).
            //
            // If AI Assistant would handle this chat, release ownership so free-text
            // is not swallowed forever (refreshExpiry used to keep the wait alive).
            if (app(AiInboundReplyService::class)->isEligibleForAutoReply($conversation)) {
                $state->markExpired();

                Log::info('Chatbot released unmatched wait to AI', [
                    'conversation_id' => $conversation->id,
                    'flow_id' => $flow->id,
                    'node_id' => $currentNodeId,
                    'reply' => $replyBody,
                ]);

                return TriggerFireResult::NoMatch;
            }

            $state->forceFill([
                'status' => ChatbotFlowStateStatus::Waiting,
                'current_node_id' => $currentNodeId,
            ])->save();
            // Do not refresh expiry - unmatched free-text should not extend the wait forever.

            Log::info('Chatbot waiting reply unmatched; staying on node', [
                'conversation_id' => $conversation->id,
                'flow_id' => $flow->id,
                'node_id' => $currentNodeId,
                'reply' => $replyBody,
            ]);

            // Legacy marks the inbound turn as consumed when chatbot owns the wait.
            // Returning Fired prevents AI / trigger-templates from hijacking mid-flow.
            return TriggerFireResult::Fired;
        }

        if ($nextNodeId === null) {
            // Free-text wait nodes may continue via default/output_1
            $nextNodeId = $this->defaultNextNodeId($currentNode);
            $matchedHandle = null;
        }

        if ($nextNodeId === null || ! isset($nodeMap[$nextNodeId])) {
            $this->completeState($state);

            return TriggerFireResult::Fired;
        }

        // Multi-send: same button/handle with multiple edges → send each target in order.
        // Single connection stays on the original executeFlowFromNode path.
        $targets = [$nextNodeId];
        if ($matchedHandle !== null) {
            $fromHandle = $this->connectionTargetsFromHandle($currentNode, $matchedHandle);
            if (count($fromHandle) > 1) {
                $targets = $fromHandle;
            }
        }

        $this->processedNodeIds = [];

        if (count($targets) === 1) {
            $state->forceFill(['current_node_id' => $targets[0]])->save();
            $result = $this->executeFlowFromNode($flow, $nodeMap, $conversation, $state);
        } else {
            $result = $this->executeFanOutTargets($flow, $nodeMap, $conversation, $state, $targets);
        }

        $this->markConversationRead($conversation);

        return $result;
    }

    /**
     * Interactive / quick-reply waits require an explicit branch match.
     *
     * @param  array<string, mixed>  $node
     * @param  array<string, mixed>  $variables
     */
    private function nodeRequiresMatchedReply(array $node, array $variables): bool
    {
        $nodeClass = (string) ($node['class'] ?? $node['type'] ?? '');
        $data = is_array($node['data'] ?? null) ? $node['data'] : [];
        $interactiveType = strtolower((string) ($data['interactiveType'] ?? $data['interactive_type'] ?? $data['type'] ?? ''));

        if (in_array($nodeClass, ['interactiveMessage', 'carouselTemplate', 'whatsappFlowTemplate'], true)) {
            return true;
        }

        if (in_array($interactiveType, ['button', 'list', 'flow'], true)) {
            return true;
        }

        if (! empty($variables['_interactive_options']) || ! empty($variables['_quick_replies'])) {
            return true;
        }

        // Wait-for-response free-text: any reply continues via default edge.
        // Only require a matched handle when quick-replies were actually armed.
        if ($nodeClass === 'waitForResponse') {
            return ! empty($variables['_quick_replies']);
        }

        foreach (array_keys($node['outputs'] ?? []) as $handle) {
            $handle = (string) $handle;
            if (
                str_starts_with($handle, 'reply-')
                || str_starts_with($handle, 'button-')
                || str_starts_with($handle, 'interactive-')
                || str_starts_with($handle, 'carousel-')
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Resolve next node from a user reply to an interactive / quick-reply / carousel node.
     * Matches legacy React handles: button-{i}, interactive-{section}-{row}, carousel-{card}-{btn}.
     *
     * @param  array<string, mixed>  $node
     * @param  array<string, mixed>  $variables
     */
    private function resolveNextNodeFromReply(
        array $node,
        string $replyBody,
        array $variables,
        string $replyId = '',
    ): ?string {
        $data = is_array($node['data'] ?? null) ? $node['data'] : [];
        $nodeClass = (string) ($node['class'] ?? $node['type'] ?? '');
        $interactiveType = strtolower((string) ($data['interactiveType'] ?? $data['interactive_type'] ?? $data['type'] ?? ''));

        if ($nodeClass === 'interactiveMessage' || in_array($interactiveType, ['button', 'list'], true)) {
            $fromInteractive = $this->resolveInteractiveHandle($node, $data, $replyBody, $replyId);
            if ($fromInteractive !== null) {
                return $fromInteractive;
            }
        }

        if ($nodeClass === 'carouselTemplate') {
            $fromCarousel = $this->resolveCarouselHandle($node, $data, $replyBody);
            if ($fromCarousel !== null) {
                return $fromCarousel;
            }
        }

        $outputs = $node['outputs'] ?? [];
        $replyLower = mb_strtolower(trim($replyBody));
        $replyIdLower = mb_strtolower(trim($replyId));

        // Direct handle match (exact)
        foreach ($outputs as $handle => $output) {
            $connections = $output['connections'] ?? [];
            if ($connections === []) {
                continue;
            }
            $handleLower = mb_strtolower((string) $handle);
            if ($handleLower === $replyLower || ($replyIdLower !== '' && $handleLower === $replyIdLower)) {
                return (string) $connections[0]['node'];
            }
        }

        // Stored interactive options → button-{index} / id / title
        $options = $variables['_interactive_options'] ?? [];
        if (is_array($options)) {
            foreach ($options as $index => $option) {
                if (! is_array($option)) {
                    continue;
                }
                $title = mb_strtolower(trim((string) ($option['title'] ?? '')));
                $id = mb_strtolower(trim((string) ($option['id'] ?? '')));

                if (($title !== '' && $this->labelsMatch($title, $replyLower))
                    || ($id !== '' && ($id === $replyLower || $id === $replyIdLower))) {
                    foreach (['button-'.$index, $id, $title] as $handleKey) {
                        if ($handleKey === '') {
                            continue;
                        }
                        $nextId = $this->nextNodeIdFromHandle($node, (string) $handleKey);
                        if ($nextId !== null) {
                            return $nextId;
                        }
                    }
                }
            }
        }

        // Quick replies → reply-{n} / output_{n} / button-{n}
        $quickReplies = $variables['_quick_replies'] ?? [];
        if (is_array($quickReplies)) {
            foreach (array_values($quickReplies) as $index => $reply) {
                $replyTitle = is_string($reply)
                    ? $reply
                    : (string) ($reply['title'] ?? $reply['text'] ?? $reply['label'] ?? '');
                $replyObjId = is_array($reply)
                    ? trim((string) ($reply['id'] ?? $reply['value'] ?? ''))
                    : '';

                $matched = ($replyTitle !== '' && (
                    $this->labelsMatch($replyTitle, $replyBody)
                    || ($replyId !== '' && $this->labelsMatch($replyTitle, $replyId))
                ))
                    || ($replyObjId !== '' && (
                        strcasecmp($replyObjId, trim($replyBody)) === 0
                        || ($replyId !== '' && strcasecmp($replyObjId, $replyId) === 0)
                    ));

                if (! $matched) {
                    continue;
                }

                foreach (['reply-'.$index, 'reply_'.$index, 'output_'.($index + 1), 'button-'.$index] as $handleKey) {
                    $nextId = $this->nextNodeIdFromHandle($node, $handleKey);
                    if ($nextId !== null) {
                        return $nextId;
                    }
                }
            }
        }

        // Builder often wires every QR handle to the same thank-you node.
        // If all reply-* targets are identical, any button tap can continue there.
        $sharedTarget = $this->sharedQuickReplyTarget($node);
        if ($sharedTarget !== null && (trim($replyBody) !== '' || trim($replyId) !== '')) {
            return $sharedTarget;
        }

        return null;
    }

    /**
     * When every quick-reply handle points at the same next node, return that node id.
     *
     * @param  array<string, mixed>  $node
     */
    private function sharedQuickReplyTarget(array $node): ?string
    {
        $targets = [];

        foreach ($node['outputs'] ?? [] as $handle => $output) {
            $handle = (string) $handle;
            if (! str_starts_with($handle, 'reply-') && ! str_starts_with($handle, 'reply_')) {
                continue;
            }

            $connections = is_array($output['connections'] ?? null) ? $output['connections'] : [];
            if ($connections === []) {
                continue;
            }

            $target = trim((string) ($connections[0]['node'] ?? ''));
            if ($target !== '') {
                $targets[] = $target;
            }
        }

        $targets = array_values(array_unique($targets));

        return count($targets) === 1 ? $targets[0] : null;
    }

    /**
     * @param  array<string, mixed>  $node
     * @param  array<string, mixed>  $data
     */
    private function resolveInteractiveHandle(array $node, array $data, string $replyBody, string $replyId): ?string
    {
        $handle = $this->matchInteractiveHandleKey($node, $data, $replyBody, $replyId);

        return $handle !== null ? $this->nextNodeIdFromHandle($node, $handle) : null;
    }

    /**
     * @param  array<string, mixed>  $node
     * @param  array<string, mixed>  $data
     */
    private function matchInteractiveHandleKey(array $node, array $data, string $replyBody, string $replyId): ?string
    {
        $interactiveType = strtolower((string) ($data['interactiveType'] ?? $data['interactive_type'] ?? $data['type'] ?? 'button'));

        if ($interactiveType === 'button' || ($interactiveType === '' && isset($data['buttons']))) {
            foreach (array_values($data['buttons'] ?? []) as $buttonIndex => $button) {
                if (! is_array($button)) {
                    continue;
                }
                $buttonId = (string) ($button['id'] ?? '');
                $buttonTitle = (string) ($button['title'] ?? $button['text'] ?? $button['label'] ?? '');

                $matched = ($replyId !== '' && $buttonId !== '' && strcasecmp($replyId, $buttonId) === 0)
                    || ($buttonTitle !== '' && $this->labelsMatch($buttonTitle, $replyBody))
                    || ($buttonId !== '' && strcasecmp($buttonId, trim($replyBody)) === 0);

                if (! $matched) {
                    continue;
                }

                foreach (['button-'.$buttonIndex, $buttonId, $buttonTitle] as $handleKey) {
                    if ($handleKey === '') {
                        continue;
                    }
                    if ($this->nextNodeIdFromHandle($node, (string) $handleKey) !== null) {
                        return (string) $handleKey;
                    }
                }
            }
        }

        if ($interactiveType === 'list' || isset($data['sections']) || isset($data['list_sections'])) {
            $sections = $data['sections'] ?? $data['list_sections'] ?? [];
            foreach (array_values($sections) as $sectionIndex => $section) {
                if (! is_array($section)) {
                    continue;
                }
                foreach (array_values($section['rows'] ?? $section['items'] ?? []) as $rowIndex => $row) {
                    if (! is_array($row)) {
                        continue;
                    }
                    $rowId = (string) ($row['id'] ?? '');
                    $rowTitle = (string) ($row['title'] ?? $row['text'] ?? $row['label'] ?? '');

                    $matched = ($replyId !== '' && $rowId !== '' && strcasecmp($replyId, $rowId) === 0)
                        || ($rowTitle !== '' && $this->labelsMatch($rowTitle, $replyBody))
                        || ($rowId !== '' && strcasecmp($rowId, trim($replyBody)) === 0);

                    if (! $matched) {
                        continue;
                    }

                    foreach ([
                        'interactive-'.$sectionIndex.'-'.$rowIndex,
                        'interactive-0-'.$rowIndex,
                        $rowId,
                        $rowTitle,
                    ] as $handleKey) {
                        if ($handleKey === '') {
                            continue;
                        }
                        if ($this->nextNodeIdFromHandle($node, (string) $handleKey) !== null) {
                            return (string) $handleKey;
                        }
                    }
                }
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $node
     * @param  array<string, mixed>  $data
     */
    private function resolveCarouselHandle(array $node, array $data, string $replyBody): ?string
    {
        $handle = $this->matchCarouselHandleKey($node, $data, $replyBody);

        return $handle !== null ? $this->nextNodeIdFromHandle($node, $handle) : null;
    }

    /**
     * @param  array<string, mixed>  $node
     * @param  array<string, mixed>  $data
     */
    private function matchCarouselHandleKey(array $node, array $data, string $replyBody): ?string
    {
        foreach (array_values($data['templateCards'] ?? $data['cards'] ?? []) as $cardIndex => $card) {
            if (! is_array($card)) {
                continue;
            }
            foreach (array_values($card['buttons'] ?? []) as $buttonIndex => $button) {
                if (! is_array($button)) {
                    continue;
                }
                $buttonText = (string) ($button['text'] ?? $button['title'] ?? '');
                if ($buttonText === '' || ! $this->labelsMatch($buttonText, $replyBody)) {
                    continue;
                }
                $handle = 'carousel-'.$cardIndex.'-'.$buttonIndex;
                if ($this->nextNodeIdFromHandle($node, $handle) !== null) {
                    return $handle;
                }
            }
        }

        return null;
    }

    private function labelsMatch(string $a, string $b): bool
    {
        $a = trim($a);
        $b = trim($b);
        if ($a === '' || $b === '') {
            return false;
        }
        if (strcasecmp($a, $b) === 0) {
            return true;
        }

        return $this->normalizeLabel($a) === $this->normalizeLabel($b);
    }

    private function normalizeLabel(string $text): string
    {
        $text = mb_strtolower($text);
        $text = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $text) ?? $text;
        $text = preg_replace('/\s+/u', ' ', $text) ?? $text;

        return trim($text);
    }

    /**
     * Find the best trigger match inside a flow.
     *
     * @param  array<string, array<string, mixed>>  $nodeMap
     * @return array{node_id: string, keyword: string, exact: bool}|null
     */
    private function findTriggeredMatch(array $nodeMap, string $messageLower, bool $exactOnly = false): ?array
    {
        $best = null;

        foreach ($nodeMap as $nodeId => $node) {
            $nodeType = (string) ($node['class'] ?? $node['type'] ?? 'unknown');

            // Entry triggers live on welcome (and legacy textMessage) only.
            if (! in_array($nodeType, ['welcomeMessage', 'textMessage'], true)) {
                continue;
            }

            $data = is_array($node['data'] ?? null) ? $node['data'] : [];
            $triggerKeyword = $this->resolveNodeTriggerKeywords($data);

            if ($triggerKeyword === '') {
                continue;
            }

            // Prefer dedicated triggerKeyword/keywords over text-field fallback.
            $hasDedicatedKeyword = trim((string) ($data['triggerKeyword'] ?? $data['keywords'] ?? '')) !== '';

            $keywords = array_filter(
                array_map(fn (string $kw): string => mb_strtolower(trim($kw)), explode(',', $triggerKeyword)),
            );

            foreach ($keywords as $keyword) {
                if ($keyword === '') {
                    continue;
                }

                $exact = $messageLower === $keyword;
                if ($exactOnly && ! $exact) {
                    continue;
                }
                if (! $exact && ! $this->messageMatchesKeyword($messageLower, $keyword)) {
                    continue;
                }

                $candidate = [
                    'node_id' => (string) $nodeId,
                    'keyword' => $keyword,
                    'exact' => $exact,
                    'dedicated' => $hasDedicatedKeyword,
                ];

                if ($best === null || $this->compareTriggerCandidates($candidate, $best) > 0) {
                    $best = $candidate;
                }
            }
        }

        return $best;
    }

    /**
     * Resolve trigger keywords for a welcome (or legacy textMessage) node.
     * Prefer dedicated fields; fall back to `text` only when it looks like a keyword list (legacy).
     *
     * @param  array<string, mixed>  $data
     */
    private function resolveNodeTriggerKeywords(array $data): string
    {
        foreach (['triggerKeyword', 'keywords'] as $key) {
            $value = trim((string) ($data[$key] ?? ''));
            if ($value !== '') {
                return $value;
            }
        }

        // Legacy Drawflow often stored the keyword in `text` when triggerKeyword was empty.
        // Do not treat long welcome copy as a keyword.
        $text = trim((string) ($data['text'] ?? ''));
        if ($text === '') {
            return '';
        }

        if (mb_strlen($text) > 80 || str_contains($text, "\n")) {
            return '';
        }

        // Welcome body fields present → `text` is message copy, not a keyword.
        if (trim((string) ($data['welcomeMessage'] ?? '')) !== '' || trim((string) ($data['message'] ?? '')) !== '') {
            return '';
        }

        return $text;
    }

    /**
     * @deprecated Use findTriggeredMatch(); kept for unit tests / reflection.
     *
     * @param  array<string, array<string, mixed>>  $nodeMap
     */
    private function findTriggeredNode(array $nodeMap, string $messageLower): ?string
    {
        $match = $this->findTriggeredMatch($nodeMap, $messageLower, exactOnly: false);

        return $match['node_id'] ?? null;
    }

    private function messageMatchesKeyword(string $messageLower, string $keywordLower): bool
    {
        $messageLower = trim($messageLower);
        $keywordLower = trim($keywordLower);

        if ($messageLower === '' || $keywordLower === '') {
            return false;
        }

        if ($messageLower === $keywordLower) {
            return true;
        }

        // Whole-word / punctuated match (legacy parity): "hi!" / "hi there" for keyword "hi"
        $pattern = '/(?:^|[^\p{L}\p{N}])'.preg_quote($keywordLower, '/').'(?:[^\p{L}\p{N}]|$)/ui';

        return (bool) preg_match($pattern, $messageLower);
    }

    /**
     * Route an interactive tap using the outbound message it replied to (context_message_id).
     * Requires chatbot_flow_id + chatbot_node_id on that outbound metadata (strict guard).
     */
    private function tryContextNodeReply(
        Conversation $conversation,
        Message $inboundMessage,
        string $body,
    ): TriggerFireResult {
        $contextMessageId = $this->resolveInboundContextMessageId($inboundMessage);
        if ($contextMessageId === null) {
            return TriggerFireResult::NoMatch;
        }

        $outbound = $this->findOutboundMessageByContext($conversation, $contextMessageId);
        if ($outbound === null) {
            return TriggerFireResult::NoMatch;
        }

        return $this->routeInteractiveReplyViaOutbound(
            $conversation,
            $inboundMessage,
            $body,
            $outbound,
            'context',
        );
    }

    /**
     * Fallback when ContextMessageId is missing (common for list_reply on some BSPs):
     * scan recent chatbot-tagged interactive/template outbounds and route if this reply
     * matches an option on that node.
     */
    private function tryRecentChatbotOptionReply(
        Conversation $conversation,
        Message $inboundMessage,
        string $body,
    ): TriggerFireResult {
        $replyId = (string) (($inboundMessage->metadata['interactive_reply_id'] ?? null)
            ?: ($inboundMessage->metadata['reply_id'] ?? ''));

        // Interactive only - do not scan Template outbounds here.
        // Inbox/Campaign template taps must reach tryTemplateEntryFromInbound instead of
        // being stolen by an older chatbot-tagged template with similar button titles.
        $outbounds = Message::query()
            ->where('conversation_id', $conversation->id)
            ->where('direction', MessageDirection::Outbound)
            ->where('message_type', MessageType::Interactive)
            ->where('created_at', '>=', now()->subDays(7))
            ->orderByDesc('id')
            ->limit(20)
            ->get();

        foreach ($outbounds as $outbound) {
            $metadata = is_array($outbound->metadata) ? $outbound->metadata : [];
            if (! filled($metadata['chatbot_flow_id'] ?? null) || trim((string) ($metadata['chatbot_node_id'] ?? '')) === '') {
                continue;
            }

            $resolved = $this->resolveOutboundOptionNode($outbound);
            if ($resolved === null) {
                continue;
            }

            ['flow' => $flow, 'node' => $node, 'node_map' => $nodeMap] = $resolved;

            // Only accept if this reply actually matches an option/handle on that node.
            if (! $this->replyMatchesOptionNode($node, $body, $replyId)) {
                continue;
            }

            Log::info('Chatbot recent-outbound option reply matched', [
                'conversation_id' => $conversation->id,
                'flow_id' => $flow->id,
                'node_id' => (string) ($node['id'] ?? ''),
                'outbound_message_id' => $outbound->id,
                'reply' => $body,
            ]);

            return $this->bindAndProcessOptionReply(
                $conversation,
                $inboundMessage,
                $body,
                $flow,
                $node,
                'recent',
            );
        }

        return TriggerFireResult::NoMatch;
    }

    /**
     * @return array{flow: ChatbotFlow, node: array<string, mixed>, node_map: array<string, array<string, mixed>>}|null
     */
    private function resolveOutboundOptionNode(Message $outbound): ?array
    {
        $metadata = is_array($outbound->metadata) ? $outbound->metadata : [];
        $flowId = $metadata['chatbot_flow_id'] ?? null;
        $nodeId = trim((string) ($metadata['chatbot_node_id'] ?? ''));

        if (! filled($flowId) || $nodeId === '') {
            return null;
        }

        $flow = ChatbotFlow::query()->find((int) $flowId);
        if ($flow === null || ! $flow->isActive() || ! $flow->hasFlowData()) {
            return null;
        }

        $nodeMap = $this->normalizer->normalize($flow);
        $node = $nodeMap[$nodeId] ?? null;
        if ($node === null || ! OptionNodeWaitHydrator::supports($node)) {
            return null;
        }

        return [
            'flow' => $flow,
            'node' => $node,
            'node_map' => $nodeMap,
        ];
    }

    /**
     * @param  array<string, mixed>  $node
     */
    private function replyMatchesOptionNode(array $node, string $replyBody, string $replyId): bool
    {
        $data = is_array($node['data'] ?? null) ? $node['data'] : [];
        if ($this->matchInteractiveHandleKey($node, $data, $replyBody, $replyId) !== null) {
            return true;
        }

        $variables = [
            '_interactive_options' => $this->previewInteractiveOptions($data),
            '_quick_replies' => TemplateMessageWaitHydrator::resolveQuickReplies($data),
        ];

        return $this->resolveMatchedReplyHandle($node, $replyBody, $variables, $replyId) !== null
            || $this->resolveNextNodeFromReply($node, $replyBody, $variables, $replyId) !== null;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<int, array{id: string, title: string}>
     */
    private function previewInteractiveOptions(array $data): array
    {
        $interactiveType = strtolower((string) ($data['interactiveType'] ?? $data['interactive_type'] ?? $data['type'] ?? 'button'));
        $options = [];

        if ($interactiveType === 'list' || isset($data['sections']) || isset($data['list_sections']) || isset($data['listItems'])) {
            foreach ($data['sections'] ?? $data['list_sections'] ?? $data['listItems'] ?? [] as $section) {
                if (! is_array($section)) {
                    continue;
                }
                foreach (array_values($section['rows'] ?? $section['items'] ?? []) as $index => $row) {
                    if (! is_array($row)) {
                        continue;
                    }
                    $options[] = [
                        'id' => (string) ($row['id'] ?? "list_{$index}"),
                        'title' => (string) ($row['title'] ?? $row['text'] ?? $row['label'] ?? ''),
                    ];
                }
            }

            if ($options !== []) {
                return $options;
            }
        }

        foreach (array_values($data['buttons'] ?? $data['options'] ?? []) as $index => $button) {
            if (is_string($button)) {
                $options[] = ['id' => "btn_{$index}", 'title' => $button];

                continue;
            }
            if (! is_array($button)) {
                continue;
            }
            $options[] = [
                'id' => (string) ($button['id'] ?? "btn_{$index}"),
                'title' => (string) ($button['title'] ?? $button['text'] ?? $button['label'] ?? ''),
            ];
        }

        return $options;
    }

    private function routeInteractiveReplyViaOutbound(
        Conversation $conversation,
        Message $inboundMessage,
        string $body,
        Message $outbound,
        string $source,
    ): TriggerFireResult {
        $resolved = $this->resolveOutboundOptionNode($outbound);
        if ($resolved === null) {
            return TriggerFireResult::NoMatch;
        }

        ['flow' => $flow, 'node' => $node, 'node_map' => $nodeMap] = $resolved;

        $replyId = (string) (($inboundMessage->metadata['interactive_reply_id'] ?? null)
            ?: ($inboundMessage->metadata['reply_id'] ?? ''));

        // Context hits should still verify the tap belongs to this node when possible.
        if ($replyId !== '' || trim($body) !== '') {
            if (! $this->replyMatchesOptionNode($node, $body, $replyId)) {
                return TriggerFireResult::NoMatch;
            }
        }

        Log::info('Chatbot context-node reply matched', [
            'conversation_id' => $conversation->id,
            'flow_id' => $flow->id,
            'node_id' => (string) ($node['id'] ?? ''),
            'outbound_message_id' => $outbound->id,
            'source' => $source,
            'reply' => $body,
        ]);

        return $this->bindAndProcessOptionReply(
            $conversation,
            $inboundMessage,
            $body,
            $flow,
            $node,
            $source,
        );
    }

    /**
     * @param  array<string, mixed>  $node
     */
    private function bindAndProcessOptionReply(
        Conversation $conversation,
        Message $inboundMessage,
        string $body,
        ChatbotFlow $flow,
        array $node,
        string $source,
    ): TriggerFireResult {
        $nodeId = (string) ($node['id'] ?? '');
        $state = $this->findLiveStateForFlow($conversation, (int) $flow->id);

        if ($state === null) {
            $this->resetConversationStates($conversation);

            $state = ChatbotFlowState::query()->create([
                'conversation_id' => $conversation->id,
                'chatbot_flow_id' => $flow->id,
                'current_node_id' => $nodeId,
                'variables' => $this->variableResolver->withConversationContext([
                    '_flow_name' => $flow->name,
                    '_start_node' => $nodeId,
                    '_context_node_reply' => true,
                    '_context_node_source' => $source,
                    '_last_reply' => $body,
                    'user_response' => $body,
                    'message_text' => $body,
                ], $conversation),
                'status' => ChatbotFlowStateStatus::Waiting,
                'expires_at' => now()->addMinutes((int) config('chatbot.state_ttl_minutes', 2)),
            ]);
        }

        OptionNodeWaitHydrator::hydrate($state, $node);
        $state->refresh();
        $this->refreshExpiry($state);

        return $this->processReply($conversation, $inboundMessage, $state, $body);
    }

    private function findLiveStateForFlow(Conversation $conversation, int $flowId): ?ChatbotFlowState
    {
        return ChatbotFlowState::query()
            ->forConversation($conversation->id)
            ->where('chatbot_flow_id', $flowId)
            ->whereIn('status', [
                ChatbotFlowStateStatus::Active->value,
                ChatbotFlowStateStatus::Waiting->value,
                ChatbotFlowStateStatus::Delayed->value,
            ])
            ->where('expires_at', '>', now())
            ->orderByDesc('id')
            ->first();
    }

    private function findOutboundMessageByContext(Conversation $conversation, string $contextMessageId): ?Message
    {
        return $this->findOutboundTemplateMessage($conversation, $contextMessageId);
    }

    /**
     * Start a chatbot from a quick-reply on a template that was already sent outside the flow.
     */
    private function tryTemplateEntryFromInbound(
        Conversation $conversation,
        Message $inboundMessage,
        string $body,
    ): TriggerFireResult {
        if (! $this->inboundLooksLikeInteractiveReply($inboundMessage)) {
            return TriggerFireResult::NoMatch;
        }

        $contextMessageId = $this->resolveInboundContextMessageId($inboundMessage);
        $outboundCandidates = [];

        if ($contextMessageId !== null) {
            $byContext = $this->findOutboundTemplateMessage($conversation, $contextMessageId);
            if ($byContext !== null) {
                $outboundCandidates[] = $byContext;
            }
        }

        // Inbox/Campaign button replies sometimes omit ContextMessageId.
        // Fall back to recent outbound templates in this conversation.
        if ($outboundCandidates === []) {
            $outboundCandidates = Message::query()
                ->where('conversation_id', $conversation->id)
                ->where('direction', MessageDirection::Outbound)
                ->where('message_type', MessageType::Template)
                ->where('created_at', '>=', now()->subDays(7))
                ->orderByDesc('id')
                ->limit(8)
                ->get()
                ->all();
        }

        foreach ($outboundCandidates as $outbound) {
            $metadata = is_array($outbound->metadata) ? $outbound->metadata : [];
            $templateCode = trim((string) ($metadata['template_code'] ?? ''));
            $templateIdRaw = $metadata['template_id'] ?? $outbound->template_id ?? null;
            $templateId = filled($templateIdRaw) && is_numeric($templateIdRaw) ? (int) $templateIdRaw : null;

            if ($templateCode === '' && $templateId === null) {
                continue;
            }

            $match = $this->findBestTemplateEntryMatch($conversation, $templateCode, $templateId);
            if ($match === null) {
                continue;
            }

            /** @var ChatbotFlow $flow */
            $flow = $match['flow'];
            /** @var array<string, array<string, mixed>> $nodeMap */
            $nodeMap = $match['node_map'];
            $nodeId = (string) $match['node_id'];
            $node = $nodeMap[$nodeId] ?? null;

            if ($node === null || ! TemplateMessageWaitHydrator::isWaitable($node)) {
                continue;
            }

            Log::info('Chatbot template-entry matched', [
                'conversation_id' => $conversation->id,
                'flow_id' => $flow->id,
                'node_id' => $nodeId,
                'template_code' => $templateCode,
                'template_id' => $templateId,
                'context_message_id' => $contextMessageId,
                'outbound_message_id' => $outbound->id,
                'used_context' => $contextMessageId !== null,
            ]);

            $this->resetConversationStates($conversation);

            try {
                $state = ChatbotFlowState::query()->create([
                    'conversation_id' => $conversation->id,
                    'chatbot_flow_id' => $flow->id,
                    'current_node_id' => $nodeId,
                    'variables' => $this->variableResolver->withConversationContext([
                        '_flow_name' => $flow->name,
                        '_start_node' => $nodeId,
                        '_template_entry' => true,
                        '_last_reply' => $body,
                        'user_response' => $body,
                        'message_text' => $body,
                    ], $conversation),
                    'status' => ChatbotFlowStateStatus::Active,
                    'expires_at' => now()->addMinutes((int) config('chatbot.state_ttl_minutes', 2)),
                ]);

                TemplateMessageWaitHydrator::hydrateWaitingState($state, $node);
                $state->refresh();

                return $this->processReply($conversation, $inboundMessage, $state, $body);
            } catch (\Throwable $e) {
                Log::error('Chatbot template-entry start error', [
                    'flow_id' => $flow->id,
                    'node_id' => $nodeId,
                    'error' => $e->getMessage(),
                ]);

                return TriggerFireResult::SendFailed;
            }
        }

        Log::info('Chatbot template-entry no match', [
            'conversation_id' => $conversation->id,
            'context_message_id' => $contextMessageId,
            'outbound_candidates' => count($outboundCandidates),
            'reply' => $body,
        ]);

        return TriggerFireResult::NoMatch;
    }

    private function inboundLooksLikeInteractiveReply(Message $inboundMessage): bool
    {
        if ($inboundMessage->message_type === MessageType::Interactive) {
            return true;
        }

        $metadata = is_array($inboundMessage->metadata) ? $inboundMessage->metadata : [];

        return filled($metadata['interactive_reply_id'] ?? null)
            || filled($metadata['reply_id'] ?? null)
            || filled($metadata['interactive_reply_type'] ?? null);
    }

    private function resolveInboundContextMessageId(Message $inboundMessage): ?string
    {
        $metadata = is_array($inboundMessage->metadata) ? $inboundMessage->metadata : [];

        foreach ([
            $metadata['context_message_id'] ?? null,
            $metadata['contextMessageId'] ?? null,
            $metadata['ContextMessageId'] ?? null,
        ] as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '') {
                return trim($candidate);
            }
        }

        return null;
    }

    private function findOutboundTemplateMessage(Conversation $conversation, string $contextMessageId): ?Message
    {
        $byExternal = Message::query()
            ->where('conversation_id', $conversation->id)
            ->where('direction', MessageDirection::Outbound)
            ->where('external_message_id', $contextMessageId)
            ->orderByDesc('id')
            ->first();

        if ($byExternal !== null) {
            return $byExternal;
        }

        if (ctype_digit($contextMessageId)) {
            $byLocal = Message::query()
                ->where('conversation_id', $conversation->id)
                ->where('direction', MessageDirection::Outbound)
                ->where('id', (int) $contextMessageId)
                ->first();

            if ($byLocal !== null) {
                return $byLocal;
            }
        }

        return null;
    }

    /**
     * @return array{flow: ChatbotFlow, node_map: array<string, array<string, mixed>>, node_id: string}|null
     */
    private function findBestTemplateEntryMatch(
        Conversation $conversation,
        string $templateCode,
        ?int $templateId,
    ): ?array {
        return $this->findBestTemplateNodeMatch(
            $conversation,
            $templateCode,
            $templateId,
            requireWaitable: true,
            requireLinearNext: false,
        );
    }

    /**
     * No-button template nodes with a Next Node wire - used after outbound send.
     *
     * @return array{flow: ChatbotFlow, node_map: array<string, array<string, mixed>>, node_id: string}|null
     */
    private function findBestOutboundTemplateContinueMatch(
        Conversation $conversation,
        string $templateCode,
        ?int $templateId,
    ): ?array {
        return $this->findBestTemplateNodeMatch(
            $conversation,
            $templateCode,
            $templateId,
            requireWaitable: false,
            requireLinearNext: true,
        );
    }

    /**
     * @return array{flow: ChatbotFlow, node_map: array<string, array<string, mixed>>, node_id: string}|null
     */
    private function findBestTemplateNodeMatch(
        Conversation $conversation,
        string $templateCode,
        ?int $templateId,
        bool $requireWaitable,
        bool $requireLinearNext,
    ): ?array {
        $lineId = (int) ($conversation->whatsapp_line_id ?? 0);
        $best = null;

        $flows = ChatbotFlow::query()
            ->active()
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->get();

        foreach ($flows as $flow) {
            if (! $flow->hasFlowData()) {
                continue;
            }

            $lineRank = $this->flowLineRank($flow, $lineId);
            if ($lineRank === 0) {
                continue;
            }

            $nodeMap = $this->normalizer->normalize($flow, bypassCache: true);

            foreach ($nodeMap as $nodeId => $node) {
                $nodeType = (string) ($node['class'] ?? $node['type'] ?? '');
                if ($nodeType !== 'templateMessage') {
                    continue;
                }

                $data = is_array($node['data'] ?? null) ? $node['data'] : [];
                if (! TemplateMessageWaitHydrator::matchesOutboundTemplate($data, $templateCode, $templateId)) {
                    continue;
                }

                $waitable = TemplateMessageWaitHydrator::isWaitable($node);
                if ($requireWaitable && ! $waitable) {
                    continue;
                }
                if (! $requireWaitable && $waitable) {
                    continue;
                }

                if ($requireLinearNext && $this->defaultNextNodeId($node) === null) {
                    continue;
                }

                $candidate = [
                    'flow' => $flow,
                    'node_map' => $nodeMap,
                    'node_id' => (string) $nodeId,
                    'line_rank' => $lineRank,
                    // Dummy fields so compareFlowTriggerCandidates can reuse line/recency scoring.
                    'keyword' => $templateCode !== '' ? $templateCode : (string) $templateId,
                    'exact' => true,
                ];

                if ($best === null || $this->compareFlowTriggerCandidates($candidate, $best) > 0) {
                    $best = $candidate;
                }
            }
        }

        if ($best === null) {
            return null;
        }

        return [
            'flow' => $best['flow'],
            'node_map' => $best['node_map'],
            'node_id' => $best['node_id'],
        ];
    }

    /**
     * Scan active flows and start the best keyword match.
     * Legacy is account-wide (no line hard-filter); line-specific bots still win ties.
     */
    private function matchAndTriggerFlow(
        Conversation $conversation,
        Message $inboundMessage,
        string $body,
        bool $exactOnly = false,
    ): TriggerFireResult {
        $messageLower = mb_strtolower(trim($body));
        $lineId = (int) ($conversation->whatsapp_line_id ?? 0);

        // Account-wide like legacy - do not hard-filter by line (that made bots "dead").
        // Line-assigned bots still preferred via compareFlowTriggerCandidates.
        $flows = ChatbotFlow::query()
            ->active()
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->get();

        $best = null;
        $scannedKeywords = [];

        foreach ($flows as $flow) {
            if (! $flow->hasFlowData()) {
                continue;
            }

            // Legacy triggerWithCustomText reads exported_data live (no cache).
            // Bypass node-map cache so Save Flow triggers are visible immediately.
            $nodeMap = $this->normalizer->normalize($flow, bypassCache: true);
            $match = $this->findTriggeredMatch($nodeMap, $messageLower, $exactOnly);

            foreach ($nodeMap as $node) {
                $nodeType = (string) ($node['class'] ?? 'unknown');
                if (! in_array($nodeType, ['welcomeMessage', 'textMessage'], true)) {
                    continue;
                }
                $kw = $this->resolveNodeTriggerKeywords(is_array($node['data'] ?? null) ? $node['data'] : []);
                if ($kw !== '') {
                    $scannedKeywords[] = [
                        'flow_id' => $flow->id,
                        'flow_name' => $flow->name,
                        'keywords' => $kw,
                        'status' => $flow->status->value ?? (string) $flow->status,
                    ];
                }
            }

            if ($match === null) {
                continue;
            }

            $lineRank = $this->flowLineRank($flow, $lineId);

            // Bound to a different WhatsApp line - skip (user picks line on Save).
            if ($lineRank === 0) {
                continue;
            }

            $candidate = [
                'flow' => $flow,
                'node_map' => $nodeMap,
                'node_id' => $match['node_id'],
                'keyword' => $match['keyword'],
                'exact' => $match['exact'],
                'line_rank' => $lineRank,
            ];

            if ($best === null || $this->compareFlowTriggerCandidates($candidate, $best) > 0) {
                $best = $candidate;
            }
        }

        if ($best === null) {
            Log::info('Chatbot keyword trigger no match', [
                'conversation_id' => $conversation->id,
                'line_id' => $lineId,
                'message' => $messageLower,
                'active_flows_scanned' => $flows->count(),
                'registered_keywords' => $scannedKeywords,
            ]);

            return TriggerFireResult::NoMatch;
        }

        Log::info('Chatbot keyword trigger matched', [
            'conversation_id' => $conversation->id,
            'line_id' => $lineId,
            'flow_id' => $best['flow']->id,
            'flow_name' => $best['flow']->name,
            'flow_line_id' => $best['flow']->whatsapp_line_id,
            'line_rank' => $best['line_rank'],
            'node_id' => $best['node_id'],
            'keyword' => $best['keyword'],
            'exact' => $best['exact'],
            'exact_only' => $exactOnly,
            'message' => $messageLower,
        ]);

        // Legacy resetConversationForStart - clear other bots mid-flight.
        $this->resetConversationStates($conversation);

        $result = $this->startFlow(
            $best['flow'],
            $best['node_map'],
            $conversation,
            $best['node_id'],
            $body,
        );

        // Offline hours reply was sent → still allow AI Assistant on the same turn
        // when configured. Customers without AI simply keep the offline message.
        if ($result === TriggerFireResult::Fired && $this->startNodeSendsOfflineHours($best)) {
            Log::info('Chatbot offline-hours fired; allowing AI on same turn', [
                'conversation_id' => $conversation->id,
                'flow_id' => $best['flow']->id,
                'node_id' => $best['node_id'],
                'keyword' => $best['keyword'],
            ]);

            return TriggerFireResult::FiredAllowAi;
        }

        return $result;
    }

    /**
     * @param  array{flow: ChatbotFlow, node_map: array<string, array<string, mixed>>, node_id: string}  $best
     */
    private function startNodeSendsOfflineHours(array $best): bool
    {
        $node = $best['node_map'][$best['node_id']] ?? null;
        if (! is_array($node)) {
            return false;
        }

        $data = is_array($node['data'] ?? null) ? $node['data'] : [];

        return OfflineHoursEvaluator::shouldSendOfflineMessage($data);
    }

    /**
     * @param  array{keyword: string, exact: bool, dedicated?: bool}  $a
     * @param  array{keyword: string, exact: bool, dedicated?: bool}  $b
     */
    private function compareTriggerCandidates(array $a, array $b): int
    {
        if ($a['exact'] !== $b['exact']) {
            return $a['exact'] ? 1 : -1;
        }

        $aDedicated = (bool) ($a['dedicated'] ?? true);
        $bDedicated = (bool) ($b['dedicated'] ?? true);
        if ($aDedicated !== $bDedicated) {
            return $aDedicated ? 1 : -1;
        }

        $lenCmp = mb_strlen($a['keyword']) <=> mb_strlen($b['keyword']);
        if ($lenCmp !== 0) {
            return $lenCmp;
        }

        return 0;
    }

    /**
     * 2 = this conversation's line, 1 = account-wide (null), 0 = other line.
     */
    private function flowLineRank(ChatbotFlow $flow, int $lineId): int
    {
        if ($flow->whatsapp_line_id === null) {
            return 1;
        }

        if ($lineId > 0 && (int) $flow->whatsapp_line_id === $lineId) {
            return 2;
        }

        return 0;
    }

    /**
     * @param  array{flow: ChatbotFlow, keyword: string, exact: bool, line_rank: int}  $a
     * @param  array{flow: ChatbotFlow, keyword: string, exact: bool, line_rank: int}  $b
     */
    private function compareFlowTriggerCandidates(array $a, array $b): int
    {
        $keywordCmp = $this->compareTriggerCandidates($a, $b);
        if ($keywordCmp !== 0) {
            return $keywordCmp;
        }

        if ($a['line_rank'] !== $b['line_rank']) {
            return $a['line_rank'] <=> $b['line_rank'];
        }

        // Legacy: most recently updated bot wins.
        $aUpdated = optional($a['flow']->updated_at)->getTimestamp() ?? 0;
        $bUpdated = optional($b['flow']->updated_at)->getTimestamp() ?? 0;
        if ($aUpdated !== $bUpdated) {
            return $aUpdated <=> $bUpdated;
        }

        return $a['flow']->id <=> $b['flow']->id;
    }

    /**
     * Start a new flow execution from a triggered node.
     *
     * @param  array<string, array<string, mixed>>  $nodeMap
     */
    private function startFlow(
        ChatbotFlow $flow,
        array $nodeMap,
        Conversation $conversation,
        string $startNodeId,
        string $body = '',
    ): TriggerFireResult {
        try {
            // Create conversation state
            $state = ChatbotFlowState::query()->create([
                'conversation_id' => $conversation->id,
                'chatbot_flow_id' => $flow->id,
                'current_node_id' => $startNodeId,
                'variables' => $this->variableResolver->withConversationContext([
                    '_flow_name' => $flow->name,
                    '_start_node' => $startNodeId,
                    '_last_reply' => $body,
                    'user_response' => $body,
                    'message_text' => $body,
                ], $conversation),
                'status' => ChatbotFlowStateStatus::Active,
                'expires_at' => now()->addMinutes((int) config('chatbot.state_ttl_minutes', 2)),
            ]);

            $this->processedNodeIds = [];

            $result = $this->executeFlowFromNode($flow, $nodeMap, $conversation, $state);

            if ($result === TriggerFireResult::Fired) {
                $this->markConversationRead($conversation);
            }

            return $result;
        } catch (\Throwable $e) {
            Log::error('Chatbot flow start error', [
                'flow_id' => $flow->id,
                'start_node' => $startNodeId,
                'error' => $e->getMessage(),
            ]);

            return TriggerFireResult::SendFailed;
        }
    }

    // ─── Private: Flow Execution ─────────────────────────────────────

    /**
     * Execute flow nodes sequentially starting from the state's current node.
     * Processes nodes in a loop until execution halts (wait, delay, complete, error).
     *
     * @param  array<string, array<string, mixed>>  $nodeMap
     */
    private function executeFlowFromNode(
        ChatbotFlow $flow,
        array $nodeMap,
        Conversation $conversation,
        ChatbotFlowState $state,
    ): TriggerFireResult {
        $iterations = 0;
        $anyMessageSent = false;
        $nodeVisitCounts = [];

        while ($iterations < self::MAX_ITERATIONS) {
            $iterations++;
            $currentNodeId = $state->current_node_id;

            // Loop safety: Allow controlled loop-backs (up to 5 visits per node per run)
            $nodeVisitCounts[$currentNodeId] = ($nodeVisitCounts[$currentNodeId] ?? 0) + 1;

            if ($nodeVisitCounts[$currentNodeId] > 5) {
                $this->logDebug("Loop limit exceeded at node: {$currentNodeId}");

                break;
            }

            $node = $nodeMap[$currentNodeId] ?? null;

            if ($node === null) {
                $this->logDebug("Node not found: {$currentNodeId}");

                break;
            }

            // Process the node
            $result = $this->nodeProcessor->process($node, $nodeMap, $conversation, $state);

            $this->logDebug("Node {$currentNodeId} (".($node['class'] ?? '?').") → {$result->value}");

            // Track if any message was sent
            if (! $result->haltsExecution() || $result === NodeProcessResult::WaitForResponse) {
                $anyMessageSent = true;
            }

            // Handle result
            if ($result->haltsExecution()) {
                if ($result === NodeProcessResult::WaitForResponse) {
                    // State is already updated by WaitForResponse processor
                    $this->refreshExpiry($state);

                    return TriggerFireResult::Fired;
                }

                if ($result === NodeProcessResult::Delayed) {
                    // Keep mid-delay ownership alive so AI cannot steal the turn.
                    $this->refreshExpiry($state);

                    return TriggerFireResult::Fired;
                }

                // Completed, or a real error on a normal flow.
                // Demo flows skip the broken node and keep going.
                if ($result === NodeProcessResult::Error && $this->isDemoFlow($flow)) {
                    Log::warning('Demo chatbot skipped a failed node', [
                        'flow_id' => $flow->id,
                        'node_id' => $currentNodeId,
                    ]);

                    $nextId = $this->defaultNextNodeId($node);
                    if ($nextId !== null && isset($nodeMap[$nextId])) {
                        $state->forceFill([
                            'current_node_id' => $nextId,
                            'status' => ChatbotFlowStateStatus::Active,
                        ])->save();

                        continue;
                    }

                    break;
                }

                $this->completeState($state);

                return TriggerFireResult::Fired;
            }

            // Continue → refresh the state to get updated current_node_id
            $state->refresh();

            if ($state->status->isTerminal()) {
                break;
            }

            // If the processor advanced the state to a different node, remove
            // that node from processedNodeIds so it can be processed (prevents
            // false cycle detection when sequential processors advance state).
            if ($state->current_node_id !== $currentNodeId) {
                unset($this->processedNodeIds[$state->current_node_id]);
            } elseif ($state->current_node_id === $currentNodeId) {
                // Node didn't advance and result was Continue → stuck
                $this->logDebug("State stuck at node: {$currentNodeId}");

                break;
            }

            $this->refreshExpiry($state);
        }

        // If we exhausted iterations or hit a cycle, complete the state.
        // Keyword/resume already entered this flow - treat as Fired even when
        // only conditions/delays ran (legacy marks inbound Read → AI locked out).
        if (! $anyMessageSent && $this->isDemoFlow($flow)) {
            $this->sendDemoFallback($conversation);
            $anyMessageSent = true;
        }

        $this->completeState($state);

        return TriggerFireResult::Fired;
    }

    // ─── Private: Helpers ────────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $node
     */
    private function defaultNextNodeId(array $node): ?string
    {
        // Legacy getDefaultContinueNodeIds - only default/output_1, never branch handles.
        foreach (['default', 'output_1', 'output_2'] as $handle) {
            $nextId = $this->nextNodeIdFromHandle($node, $handle);

            if ($nextId !== null) {
                return $nextId;
            }
        }

        foreach ($node['outputs'] ?? [] as $handle => $output) {
            $handle = strtolower(trim((string) $handle));
            if (
                $handle === ''
                || str_starts_with($handle, 'reply-')
                || str_starts_with($handle, 'reply_')
                || str_starts_with($handle, 'button-')
                || str_starts_with($handle, 'interactive-')
                || str_starts_with($handle, 'carousel-')
                || in_array($handle, ['unread', 'undelivered', 'delivered', 'open', 'closed', 'yes', 'no'], true)
            ) {
                continue;
            }

            $connections = is_array($output['connections'] ?? null) ? $output['connections'] : [];
            $target = trim((string) ($connections[0]['node'] ?? ''));
            if ($target !== '') {
                return $target;
            }
        }

        return null;
    }

    /**
     * True when the current wait is a WhatsApp Flow interactive / flow-template node.
     *
     * @param  array<string, mixed>  $node
     * @param  array<string, mixed>  $variables
     */
    private function isWhatsappFlowWaitNode(array $node, array $variables): bool
    {
        $nodeClass = (string) ($node['class'] ?? $node['type'] ?? '');
        if ($nodeClass === 'whatsappFlowTemplate') {
            return true;
        }

        $data = is_array($node['data'] ?? null) ? $node['data'] : [];
        $interactiveType = strtolower((string) ($data['interactiveType'] ?? $data['interactive_type'] ?? $data['type'] ?? ''));
        if ($nodeClass === 'interactiveMessage' && $interactiveType === 'flow') {
            return true;
        }

        return filled($variables['_whatsapp_flow_id'] ?? null)
            || filled($variables['_whatsapp_flow_token'] ?? null)
            || filled($variables['_whatsapp_flow_template_id'] ?? null);
    }

    /**
     * Resolve next node after a WhatsApp Flow submit.
     * Builders often wire "Next Node" (default) or legacy "Delivered".
     *
     * @param  array<string, mixed>  $node
     */
    private function nextNodeAfterWhatsappFlow(array $node): ?string
    {
        foreach (['default', 'output_1', 'output_2', 'delivered'] as $handle) {
            $nextId = $this->nextNodeIdFromHandle($node, $handle);
            if ($nextId !== null) {
                return $nextId;
            }
        }

        $candidates = [];
        foreach (($node['outputs'] ?? []) as $handle => $output) {
            $handleKey = strtolower(trim((string) $handle));
            if (in_array($handleKey, ['unread', 'undelivered', 'failed'], true)) {
                continue;
            }

            if (! is_array($output)) {
                continue;
            }

            $connections = $output['connections'] ?? [];
            if (isset($connections[0]['node']) && (string) $connections[0]['node'] !== '') {
                $candidates[] = (string) $connections[0]['node'];
            }
        }

        $unique = array_values(array_unique($candidates));

        return $unique[0] ?? null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function resolveNfmReplyPayload(Message $message): ?array
    {
        $metadata = is_array($message->metadata) ? $message->metadata : [];
        $interactive = is_array($metadata['interactive'] ?? null) ? $metadata['interactive'] : [];
        $raw = is_array($metadata['raw_message'] ?? null) ? $metadata['raw_message'] : [];
        $rawInteractive = is_array($raw['interactive'] ?? null) ? $raw['interactive'] : [];

        $candidates = [
            $interactive['nfm_reply'] ?? null,
            $metadata['nfm_reply'] ?? null,
            $rawInteractive['nfm_reply'] ?? null,
            $raw['nfm_reply'] ?? null,
        ];

        if (strtolower((string) ($interactive['type'] ?? '')) === 'nfm_reply') {
            $candidates[] = $interactive;
        }
        if (strtolower((string) ($rawInteractive['type'] ?? '')) === 'nfm_reply') {
            $candidates[] = $rawInteractive;
        }
        if (strtolower((string) ($raw['type'] ?? '')) === 'nfm_reply') {
            $candidates[] = $raw;
        }

        foreach ($candidates as $candidate) {
            if (! is_array($candidate)) {
                continue;
            }

            if (is_array($candidate['nfm_reply'] ?? null)) {
                return $candidate['nfm_reply'];
            }

            if (
                isset($candidate['response_json'])
                || isset($candidate['responseJson'])
                || isset($candidate['body'])
                || isset($candidate['name'])
            ) {
                return $candidate;
            }
        }

        return null;
    }

    private function isWhatsappFlowCompletionReply(Message $message): bool
    {
        $metadata = is_array($message->metadata) ? $message->metadata : [];
        if (($metadata['interactive_reply_type'] ?? '') === 'nfm_reply') {
            return true;
        }

        if ($this->resolveNfmReplyPayload($message) !== null) {
            return true;
        }

        $type = strtolower((string) ($message->message_type?->value ?? ''));
        if ($type === 'interactive' && $this->looksLikeWhatsappFlowSentBody((string) ($message->body ?? ''))) {
            return true;
        }

        return false;
    }

    private function looksLikeWhatsappFlowSentBody(string $body): bool
    {
        $normalized = mb_strtolower(trim($body));
        if ($normalized === '' || $normalized === 'sent' || $normalized === '[flow reply]') {
            return true;
        }

        return str_starts_with($normalized, 'form submitted');
    }

    /**
     * Parse nfm_reply.response_json into flat chatbot variables for $(field) resolution.
     *
     * @return array<string, string>
     */
    private function extractWhatsappFlowFormVariables(Message $message): array
    {
        $nfm = $this->resolveNfmReplyPayload($message);
        if ($nfm === null) {
            return [];
        }

        $responseJson = $nfm['response_json'] ?? $nfm['responseJson'] ?? null;

        if (is_array($responseJson)) {
            return $this->flattenWhatsappFlowFormData($responseJson);
        }

        if (! is_string($responseJson) || trim($responseJson) === '') {
            return [];
        }

        $decoded = json_decode($responseJson, true);
        if (! is_array($decoded)) {
            return [];
        }

        return $this->flattenWhatsappFlowFormData($decoded);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, string>
     */
    private function flattenWhatsappFlowFormData(array $data, string $prefix = ''): array
    {
        $skip = [
            'flow_token',
            'version',
            'extension_message_response',
            'screen',
            'action',
        ];

        $out = [];

        foreach ($data as $key => $value) {
            $rawKey = is_string($key) || is_int($key) ? (string) $key : '';
            if ($rawKey === '' || in_array($rawKey, $skip, true)) {
                continue;
            }

            $safeKey = preg_replace('/[^\w.]+/', '_', $rawKey) ?? '';
            $safeKey = trim($safeKey, '._');
            if ($safeKey === '') {
                continue;
            }

            $fullKey = $prefix !== '' ? $prefix.'.'.$safeKey : $safeKey;

            if (is_array($value)) {
                // Associative / nested → recurse; list of scalars → join.
                $isList = array_is_list($value);
                $allScalar = $isList && $value === array_filter(
                    $value,
                    static fn ($item): bool => is_scalar($item) || $item === null
                );

                if ($allScalar) {
                    $out[$fullKey] = implode(', ', array_map(
                        static fn ($item): string => trim((string) $item),
                        $value
                    ));
                } else {
                    $out = array_merge($out, $this->flattenWhatsappFlowFormData($value, $fullKey));
                }

                continue;
            }

            if (is_bool($value)) {
                $out[$fullKey] = $value ? 'true' : 'false';

                continue;
            }

            if (is_scalar($value) || $value === null) {
                $out[$fullKey] = trim((string) $value);
            }
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $node
     * @return list<string>
     */
    private function connectionTargetsFromHandle(array $node, string $handle): array
    {
        $connections = $node['outputs'][$handle]['connections'] ?? [];
        if (! is_array($connections)) {
            return [];
        }

        $targets = [];
        foreach ($connections as $connection) {
            if (! is_array($connection)) {
                continue;
            }
            $target = trim((string) ($connection['node'] ?? ''));
            if ($target !== '' && ! in_array($target, $targets, true)) {
                $targets[] = $target;
            }
        }

        return $targets;
    }

    /**
     * @param  array<string, mixed>  $node
     */
    private function nextNodeIdFromHandle(array $node, string $handle): ?string
    {
        $targets = $this->connectionTargetsFromHandle($node, $handle);

        return $targets[0] ?? null;
    }

    /**
     * Same matching order as resolveNextNodeFromReply, but returns the output handle key.
     *
     * @param  array<string, mixed>  $node
     * @param  array<string, mixed>  $variables
     */
    private function resolveMatchedReplyHandle(
        array $node,
        string $replyBody,
        array $variables,
        string $replyId = '',
    ): ?string {
        $data = is_array($node['data'] ?? null) ? $node['data'] : [];
        $nodeClass = (string) ($node['class'] ?? $node['type'] ?? '');
        $interactiveType = strtolower((string) ($data['interactiveType'] ?? $data['interactive_type'] ?? $data['type'] ?? ''));

        if ($nodeClass === 'interactiveMessage' || in_array($interactiveType, ['button', 'list'], true)) {
            $handle = $this->matchInteractiveHandleKey($node, $data, $replyBody, $replyId);
            if ($handle !== null) {
                return $handle;
            }
        }

        if ($nodeClass === 'carouselTemplate') {
            $handle = $this->matchCarouselHandleKey($node, $data, $replyBody);
            if ($handle !== null) {
                return $handle;
            }
        }

        $outputs = $node['outputs'] ?? [];
        $replyLower = mb_strtolower(trim($replyBody));
        $replyIdLower = mb_strtolower(trim($replyId));

        foreach ($outputs as $handle => $output) {
            $connections = $output['connections'] ?? [];
            if ($connections === []) {
                continue;
            }
            $handleLower = mb_strtolower((string) $handle);
            if ($handleLower === $replyLower || ($replyIdLower !== '' && $handleLower === $replyIdLower)) {
                return (string) $handle;
            }
        }

        $options = $variables['_interactive_options'] ?? [];
        if (is_array($options)) {
            foreach ($options as $index => $option) {
                if (! is_array($option)) {
                    continue;
                }
                $title = mb_strtolower(trim((string) ($option['title'] ?? '')));
                $id = mb_strtolower(trim((string) ($option['id'] ?? '')));

                if (($title !== '' && $this->labelsMatch($title, $replyLower))
                    || ($id !== '' && ($id === $replyLower || $id === $replyIdLower))) {
                    foreach (['button-'.$index, $id, $title] as $handleKey) {
                        if ($handleKey === '') {
                            continue;
                        }
                        if ($this->nextNodeIdFromHandle($node, (string) $handleKey) !== null) {
                            return (string) $handleKey;
                        }
                    }
                }
            }
        }

        $quickReplies = $variables['_quick_replies'] ?? [];
        if (is_array($quickReplies)) {
            foreach (array_values($quickReplies) as $index => $reply) {
                $replyTitle = is_string($reply)
                    ? $reply
                    : (string) ($reply['title'] ?? $reply['text'] ?? $reply['label'] ?? '');
                $replyObjId = is_array($reply)
                    ? trim((string) ($reply['id'] ?? $reply['value'] ?? ''))
                    : '';

                $matched = ($replyTitle !== '' && (
                    $this->labelsMatch($replyTitle, $replyBody)
                    || ($replyId !== '' && $this->labelsMatch($replyTitle, $replyId))
                ))
                    || ($replyObjId !== '' && (
                        strcasecmp($replyObjId, trim($replyBody)) === 0
                        || ($replyId !== '' && strcasecmp($replyObjId, $replyId) === 0)
                    ));

                if (! $matched) {
                    continue;
                }

                foreach (['reply-'.$index, 'reply_'.$index, 'output_'.($index + 1), 'button-'.$index] as $handleKey) {
                    if ($this->nextNodeIdFromHandle($node, $handleKey) !== null) {
                        return $handleKey;
                    }
                }
            }
        }

        return null;
    }

    /**
     * Process multiple targets from one reply handle in edge order.
     * Mid-targets only send (their default next is ignored until the last target).
     * Wait / delay on any target stops the fan-out immediately.
     *
     * @param  array<string, array<string, mixed>>  $nodeMap
     * @param  list<string>  $targets
     */
    private function executeFanOutTargets(
        ChatbotFlow $flow,
        array $nodeMap,
        Conversation $conversation,
        ChatbotFlowState $state,
        array $targets,
    ): TriggerFireResult {
        $lastContinueNext = null;
        $lastIndex = count($targets) - 1;

        foreach ($targets as $index => $targetId) {
            if (! isset($nodeMap[$targetId])) {
                $this->logDebug("Fan-out target missing: {$targetId}");

                continue;
            }

            $state->forceFill([
                'current_node_id' => $targetId,
                'status' => ChatbotFlowStateStatus::Active,
            ])->save();

            $node = $nodeMap[$targetId];
            $result = $this->nodeProcessor->process($node, $nodeMap, $conversation, $state);

            $this->logDebug("Fan-out node {$targetId} (".($node['class'] ?? '?').") → {$result->value}");

            if ($result === NodeProcessResult::WaitForResponse) {
                $this->refreshExpiry($state);

                return TriggerFireResult::Fired;
            }

            if ($result === NodeProcessResult::Delayed) {
                $this->refreshExpiry($state);

                return TriggerFireResult::Fired;
            }

            if ($result === NodeProcessResult::Error) {
                if ($this->isDemoFlow($flow)) {
                    Log::warning('Demo chatbot skipped a failed fan-out node', [
                        'flow_id' => $flow->id,
                        'node_id' => $targetId,
                    ]);

                    continue;
                }

                $this->completeState($state);

                return TriggerFireResult::Fired;
            }

            if ($result === NodeProcessResult::Completed) {
                if ($index === $lastIndex) {
                    $this->completeState($state);

                    return TriggerFireResult::Fired;
                }

                continue;
            }

            // Continue: only the last sibling's default next is followed after fan-out.
            $state->refresh();
            if ($index === $lastIndex
                && $state->current_node_id !== $targetId
                && isset($nodeMap[$state->current_node_id])) {
                $lastContinueNext = (string) $state->current_node_id;
            }
        }

        if ($lastContinueNext !== null && isset($nodeMap[$lastContinueNext])) {
            $state->forceFill([
                'current_node_id' => $lastContinueNext,
                'status' => ChatbotFlowStateStatus::Active,
            ])->save();

            return $this->executeFlowFromNode($flow, $nodeMap, $conversation, $state);
        }

        $this->completeState($state);

        return TriggerFireResult::Fired;
    }

    private function completeState(ChatbotFlowState $state): void
    {
        $state->markCompleted();
    }

    private function refreshExpiry(ChatbotFlowState $state): void
    {
        $ttl = (int) config('chatbot.state_ttl_minutes', 2);
        $state->forceFill(['expires_at' => now()->addMinutes($ttl)])->save();
    }

    private function markConversationRead(Conversation $conversation): void
    {
        InboxConversationWrites::transaction(function () use ($conversation): void {
            InboxConversationWrites::lock($conversation);
            $conversation->forceFill(['unread_count' => 0])->save();
        });
    }

    private function walletAllowsChatbot(): bool
    {
        try {
            return $this->walletService->balance() > (float) config('chatbot.wallet_min_balance', 50);
        } catch (\Throwable $e) {
            Log::warning('Chatbot wallet check failed', ['error' => $e->getMessage()]);

            return false;
        }
    }

    private function isDemoFlow(?ChatbotFlow $flow): bool
    {
        if ($flow === null) {
            return false;
        }

        $name = mb_strtolower(trim((string) $flow->name));

        foreach ($this->demoFlowNames() as $demoName) {
            if ($name === $demoName) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    private function demoFlowNames(): array
    {
        $names = config('chatbot.demo_flow_names', []);
        if (! is_array($names)) {
            return [];
        }

        return array_values(array_filter(array_map(
            static fn (mixed $name): string => mb_strtolower(trim((string) $name)),
            $names,
        )));
    }

    private function demoFlowWouldHandle(Conversation $conversation, string $body): bool
    {
        if ($this->demoFlowNames() === []) {
            return false;
        }

        try {
            if ($conversation->getKey()) {
                $state = $this->findWaitingState($conversation) ?? $this->findActiveState($conversation);
                if ($state !== null && $this->isDemoFlow(ChatbotFlow::query()->find($state->chatbot_flow_id))) {
                    return true;
                }
            }

            $messageLower = mb_strtolower(trim($body));
            if ($messageLower === '') {
                return false;
            }

            foreach (ChatbotFlow::query()->active()->get() as $flow) {
                if (! $this->isDemoFlow($flow) || ! $flow->hasFlowData()) {
                    continue;
                }

                $nodeMap = $this->normalizer->normalize($flow, bypassCache: true);
                if ($this->findTriggeredMatch($nodeMap, $messageLower, exactOnly: false) !== null) {
                    return true;
                }
            }
        } catch (\Throwable $e) {
            Log::warning('Demo chatbot lookup failed', ['error' => $e->getMessage()]);
        }

        return false;
    }

    private function sendDemoFallback(Conversation $conversation): void
    {
        $text = trim((string) config('chatbot.demo_fallback_message', ''));
        if ($text === '' || ! $conversation->getKey()) {
            return;
        }

        try {
            app(InboxOutboundService::class)->sendText($conversation, $text, enforceWindow: false);
        } catch (\Throwable $e) {
            Log::warning('Demo chatbot fallback send failed', [
                'conversation_id' => $conversation->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function logDebug(string $message): void
    {
        if (config('chatbot.debug')) {
            Log::debug("[ChatbotEngine] {$message}");
        }
    }
}
