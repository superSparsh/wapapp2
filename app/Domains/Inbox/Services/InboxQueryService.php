<?php

declare(strict_types=1);

namespace App\Domains\Inbox\Services;

use App\Domains\Inbox\Support\InboxActor;
use App\Domains\Inbox\Support\InboxPresenter;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\WhatsappLine;
use App\Support\PhoneNormalizer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

class InboxQueryService
{
    public function __construct(
        private readonly InboxSettingsService $settingsService,
        private readonly InboxAccessService $accessService,
    ) {}

    /**
     * Filtered conversation query (shared by web + mobile inbox lists).
     *
     * @param  array{unassigned?: bool, user_id?: int, team_member_id?: int}|null  $assigneeFilter
     */
    public function threadQuery(
        WhatsappLine $line,
        ?string $search = null,
        bool $unreadOnly = false,
        ?int $lookbackDays = null,
        ?string $scope = null,
        ?array $assigneeFilter = null,
    ): Builder {
        $lookbackDays = $this->normalizeLookbackDays($lookbackDays);
        $since = now()->subDays($lookbackDays);

        return $this->baseThreadQuery($line, $since, $search, $unreadOnly, $scope, $assigneeFilter)
            ->with(['latestMessage'])
            ->orderByDesc('last_message_at')
            ->orderByDesc('id');
    }

    /**
     * @return array{
     *     items: array<int, array<string, mixed>>,
     *     next_cursor: ?string,
     *     has_more: bool
     * }
     */
    public function paginateThreads(
        WhatsappLine $line,
        ?string $search = null,
        bool $unreadOnly = false,
        ?int $lookbackDays = null,
        ?string $cursor = null,
        ?int $limit = null,
        ?string $scope = null,
        ?array $assigneeFilter = null,
    ): array {
        $maxPerPage = max(1, (int) config('inbox.max_threads_per_page', 500));
        $limit = max(1, min($maxPerPage, $limit ?? (int) config('inbox.threads_per_page', 250)));
        $lookbackDays = $this->normalizeLookbackDays($lookbackDays);
        $since = now()->subDays($lookbackDays);

        $baseQuery = $this->baseThreadQuery($line, $since, $search, $unreadOnly, $scope, $assigneeFilter);

        // Total for the active filters (no cursor) so the UI can show "50 of 3921".
        $total = (clone $baseQuery)->count();

        $query = $baseQuery
            ->with(['latestMessage' => fn ($query) => $query->select(
                'messages.id',
                'messages.conversation_id',
                'messages.body',
                'messages.created_at',
            )])
            ->with([
                'assignedUser:id,uuid,name,first_name',
                'assignedTeamMember:id,uuid,first_name,last_name,email',
                'contact:id,phone,status,opt_in_status,metadata',
            ]);

        $query
            ->when(filled($cursor), fn (Builder $builder) => $this->applyCursor($builder, (string) $cursor))
            ->orderByDesc('last_message_at')
            ->orderByDesc('id');

        $rows = $query->limit($limit + 1)->get();
        $hasMore = $rows->count() > $limit;

        if ($hasMore) {
            $rows = $rows->take($limit);
        }

        $last = $rows->last();
        $nextCursor = $hasMore && $last !== null
            ? InboxPresenter::encodeCursor($last->last_message_at, (int) $last->id)
            : null;

        $stoppedVariants = Contact::stoppedPhoneVariantSet($rows->pluck('contact_phone'));

        $items = $rows->values()->map(function (Conversation $conversation, int $index) use ($stoppedVariants): array {
            $latest = $conversation->latestMessage;
            $preview = InboxPresenter::preview(
                $latest?->body,
                80,
                $latest?->message_type?->value ?? (is_string($latest?->message_type) ? $latest->message_type : null),
            );
            $stopped = false;
            foreach (PhoneNormalizer::lookupVariants($conversation->contact_phone) as $variant) {
                if (isset($stoppedVariants[$variant])) {
                    $stopped = true;
                    break;
                }
            }

            $phone = $this->settingsService->shouldMaskPhone($conversation->contact_phone);

            return [
                'uuid' => $conversation->uuid,
                'no' => str_pad((string) ($index + 1), 2, '0', STR_PAD_LEFT),
                'initials' => InboxPresenter::initials($conversation->contact_name, $conversation->contact_phone),
                'name' => InboxPresenter::threadTitle($conversation->contact_name, $phone),
                'phone' => $phone,
                'time' => InboxPresenter::relativeTime($conversation->last_message_at),
                'preview' => $preview,
                'unread' => (int) $conversation->unread_count,
                'assignee' => $this->assigneeLabel($conversation),
                'ai_enabled' => $conversation->response_type?->isAi() ?? false,
                'stopped' => $stopped,
                'stop_label' => $stopped ? 'STOP' : null,
            ];
        })->all();

        return [
            'items' => $items,
            'next_cursor' => $nextCursor,
            'has_more' => $hasMore,
            'total' => $total,
        ];
    }

    public function totalUnreadCount(?WhatsappLine $line = null, ?int $lookbackDays = null): int
    {
        // Nav badge = chats with unread messages that can appear in the inbox list
        // (this number, this date range, real contact). Not a sum of message counts,
        // and not old/hidden chats the list does not show.
        return (int) $this->visibleUnreadQuery($line, $lookbackDays)->count();
    }

    /**
     * @return array{unread_total: int, latest: ?array<string, mixed>}
     */
    public function unreadSnapshot(?WhatsappLine $line = null, ?int $lookbackDays = null): array
    {
        $query = $this->visibleUnreadQuery($line, $lookbackDays);

        $latestConversation = (clone $query)
            ->with(['latestMessage' => fn ($builder) => $builder->select(
                'messages.id',
                'messages.conversation_id',
                'messages.body',
                'messages.created_at',
            )])
            ->orderByDesc('last_message_at')
            ->orderByDesc('id')
            ->first();

        $latest = null;

        if ($latestConversation !== null) {
            $phone = $this->settingsService->shouldMaskPhone($latestConversation->contact_phone);

            $latest = [
                'uuid' => $latestConversation->uuid,
                'name' => InboxPresenter::threadTitle($latestConversation->contact_name, $phone),
                'phone' => $phone,
                'preview' => InboxPresenter::preview($latestConversation->latestMessage?->body),
                'unread' => (int) $latestConversation->unread_count,
            ];
        }

        return [
            'unread_total' => (int) $query->count(),
            'latest' => $latest,
        ];
    }

    /**
     * @return array<int, int>
     */
    public function unreadConversationIds(
        WhatsappLine $line,
        ?int $lookbackDays = null,
        ?string $scope = null,
        ?array $assigneeFilter = null,
    ): array {
        $lookbackDays = $this->normalizeLookbackDays($lookbackDays);
        $since = now()->subDays($lookbackDays);

        return $this->baseThreadQuery($line, $since, null, false, $scope, $assigneeFilter)
            ->where('unread_count', '>', 0)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * IDs for chats the nav unread badge counts (same line and date range as the inbox list).
     * Used by Mark all read so the badge can reset to 0.
     *
     * @return array<int, int>
     */
    public function unreadConversationIdsForBadge(?WhatsappLine $line = null, ?int $lookbackDays = null): array
    {
        return $this->visibleUnreadQuery($line, $lookbackDays)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * Unread chats the inbox list can actually show.
     */
    private function visibleUnreadQuery(?WhatsappLine $line, ?int $lookbackDays): Builder
    {
        $query = Conversation::query()->where('unread_count', '>', 0);

        if ($line === null) {
            // A missing line must not count every WhatsApp number on the account.
            return $query->whereRaw('0 = 1');
        }

        $query->where('whatsapp_line_id', $line->id);

        if ($lookbackDays !== null) {
            $query->where('last_message_at', '>=', now()->subDays($this->normalizeLookbackDays($lookbackDays)));
        }

        $this->applyVisibleIdentity($query);
        $this->applyTeamMemberScope($query);

        return $query;
    }

    private function applyVisibleIdentity(Builder $query): void
    {
        $query->where(function (Builder $builder): void {
            // Drop placeholder / empty-identity chats (show up as "Unknown" in the UI).
            $builder
                ->where(function (Builder $phone): void {
                    $phone->whereNotNull('contact_phone')->where('contact_phone', '!=', '');
                })
                ->orWhere(function (Builder $named): void {
                    $named
                        ->whereNotNull('contact_name')
                        ->where('contact_name', '!=', '')
                        ->whereRaw('LOWER(contact_name) NOT IN (?, ?)', ['unknown', 'unknown user']);
                });
        });
    }

    public function resolveDefaultLine(): ?WhatsappLine
    {
        $assignedLineIds = $this->accessService->assignedLineIds();

        if ($assignedLineIds !== []) {
            return WhatsappLine::query()
                ->whereIn('id', $assignedLineIds)
                ->orderByDesc('is_default')
                ->orderBy('id')
                ->first();
        }

        return WhatsappLine::query()
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->first();
    }

    private function applySearch(Builder $query, string $search): void
    {
        $search = trim($search);

        $query->where(function (Builder $builder) use ($search): void {
            $builder->where('contact_name', 'like', '%'.$search.'%');

            foreach (PhoneNormalizer::lookupVariants($search) as $variant) {
                $builder->orWhere('contact_phone', 'like', '%'.$variant.'%');
            }

            $builder->orWhere('contact_phone', 'like', '%'.$search.'%');
        });
    }

    private function applyCursor(Builder $query, string $cursor): void
    {
        [$cursorAt, $cursorId] = InboxPresenter::decodeCursor($cursor);

        if ($cursorAt === null || $cursorId === null) {
            return;
        }

        // Compare against the formatted datetime string Laravel stores/reads, so
        // campaign bursts that share the same second still page via id tie-break.
        $cursorAtValue = $cursorAt->format('Y-m-d H:i:s');

        $query->where(function (Builder $builder) use ($cursorAtValue, $cursorId): void {
            $builder
                ->where('last_message_at', '<', $cursorAtValue)
                ->orWhere(function (Builder $nested) use ($cursorAtValue, $cursorId): void {
                    $nested
                        ->where('last_message_at', '=', $cursorAtValue)
                        ->where('id', '<', $cursorId);
                });
        });
    }

    private function applyMineScope(Builder $query): void
    {
        $userId = InboxActor::userId();
        $teamMemberId = InboxActor::teamMemberId();

        $query->where(function (Builder $builder) use ($userId, $teamMemberId): void {
            if ($userId !== null && $teamMemberId !== null) {
                $builder
                    ->where('assigned_user_id', $userId)
                    ->orWhere('assigned_team_member_id', $teamMemberId);

                return;
            }

            if ($userId !== null) {
                $builder->where('assigned_user_id', $userId);

                return;
            }

            if ($teamMemberId !== null) {
                $builder->where('assigned_team_member_id', $teamMemberId);

                return;
            }

            $builder->whereRaw('1 = 0');
        });
    }

    /**
     * @param  array{unassigned?: bool, user_id?: int, team_member_id?: int}  $assigneeFilter
     */
    private function applyAssigneeFilter(Builder $query, array $assigneeFilter): void
    {
        if (! empty($assigneeFilter['unassigned'])) {
            $query->whereNull('assigned_user_id')->whereNull('assigned_team_member_id');

            return;
        }

        if (isset($assigneeFilter['user_id'])) {
            $query->where('assigned_user_id', $assigneeFilter['user_id']);

            return;
        }

        if (isset($assigneeFilter['team_member_id'])) {
            $query->where('assigned_team_member_id', $assigneeFilter['team_member_id']);
        }
    }

    private function assigneeLabel(Conversation $conversation): ?string
    {
        if ($conversation->assignedTeamMember) {
            $member = $conversation->assignedTeamMember;

            return trim($member->first_name.' '.$member->last_name) ?: $member->email;
        }

        if ($conversation->assignedUser) {
            $user = $conversation->assignedUser;

            return trim((string) ($user->first_name ?: $user->name)) ?: null;
        }

        return null;
    }

    private function normalizeLookbackDays(?int $lookbackDays): int
    {
        $lookbackDays ??= (int) config('inbox.default_lookback_days', 7);
        $allowed = config('inbox.allowed_lookback_days', [1, 3, 7, 90, 180, 365]);

        if (! in_array($lookbackDays, $allowed, true)) {
            return (int) config('inbox.default_lookback_days', 7);
        }

        return $lookbackDays;
    }

    private function baseThreadQuery(
        WhatsappLine $line,
        Carbon $since,
        ?string $search,
        bool $unreadOnly,
        ?string $scope,
        ?array $assigneeFilter,
    ): Builder {
        $query = Conversation::query()
            ->where('whatsapp_line_id', $line->id)
            ->where('last_message_at', '>=', $since);

        $this->applyVisibleIdentity($query);

        return $query
            ->when(true, fn (Builder $builder) => $this->applyTeamMemberScope($builder))
            ->when($unreadOnly || $scope === 'unread', fn (Builder $builder) => $builder->where('unread_count', '>', 0))
            ->when($scope === 'mine', fn (Builder $builder) => $this->applyMineScope($builder))
            ->when($assigneeFilter !== null, fn (Builder $builder) => $this->applyAssigneeFilter($builder, $assigneeFilter))
            ->when(filled($search), fn (Builder $builder) => $this->applySearch($builder, (string) $search));
    }

    private function applyTeamMemberScope(Builder $query): void
    {
        $teamMemberId = InboxActor::teamMemberId();

        if ($teamMemberId === null) {
            return;
        }

        $query->where('assigned_team_member_id', $teamMemberId);

        $lineIds = $this->accessService->assignedLineIds();

        if ($lineIds !== []) {
            $query->whereIn('whatsapp_line_id', $lineIds);
        }
    }
}
