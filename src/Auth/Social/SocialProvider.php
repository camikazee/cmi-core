<?php

declare(strict_types=1);

namespace Core\Auth\Social;

/** Identity providers whose OpenID Connect ID tokens the package can verify. */
enum SocialProvider: string
{
    case Google = 'google';
    case Apple = 'apple';

    public function label(): string
    {
        return match ($this) {
            self::Google => 'Google',
            self::Apple => 'Apple',
        };
    }

    public function jwksUrl(): string
    {
        return match ($this) {
            self::Google => 'https://www.googleapis.com/oauth2/v3/certs',
            self::Apple => 'https://appleid.apple.com/auth/keys',
        };
    }

    /** @return list<string> */
    public function issuers(): array
    {
        return match ($this) {
            self::Google => ['accounts.google.com', 'https://accounts.google.com'],
            self::Apple => ['https://appleid.apple.com'],
        };
    }

    /** Apple requires a server-issued, single-use nonce bound into the token (replay protection). */
    public function requiresNonce(): bool
    {
        return $this === self::Apple;
    }
}
