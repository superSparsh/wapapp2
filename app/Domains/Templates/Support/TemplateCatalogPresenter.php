<?php

declare(strict_types=1);

namespace App\Domains\Templates\Support;

use App\Domains\Templates\Enums\TemplateSource;
use App\Domains\Templates\Enums\TemplateStatus;
use App\Domains\WhatsApp\Support\CamsComponentEncoder;
use App\Domains\WhatsApp\Support\CamsErrorPresenter;
use App\Models\Template;
use Illuminate\Support\Collection;

class TemplateCatalogPresenter
{
    /**
     * @param  Collection<int, Template>  $templates
     * @param  int  $page  Current page (1-based)
     * @param  int  $perPage  Items per page
     * @return list<array<string, mixed>>
     */
    public function tableRows(Collection $templates, int $page = 1, int $perPage = 10): array
    {
        $offset = ($page - 1) * $perPage;

        return $templates
            ->slice($offset, $perPage)
            ->values()
            ->map(function (Template $template, int $index) use ($offset): array {
                $isRegular = $template->source === TemplateSource::Cams
                    || filled($template->whatsappCode());

                $isRejected = $template->status === TemplateStatus::Rejected;
                $displayReason = ($isRejected || filled($template->rejection_reason))
                    ? CamsErrorPresenter::resolveForTemplate($template)
                    : null;
                $hasRejectionText = filled($displayReason);
                $error = ($isRejected || $hasRejectionText)
                    ? CamsComponentEncoder::presentError($displayReason)
                    : null;

                // Legacy list parity: show real CAMS/Meta text, never invent filler over a real reason.
                $rejectionMessage = $displayReason;
                if ($rejectionMessage === null && ($isRejected || $hasRejectionText)) {
                    $rejectionMessage = $error['message'] ?? null;
                }

                return [
                    'serial' => str_pad((string) ($offset + $index + 1), 2, '0', STR_PAD_LEFT),
                    'name' => $template->name,
                    'code' => (string) ($template->code ?? ''),
                    'created_at' => $template->created_at?->format('Y-m-d h:i A') ?? '-',
                    'type' => $isRegular ? 'Regular' : 'Draft',
                    'type_variant' => $isRegular ? 'fd-type' : 'fd-draft',
                    'language_label' => TemplateDisplayLanguageCatalog::labelForTemplate($template),
                    'category' => TemplateCategoryCatalog::listLabel(
                        (string) $template->category,
                        is_array($template->payload) ? $template->payload : []
                    ),
                    'category_variant' => match (strtoupper((string) (
                        (
                            TemplateCategoryCatalog::isCarousel((string) $template->category)
                            || (bool) data_get($template->payload, 'carousel.enabled', false)
                        )
                            ? TemplateCategoryCatalog::MARKETING
                            : $template->category
                    ))) {
                        'UTILITY' => 'fd-category-utility',
                        'AUTHENTICATION' => 'fd-category-auth',
                        'LIMITED_TIME_OFFER' => 'fd-category-lto',
                        default => 'fd-category-marketing',
                    },
                    'status' => $template->status->label(),
                    'status_variant' => $template->status->chipVariant(),
                    'error' => $isRejected || $hasRejectionText,
                    'rejection_title' => $error['title'] ?? null,
                    'rejection_reason' => $rejectionMessage,
                    'rejection_hint' => $error['hint'] ?? null,
                    'preview_url' => route('templates.preview', array_filter([
                        'code' => $template->code,
                        'draft' => $template->code ? null : $template->uuid,
                        'preview' => 1,
                    ])),
                    // Pending review: no edit (freeze what Meta/CAMS is auditing).
                    // Edit only for drafts or rejected (error → Edit & resubmit).
                    'edit_url' => $template->canOpenBuilder()
                        ? route('templates.builder.body', $template)
                        : null,
                    'copy_url' => route('templates.duplicate', $template),
                    'uuid' => $template->uuid,
                    'delete_url' => route('templates.destroy', $template),
                ];
            })
            ->all();
    }
}
