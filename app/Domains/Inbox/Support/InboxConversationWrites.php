<?php

declare(strict_types=1);

namespace App\Domains\Inbox\Support;

use App\Models\Conversation;
use Illuminate\Support\Facades\DB;

/**
 * Serializes conversation row writes and retries MySQL deadlocks (1213 / 40001).
 */
final class InboxConversationWrites
{
    public const TRANSACTION_ATTEMPTS = 5;

    public static function transaction(callable $callback): mixed
    {
        return DB::transaction($callback, self::TRANSACTION_ATTEMPTS);
    }

    public static function lock(Conversation $conversation): Conversation
    {
        $locked = Conversation::query()
            ->whereKey($conversation->id)
            ->lockForUpdate()
            ->first();

        abort_if($locked === null, 404, 'Conversation not found.');

        $conversation->setRawAttributes($locked->getAttributes());
        $conversation->syncOriginal();
        $conversation->exists = true;

        return $conversation;
    }

    /**
     * @param  array<int, int|string>  $conversationIds
     */
    public static function lockMany(array $conversationIds): void
    {
        $ids = array_values(array_unique(array_map('intval', $conversationIds)));
        sort($ids, SORT_NUMERIC);

        if ($ids === []) {
            return;
        }

        Conversation::query()
            ->whereIn('id', $ids)
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id']);
    }
}
