<?php

declare(strict_types=1);

namespace App\Domains\Inbox\Exceptions;

use RuntimeException;

/**
 * Raised when a remote inbound media URL cannot be downloaded.
 * Permanent statuses (403/404/…) must not be retried in a loop.
 */
final class InboundMediaDownloadException extends RuntimeException
{
    /** @var list<int> */
    public const PERMANENT_STATUSES = [401, 403, 404, 410, 451];

    public function __construct(
        string $message,
        public readonly int $status,
    ) {
        parent::__construct($message, $status);
    }

    public function isPermanent(): bool
    {
        return in_array($this->status, self::PERMANENT_STATUSES, true);
    }
}
