<?php

declare(strict_types=1);

namespace Core\Auth\Social;

/** A provider token could not be trusted or the provider is not configured; the message is safe to show. */
final class SocialLoginException extends \RuntimeException
{
    public function __construct(string $message, public readonly int $status = 401)
    {
        parent::__construct($message);
    }
}
