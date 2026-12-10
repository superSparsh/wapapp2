<?php

declare(strict_types=1);

namespace App\Domains\Chatbot\Services;

use App\Domains\Chatbot\Support\FlowCacheManager;
use App\Domains\Chatbot\Support\FlowNodeDataMapper;
use App\Domains\Chatbot\Support\TemplateMessageWaitHydrator;
use App\Enums\ChatbotFlowStatus;
use App\Models\ChatbotFlow;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ChatbotFlowService
{
    public function __construct(
        private readonly FlowDataNormalizer $normalizer,
        private readonly FlowCacheManager $cacheManager,
        private readonly FlowNodeDataMapper $nodeDataMapper,
    ) {}

    /**
     * @param  array{name: string, status?: string, whatsapp_line_id?: int|null, created_by?: int|null}  $data
     */
    public function create(array $data): ChatbotFlow
    {
        $maxFlows = (int) config('chatbot.max_flows_per_tenant', 50);

        if (ChatbotFlow::query()->count() >= $maxFlows) {
            throw ValidationException::withMessages([
                'name' => "You can create up to {$maxFlows} chatbot flows.",
            ]);
        }

        return DB::transaction(function () use ($data): ChatbotFlow {
            return ChatbotFlow::query()->create([
                'name' => $data['name'],
                'status' => ChatbotFlowStatus::Draft,
                'whatsapp_line_id' => $this->resolveWhatsappLineId($data['whatsapp_line_id'] ?? null),
                'created_by' => $data['created_by'] ?? null,
            ]);
        });
    }

    /**
     * @param  array{name?: string, status?: string, whatsapp_line_id?: int|null}  $data
     */
    public function update(ChatbotFlow $flow, array $data): ChatbotFlow
    {
        return DB::transaction(function () use ($flow, $data): ChatbotFlow {
            $fillable = [];

            if (isset($data['name'])) {
                $fillable['name'] = $data['name'];
            }

            if (isset($data['status'])) {
                $fillable['status'] = ChatbotFlowStatus::from($data['status']);
            }

            if (array_key_exists('whatsapp_line_id', $data)) {
                $fillable['whatsapp_line_id'] = $data['whatsapp_line_id'];
            }

            if ($fillable !== []) {
                $flow->update($fillable);
            }

            return $flow->refresh();
        });
    }

    /**
     * Bind only when the user explicitly picks a WhatsApp number.
     * Null = account-wide (legacy parity) so the bot replies on any connected line.
     */
    public function resolveWhatsappLineId(?int $lineId): ?int
    {
        if ($lineId !== null && $lineId > 0) {
            return $lineId;
        }

        return null;
    }

    /**
     * Legacy bots often have a null line (account-wide). Do not force-bind.
     */
    public function ensureDefaultWhatsappLine(ChatbotFlow $flow): ChatbotFlow
    {
        return $flow;
    }

    public function delete(ChatbotFlow $flow): void
    {
        DB::transaction(function () use ($flow): void {
            $this->cacheManager->forgetAllNodeMaps($flow->id);
            $flow->delete();
        });
    }

    public function toggle(ChatbotFlow $flow): ChatbotFlow
    {
        if (! $flow->isActive()) {
            $this->assertActivatable($flow);
        }

        $newStatus = $flow->isActive()
            ? ChatbotFlowStatus::Inactive
            : ChatbotFlowStatus::Active;

        $flow->update(['status' => $newStatus]);

        if (! $flow->isActive()) {
            $this->cacheManager->forgetAllNodeMaps($flow->id);
        }

        return $flow->refresh();
    }

    public function publish(ChatbotFlow $flow): ChatbotFlow
    {
        $this->assertActivatable($flow);

        $flow->update([
            'status' => ChatbotFlowStatus::Active,
            'published_at' => now(),
        ]);

        return $flow->refresh();
    }

    public function duplicate(ChatbotFlow $flow): ChatbotFlow
    {
        return DB::transaction(function () use ($flow): ChatbotFlow {
            // Always start disabled - operators must explicitly enable the copy.
            $clone = $flow->replicate(['uuid', 'published_at']);
            $clone->name = $flow->name.' (Copy)';
            $clone->status = ChatbotFlowStatus::Draft;
            $clone->published_at = null;
            $clone->save();

            return $clone->refresh();
        });
    }

    public function clearCache(ChatbotFlow $flow): void
    {
        $this->normalizer->refreshCache($flow);
    }

    /**
     * Save legacy React Flow payload (normalize field names for the engine).
     *
     * @param  array<string, mixed>  $flowData
     */
    public function saveLegacyFlowData(ChatbotFlow $flow, array $flowData, bool $autoActivate = true): ChatbotFlow
    {
        return $this->persistFlowData($flow, $flowData, $autoActivate);
    }

    /**
     * Save the flow's exported_data (the ReactFlow/Drawflow node map).
     *
     * @param  array<string, mixed>  $flowData
     */
    public function saveFlowData(ChatbotFlow $flow, array $flowData, bool $autoActivate = true): ChatbotFlow
    {
        return $this->persistFlowData($flow, $flowData, $autoActivate);
    }

    /**
     * Save canvas data but keep the flow in draft (no auto-enable).
     *
     * @param  array<string, mixed>  $flowData
     */
    public function saveDraftFlowData(ChatbotFlow $flow, array $flowData): ChatbotFlow
    {
        return $this->persistFlowData($flow, $flowData, autoActivate: false);
    }

    /**
     * @param  array<string, mixed>  $flowData
     */
    private function persistFlowData(ChatbotFlow $flow, array $flowData, bool $autoActivate): ChatbotFlow
    {
        $normalized = $this->nodeDataMapper->prepareForStorage($flowData);

        $flow->update(['exported_data' => $normalized]);
        $fresh = $flow->refresh();

        if ($autoActivate) {
            $fresh = $this->activateAfterSaveIfNeeded($fresh);
        } elseif ($fresh->status !== ChatbotFlowStatus::Draft) {
            $fresh->update([
                'status' => ChatbotFlowStatus::Draft,
                'published_at' => null,
            ]);
            $fresh = $fresh->refresh();
        }

        $this->normalizer->refreshCache($fresh);

        return $fresh;
    }

    /**
     * Saving a flow with trigger keywords should make it live - users expect
     * "Save Flow" to start responding to WhatsApp triggers (not stay Draft).
     */
    private function activateAfterSaveIfNeeded(ChatbotFlow $flow): ChatbotFlow
    {
        if ($flow->isActive()) {
            return $flow;
        }

        if ($this->activationErrors($flow) !== []) {
            return $flow;
        }

        $flow->update([
            'status' => ChatbotFlowStatus::Active,
            'published_at' => $flow->published_at ?? now(),
        ]);

        return $flow->refresh();
    }

    /**
     * @return array<int, string>
     */
    public function activationErrors(ChatbotFlow $flow): array
    {
        $errors = [];

        if (! $flow->hasFlowData()) {
            $errors[] = 'Add at least one node before activating this flow.';

            return $errors;
        }

        $data = $flow->exported_data;
        $nodes = is_array($data['nodes'] ?? null) ? $data['nodes'] : [];
        $hasKeywordTrigger = false;
        $hasTemplateEntry = false;

        foreach ($nodes as $node) {
            if (! is_array($node)) {
                continue;
            }

            $type = (string) ($node['type'] ?? '');
            $nodeData = is_array($node['data'] ?? null) ? $node['data'] : [];

            if (in_array($type, ['welcomeMessage', 'textMessage'], true)) {
                $keyword = trim((string) ($nodeData['triggerKeyword'] ?? $nodeData['keywords'] ?? ''));
                if ($keyword !== '') {
                    $hasKeywordTrigger = true;
                }
            }

            if ($type === 'templateMessage' && TemplateMessageWaitHydrator::hasConfiguredTemplate($nodeData)) {
                $hasTemplateEntry = true;
            }
        }

        if (! $hasKeywordTrigger && ! $hasTemplateEntry) {
            $errors[] = 'Add a welcome message with trigger keywords, or a template message node with a selected template, before activating.';
        }

        return $errors;
    }

    public function hasTemplateEntry(ChatbotFlow $flow): bool
    {
        if (! $flow->hasFlowData()) {
            return false;
        }

        $data = $flow->exported_data;
        $nodes = is_array($data['nodes'] ?? null) ? $data['nodes'] : [];

        foreach ($nodes as $node) {
            if (! is_array($node)) {
                continue;
            }

            if ((string) ($node['type'] ?? '') !== 'templateMessage') {
                continue;
            }

            $nodeData = is_array($node['data'] ?? null) ? $node['data'] : [];
            if (TemplateMessageWaitHydrator::hasConfiguredTemplate($nodeData)) {
                return true;
            }
        }

        return false;
    }

    private function assertActivatable(ChatbotFlow $flow): void
    {
        $errors = $this->activationErrors($flow);

        if ($errors !== []) {
            throw ValidationException::withMessages([
                'flow' => $errors[0],
            ]);
        }
    }
}
