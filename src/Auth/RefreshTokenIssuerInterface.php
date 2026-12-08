<?php

declare(strict_types=1);

namespace Core\Auth;

use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Host adapter that issues and persists a refresh token for a user (for example through
 * gesdinet/jwt-refresh-token-bundle). Optional: without a binding, token payloads carry the access token only.
 */
interface RefreshTokenIssuerInterface
{
    public function issue(UserInterface $user): string;
}
