<?php

declare(strict_types=1);

namespace App\Domains\Audience\Services;

use App\Domains\Audience\Enums\ContactStatus;
use App\Domains\Audience\Models\ListField;
use App\Domains\Audience\Models\Segment;
use App\Models\Contact;
use App\Models\MailList;
use App\Models\SignupForm;
use App\Support\ListingSort;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

class MailListService
{
    /**
     * Paginated list of mail lists with contact counts.
     */
    public function index(
        ?string $search = null,
        int $perPage = 15,
        string $sort = 'created_at',
        string $direction = 'desc',
    ): LengthAwarePaginator {
        $query = MailList::query()
            ->when($search, fn ($q) => $q->where('name', 'LIKE', "%{$search}%"))
            ->withCount([
                'contacts',
                'contacts as subscribed_count' => fn ($q) => $q->where('status', ContactStatus::Subscribed),
                'contacts as unsubscribed_count' => fn ($q) => $q->where('status', ContactStatus::Unsubscribed),
                'contacts as blacklisted_count' => fn ($q) => $q->where('status', ContactStatus::Blacklisted),
            ]);

        ListingSort::apply($query, $sort, $direction, [
            'created_at' => 'created_at',
            'name' => 'name',
        ], 'created_at');

        return $query->paginate($perPage)->withQueryString();
    }

    /**
     * Create a new mail list.
     */
    public function store(array $data): MailList
    {
        $mailList = MailList::query()->create($data);

        // Legacy parity: every list gets default protected system fields.
        app(ListFieldService::class)->ensureDefaultFields($mailList);

        return $mailList;
    }

    /**
     * Update a mail list.
     */
    public function update(MailList $mailList, array $data): MailList
    {
        $mailList->update($data);

        return $mailList->fresh();
    }

    /**
     * Soft-delete a mail list.
     */
    public function destroy(MailList $mailList): void
    {
        $mailList->delete();
    }

    /**
     * Duplicate a list with fields, contacts (and tags), and segments — like campaign/template copy.
     */
    public function duplicate(MailList $mailList): MailList
    {
        return DB::transaction(function () use ($mailList): MailList {
            $mailList->loadMissing([
                'listFields.options',
                'segments',
            ]);

            $clone = $mailList->replicate(['uuid']);
            $clone->name = $this->uniqueCopyName((string) $mailList->name);
            $clone->save();

            app(ListFieldService::class)->ensureDefaultFields($clone);

            $existingTags = ListField::query()
                ->where('mail_list_id', $clone->id)
                ->pluck('id', 'tag');

            foreach ($mailList->listFields as $field) {
                $tag = (string) ($field->tag ?? '');
                if ($tag !== '' && $existingTags->has($tag)) {
                    continue;
                }

                $fieldCopy = $field->replicate(['uuid', 'mail_list_id']);
                $fieldCopy->mail_list_id = $clone->id;
                $fieldCopy->save();

                foreach ($field->options as $option) {
                    $optionCopy = $option->replicate(['uuid', 'list_field_id']);
                    $optionCopy->list_field_id = $fieldCopy->id;
                    $optionCopy->save();
                }
            }

            $mailList->contacts()
                ->with('tags')
                ->orderBy('id')
                ->chunkById(200, function ($contacts) use ($clone): void {
                    foreach ($contacts as $contact) {
                        /** @var Contact $contact */
                        $contactCopy = $contact->replicate(['uuid', 'mail_list_id']);
                        $contactCopy->mail_list_id = $clone->id;
                        $contactCopy->save();

                        $tagNames = $contact->tags
                            ->pluck('name')
                            ->map(fn ($name): string => trim((string) $name))
                            ->filter()
                            ->values()
                            ->all();

                        if ($tagNames !== []) {
                            $contactCopy->syncTags($tagNames);
                        }
                    }
                });

            foreach ($mailList->segments as $segment) {
                /** @var Segment $segment */
                $segmentCopy = $segment->replicate(['uuid', 'mail_list_id']);
                $segmentCopy->mail_list_id = $clone->id;
                $segmentCopy->save();
            }

            return $clone->refresh();
        });
    }

    private function uniqueCopyName(string $base): string
    {
        $base = trim($base) !== '' ? trim($base) : 'List';
        $name = $base.' (Copy)';
        $i = 2;

        while (MailList::query()->where('name', $name)->exists()) {
            $name = $base.' (Copy '.$i.')';
            $i++;
        }

        return $name;
    }

    /**
     * Overview stats for a single mail list (or global if null).
     *
     * @return array{subscriber_count: int, subscribed_count: int, unsubscribed_count: int, active_percent: float, form_count: int, blacklisted_count: int}
     */
    public function overview(?MailList $mailList = null): array
    {
        $contactsQuery = $mailList
            ? $mailList->contacts()
            : Contact::query();

        $subscriberCount = (clone $contactsQuery)->count();
        $subscribedCount = (clone $contactsQuery)->where('status', ContactStatus::Subscribed)->count();
        $unsubscribedCount = (clone $contactsQuery)->where('status', ContactStatus::Unsubscribed)->count();
        $blacklistedCount = (clone $contactsQuery)->where('status', ContactStatus::Blacklisted)->count();
        $activePercent = $subscriberCount > 0 ? round(($subscribedCount / $subscriberCount) * 100, 2) : 0.0;
        $formCount = SignupForm::query()
            ->when($mailList, fn ($q) => $q->where('list_id', $mailList->id))
            ->count();

        return [
            'subscriber_count' => $subscriberCount,
            'subscribed_count' => $subscribedCount,
            'unsubscribed_count' => $unsubscribedCount,
            'active_percent' => $activePercent,
            'form_count' => $formCount,
            'blacklisted_count' => $blacklistedCount,
        ];
    }

    /**
     * Growth chart data - 16 months of total/unsubscribed counts.
     *
     * @return array{columns: list<string>, total: list<int>, unsubscribed: list<int>}
     */
    public function growthChart(?MailList $mailList = null): array
    {
        $contactsTable = (new Contact())->getTable();
        $baseQuery = Contact::query()
            ->when($mailList, fn ($q) => $q->where('mail_list_id', $mailList->id));

        $columns = [];
        $total = [];
        $unsubscribed = [];

        for ($i = 15; $i >= 0; $i--) {
            $monthEnd = now()->subMonths($i)->endOfMonth();
            $columns[] = $monthEnd->format('y M');

            $total[] = (clone $baseQuery)
                ->where('created_at', '<=', $monthEnd)
                ->count();

            $unsubscribed[] = (clone $baseQuery)
                ->where('status', ContactStatus::Unsubscribed)
                ->where('created_at', '<=', $monthEnd)
                ->count();
        }

        return compact('columns', 'total', 'unsubscribed');
    }

    /**
     * Statistics chart - breakdown by status.
     *
     * @return list<array{value: int, name: string}>
     */
    public function statisticsChart(?MailList $mailList = null): array
    {
        $contactsQuery = $mailList
            ? $mailList->contacts()
            : Contact::query();

        $data = [];

        $subscribed = (clone $contactsQuery)->where('status', ContactStatus::Subscribed)->count();
        if ($subscribed > 0) {
            $data[] = ['value' => $subscribed, 'name' => 'Subscribed'];
        }

        $unsubscribed = (clone $contactsQuery)->where('status', ContactStatus::Unsubscribed)->count();
        if ($unsubscribed > 0) {
            $data[] = ['value' => $unsubscribed, 'name' => 'Unsubscribed'];
        }

        $blacklisted = (clone $contactsQuery)->where('status', ContactStatus::Blacklisted)->count();
        if ($blacklisted > 0) {
            $data[] = ['value' => $blacklisted, 'name' => 'Blacklisted'];
        }

        $spamReported = (clone $contactsQuery)->where('status', ContactStatus::SpamReported)->count();
        if ($spamReported > 0) {
            $data[] = ['value' => $spamReported, 'name' => 'Spam Reported'];
        }

        return $data;
    }
}
