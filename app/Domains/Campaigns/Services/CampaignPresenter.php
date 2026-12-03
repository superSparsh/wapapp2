<?php

declare(strict_types=1);

namespace App\Domains\Campaigns\Services;

use App\Domains\Templates\Enums\TemplateStatus;
use App\Domains\Templates\Services\TemplatePreviewService;
use App\Domains\Templates\Services\TemplateRegistryService;
use App\Domains\Templates\Support\TemplateCategoryCatalog;
use App\Domains\Audience\Enums\ContactStatus;
use App\Domains\Billing\Services\SubscriptionService;
use App\Enums\CampaignRecipientStatus;
use App\Enums\CampaignStatus;
use App\Models\Campaign;
use App\Models\MailList;
use App\Models\Template;
use App\Models\WhatsappLine;

class CampaignPresenter
{
    public function __construct(
        private readonly TemplatePreviewService $previewService,
        private readonly TemplateRegistryService $templateRegistry,
        private readonly CampaignVariableGridService $variableGridService,
        private readonly CampaignCostCalculator $costCalculator,
        private readonly SubscriptionService $subscriptionService,
        private readonly CampaignWalletGuard $walletGuard,
    ) {}

    /**
     * Format campaign data for index list card.
     *
     * @return array{name: string, audience: string, status_label: string, status_variant: string, recipients: int, delivered: string, read: string, response: string, failed: string, completion_rate: string, created_at: string, scheduled_at: string|null}
     */
    public function indexCard(Campaign $campaign): array
    {
        $statusVariant = match ($campaign->status) {
            CampaignStatus::Draft => 'new',
            CampaignStatus::Scheduled => 'fd-draft',
            CampaignStatus::Sending => 'sending',
            CampaignStatus::Completed => 'fd-approved',
            CampaignStatus::Failed => 'fd-error',
            CampaignStatus::Paused => 'paused',
            CampaignStatus::Cancelled => 'cancelled',
            default => 'default',
        };

        // Same rules as CampaignStatsService::gaugeMetrics (listing must match Statistics).
        $recipientTotal = $campaign->recipients_total_count;
        $total = $recipientTotal !== null && (int) $recipientTotal > 0
            ? (int) $recipientTotal
            : max(0, (int) $campaign->total_recipients);
        $ratio = static fn (int $count): string => $count.'/'.$total;

        $deliveredStatuses = [
            CampaignRecipientStatus::Delivered,
            CampaignRecipientStatus::Read,
            CampaignRecipientStatus::Response,
        ];
        $readStatuses = [
            CampaignRecipientStatus::Read,
            CampaignRecipientStatus::Response,
        ];

        $deliveredCount = $campaign->delivered_recipients_count
            ?? $campaign->recipients()->whereIn('status', $deliveredStatuses)->count();
        $readCount = $campaign->read_recipients_count
            ?? $campaign->recipients()->whereIn('status', $readStatuses)->count();
        $responseCount = $campaign->response_recipients_count
            ?? (int) $campaign->total_response;
        $failedCount = $campaign->failed_recipients_count
            ?? (int) $campaign->total_failed;

        return [
            'name' => $campaign->name,
            'audience' => $campaign->audienceName(),
            'whatsapp_line' => $campaign->whatsappLine?->displayLabel() ?? 'N/A',
            'status_label' => $campaign->status?->label() ?? 'Unknown',
            'status_variant' => $statusVariant,
            'recipients' => $total,
            'delivered' => $ratio(max(0, (int) $deliveredCount)),
            'read' => $ratio(max(0, (int) $readCount)),
            'response' => $ratio(max(0, (int) $responseCount)),
            'failed' => $ratio(max(0, (int) $failedCount)),
            'completion_rate' => $campaign->completionRate(),
            'created_at' => $campaign->created_at?->format('d M Y h:i A') ?? '',
            'scheduled_at' => $campaign->scheduled_at?->format('d M Y h:i A'),
            'duration' => $campaign->durationForHumans(),
        ];
    }

    /**
     * Review summary for step 5 of the wizard.
     *
     * @return array{campaign_name: string, recipients_count: int, audience_name: string, template_name: string, whatsapp_line: string}
     */
    public function reviewSummary(Campaign $campaign): array
    {
        return [
            'campaign_name' => $campaign->name,
            'recipients_count' => $campaign->total_recipients,
            'audience_name' => $campaign->audienceName(),
            'template_name' => $campaign->template?->name ?? 'Not selected',
            'whatsapp_line' => $campaign->whatsappLine?->displayLabel() ?? 'Not selected',
        ];
    }

    /**
     * Data needed for each wizard step.
     *
     * @return array<string, mixed>
     */
    public function stepData(int $step, array $wizardData = []): array
    {
        return match ($step) {
            1, 2 => [
                'whatsappLines' => WhatsappLine::query()
                    ->select(['id', 'uuid', 'phone', 'display_name', 'status'])
                    ->orderBy('display_name')
                    ->get(),
                'audiences' => MailList::query()
                    ->select(['id', 'uuid', 'name', 'created_at'])
                    ->withCount([
                        'contacts as subscribed_contacts_count' => fn ($query) => $query
                            ->where('status', ContactStatus::Subscribed),
                    ])
                    ->orderByDesc('created_at')
                    ->orderByDesc('id')
                    ->get(),
            ],
            3 => $this->templateStepData($wizardData),
            4 => $this->variableStepData($wizardData),
            5, 6 => $this->previewStepData($wizardData),
            default => [],
        };
    }

    /**
     * Step 3: Template selection with preview data.
     */
    private function templateStepData(array $wizardData): array
    {
        $this->templateRegistry->pruneCamsDuplicatesOfLocal();

        $templates = Template::query()
            ->with('variables')
            ->select(['id', 'uuid', 'name', 'code', 'language', 'category', 'body_preview', 'payload', 'created_at'])
            ->where('status', TemplateStatus::Approved)
            ->whereNotNull('code')
            ->where('code', '!=', '')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get()
            ->map(function (Template $template): Template {
                $template->setAttribute(
                    'has_variables',
                    $this->previewService->templateHasVariables($template),
                );

                return $template;
            });

        $previewData = null;
        $templateId = $wizardData['template_id'] ?? null;
        $selectedTemplate = null;
        if ($templateId) {
            $selectedTemplate = Template::query()
                ->with('variables')
                ->where('status', TemplateStatus::Approved)
                ->whereNotNull('code')
                ->where('code', '!=', '')
                ->find($templateId);
            if ($selectedTemplate instanceof Template) {
                $previewData = $this->previewService->forTemplate($selectedTemplate, keepPlaceholders: true);
            }
        }

        $recipients = $this->subscribedRecipientCount($wizardData);
        $category = $selectedTemplate instanceof Template
            ? strtoupper((string) $selectedTemplate->category)
            : TemplateCategoryCatalog::MARKETING;
        $estimate = $this->costCalculator->estimateFor($recipients, $category);
        $wallet = $this->walletGuard->evaluateForRecipients($recipients, $category);
        $planSummary = $this->subscriptionService->subscriptionSummary();
        $categoryRates = $this->costCalculator->categoryRatesInr();

        return [
            'templates' => $templates,
            'previewData' => $previewData,
            'costEstimate' => [
                'recipients' => $estimate['recipients'],
                'unit_cost' => $estimate['unit_cost'],
                'total_cost' => $estimate['total_cost'],
                'currency' => $estimate['currency'],
                'plan_name' => (string) ($planSummary['plan_name'] ?? 'Current plan'),
                'template_name' => $selectedTemplate?->name ?? '',
                'template_type' => TemplateCategoryCatalog::label($category) ?: $category,
                'category_rates' => $categoryRates,
                'conversion_price' => $this->costCalculator->conversionPrice(),
                'wallet_balance' => $wallet['balance'],
                'wallet_sufficient' => $wallet['sufficient'],
                'wallet_shortfall' => $wallet['shortfall'],
                'wallet_message' => $wallet['message'],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $wizardData
     */
    private function subscribedRecipientCount(array $wizardData): int
    {
        $draftId = (int) ($wizardData['draft_id'] ?? 0);
        if ($draftId > 0) {
            $draft = Campaign::query()->find($draftId);
            if ($draft instanceof Campaign && (int) $draft->total_recipients > 0) {
                return (int) $draft->total_recipients;
            }
        }

        $audienceIds = [];
        if (! empty($wizardData['audience_ids']) && is_array($wizardData['audience_ids'])) {
            $audienceIds = array_values(array_filter(array_map('intval', $wizardData['audience_ids']), fn (int $id) => $id > 0));
        } elseif (! empty($wizardData['audience_id'])) {
            $id = (int) $wizardData['audience_id'];
            if ($id > 0) {
                $audienceIds = [$id];
            }
        }

        if ($audienceIds === []) {
            return 0;
        }

        return (int) \App\Models\Contact::query()
            ->whereIn('mail_list_id', $audienceIds)
            ->where('status', ContactStatus::Subscribed)
            ->distinct('phone')
            ->count('phone');
    }

    /**
     * Step 4: Per-recipient variable grid (legacy parity).
     */
    private function variableStepData(array $wizardData): array
    {
        $template = null;
        $templateId = $wizardData['template_id'] ?? null;
        $previewData = null;
        $templateVars = [];
        $variableNames = [];
        $customVariableNames = [];
        $hasCustomVars = false;
        $rows = [];
        $paginator = null;

        if ($templateId) {
            $template = Template::query()
                ->with('variables')
                ->find($templateId);

            if ($template instanceof Template) {
                $previewData = $this->previewService->forTemplate($template, keepPlaceholders: true);
                $templateVars = $previewData['variables'] ?? $this->previewService->variablesForTemplate($template);
                $variableNames = $this->variableGridService->variableNames($template);
                $customVariableNames = $this->variableGridService->customVariableNames($template);
                $hasCustomVars = $customVariableNames !== [];

                $draftId = (int) ($wizardData['draft_id'] ?? 0);
                $draft = $draftId > 0
                    ? Campaign::query()
                        ->whereIn('status', [
                            CampaignStatus::Draft,
                            CampaignStatus::Scheduled,
                        ])
                        ->find($draftId)
                    : null;

                if ($draft instanceof Campaign) {
                    $page = max(1, (int) request()->query('page', 1));
                    $grid = $this->variableGridService->page($draft, $template, $page);
                    $rows = $grid['rows'];
                    $paginator = $grid['paginator'];
                    $variableNames = $grid['variable_names'];
                    $customVariableNames = $grid['custom_variable_names'];
                    $hasCustomVars = $grid['has_custom_vars'];
                }
            }
        }

        return [
            'template' => $template,
            'templateVars' => $templateVars,
            'variableNames' => $variableNames,
            'customVariableNames' => $customVariableNames,
            'hasCustomVars' => $hasCustomVars,
            'variableRows' => $rows,
            'variablePaginator' => $paginator,
            'previewData' => $previewData,
        ];
    }

    /**
     * Steps 5 & 6: Review/Schedule with preview data.
     */
    private function previewStepData(array $wizardData): array
    {
        $previewData = null;
        $templateId = $wizardData['template_id'] ?? null;
        $savedVars = is_array($wizardData['template_variables'] ?? null)
            ? $wizardData['template_variables']
            : [];
        $category = TemplateCategoryCatalog::MARKETING;
        $templateName = '';

        if ($templateId) {
            $template = Template::query()->with('variables')->find($templateId);
            if ($template instanceof Template) {
                $previewData = $this->previewService->forTemplate($template, $savedVars, keepPlaceholders: true);
                $category = strtoupper((string) ($template->category ?? TemplateCategoryCatalog::MARKETING));
                $templateName = (string) $template->name;
            }
        }

        $recipients = $this->subscribedRecipientCount($wizardData);
        $wallet = $this->walletGuard->evaluateForRecipients($recipients, $category);

        return [
            'previewData' => $previewData,
            'walletCheck' => [
                'recipients' => $wallet['recipients'],
                'unit_cost' => $wallet['unit_cost'],
                'total_cost' => $wallet['total_cost'],
                'balance' => $wallet['balance'],
                'sufficient' => $wallet['sufficient'],
                'shortfall' => $wallet['shortfall'],
                'message' => $wallet['message'],
                'template_name' => $templateName,
                'template_type' => TemplateCategoryCatalog::label($category) ?: $category,
            ],
        ];
    }
}
