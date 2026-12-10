<?php

declare(strict_types=1);

namespace App\Domains\Admin\Http\Controllers;

use App\Domains\Admin\Services\CustomerEngagementAdminService;
use App\Domains\Admin\Support\AdminListQuery;
use App\Http\Controllers\Controller;
use App\Models\Tenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CustomerEngagementController extends Controller
{
    public function __construct(
        private readonly CustomerEngagementAdminService $engagement,
    ) {}

    public function index(Request $request): View
    {
        $parsed = AdminListQuery::fromRequest(
            $request,
            allowedSorts: ['name', 'segment', 'days_quiet', 'last_outbound_at', 'last_sent_at', 'status'],
            defaultSort: 'days_quiet',
            defaultDirection: 'desc',
        );

        $filters = array_merge($request->only([
            'q',
            'segment',
            'connected',
            'notified',
            'status',
            'days_min',
            'days_max',
        ]), [
            'sort' => $parsed['sort'],
            'direction' => $parsed['direction'],
        ]);

        $report = $this->engagement->report($filters, (int) $request->integer('page', 1));

        return view('admin.customer-engagement.index', [
            ...$report,
            'sortOptions' => [
                ['value' => 'days_quiet', 'label' => 'Quiet days (longest)', 'direction' => 'desc'],
                ['value' => 'days_quiet', 'label' => 'Quiet days (shortest)', 'direction' => 'asc'],
                ['value' => 'name', 'label' => 'Name A–Z', 'direction' => 'asc'],
                ['value' => 'name', 'label' => 'Name Z–A', 'direction' => 'desc'],
                ['value' => 'last_outbound_at', 'label' => 'Last outbound (oldest)', 'direction' => 'asc'],
                ['value' => 'last_sent_at', 'label' => 'Last emailed (oldest)', 'direction' => 'asc'],
                ['value' => 'segment', 'label' => 'Segment', 'direction' => 'asc'],
                ['value' => 'status', 'label' => 'Status', 'direction' => 'asc'],
            ],
            'segmentLabels' => $this->segmentLabels(),
        ]);
    }

    public function show(Tenant $tenant): View
    {
        return view('admin.customer-engagement.show', [
            ...$this->engagement->detail($tenant),
            'segmentLabels' => $this->segmentLabels(),
        ]);
    }

    public function storeNote(Request $request, Tenant $tenant): RedirectResponse
    {
        $validated = $request->validate([
            'note' => ['required', 'string', 'max:2000'],
            'action_type' => ['nullable', 'string', 'max:50'],
        ]);

        $this->engagement->addNote(
            $tenant,
            $validated['note'],
            (string) ($validated['action_type'] ?? 'engagement_note'),
            (string) (auth('admin')->user()?->name ?? 'Admin'),
        );

        return back()->with('status', 'Engagement note saved.');
    }

    public function sendEmail(Request $request, Tenant $tenant): RedirectResponse
    {
        $force = $request->boolean('force', true);
        $result = $this->engagement->sendEmail(
            $tenant,
            (string) (auth('admin')->user()?->name ?? 'Admin'),
            force: $force,
        );

        return back()->with(
            $result['ok'] ? 'status' : 'error',
            $result['message'],
        );
    }

    public function export(Request $request): StreamedResponse
    {
        return $this->engagement->exportCsv($request->only([
            'q',
            'segment',
            'connected',
            'notified',
            'status',
            'days_min',
            'days_max',
            'sort',
            'direction',
        ]));
    }

    /** @return array<string, string> */
    private function segmentLabels(): array
    {
        return [
            'due' => 'Due for email',
            'underusing' => 'All underusing',
            'never_sent' => 'Never sent',
            'quiet' => 'Quiet (15–29d)',
            'inactive' => 'Inactive (30d+)',
            'active' => 'Active',
            'waiting' => 'Waiting (new)',
            'not_connected' => 'Not connected',
            'expired' => 'Plan expired',
            'all' => 'All customers',
        ];
    }
}
