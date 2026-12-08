<?php

declare(strict_types=1);

namespace Core\Auth\Service;

use Core\Auth\RefreshTokenIssuerInterface;
use Core\Auth\TokenIssuerInterface;
use Symfony\Component\Security\Core\User\UserInterface;

final class AuthTokenService
{
    public function __construct(
        private readonly TokenIssuerInterface $tokenIssuer,
        private readonly ?RefreshTokenIssuerInterface $refreshTokenIssuer = null,
    ) {
    }

    /**
     * Session payload in the same shape as the login response. When the host binds a refresh token issuer,
     * the payload also carries `refresh_token`, so a session started by registration confirmation or a
     * password reset survives the access token's expiry like a session started by login.
     *
     * @return array{token:string, refresh_token?:string}
     */
    public function payloadFor(UserInterface $user): array
    {
        $payload = [
            'token' => $this->tokenIssuer->issue($user),
        ];
        if ($this->refreshTokenIssuer !== null) {
            $payload['refresh_token'] = $this->refreshTokenIssuer->issue($user);
        }

        return $payload;
    }
}
