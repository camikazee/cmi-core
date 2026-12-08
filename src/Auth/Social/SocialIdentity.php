<?php

declare(strict_types=1);

namespace Core\Auth\Social;

/**
 * Identity proven by a verified provider ID token. `subject` is the provider's stable user id and is the
 * key to link an account; `email` is lower-cased and verified by the provider. `privateRelay` marks an
 * Apple "Hide My Email" address (mail reaches the user only from a sender domain registered with Apple).
 */
final readonly class SocialIdentity
{
    public function __construct(
        public SocialProvider $provider,
        public string $subject,
        public string $email,
        public bool $privateRelay = false,
    ) {
    }
}
