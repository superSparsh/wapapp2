<?php

declare(strict_types=1);

namespace App\Domains\Auth\Exceptions;

use RuntimeException;

class AccountInactiveException extends RuntimeException
{
    public static function make(): self
    {
        return new self('Your account is inactive. Please contact support.');
    }

    public static function suspended(): self
    {
        return new self('Your account has been suspended. Please contact support.');
    }

    public static function expired(): self
    {
        return new self('Your account has expired. Please renew your plan or contact support.');
    }
}
