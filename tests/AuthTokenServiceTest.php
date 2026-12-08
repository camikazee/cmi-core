<?php

declare(strict_types=1);

namespace Core\Tests;

use Core\Auth\RefreshTokenIssuerInterface;
use Core\Auth\Service\AuthTokenService;
use Core\Auth\TokenIssuerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Core\User\UserInterface;

final class AuthTokenServiceTest extends TestCase
{
    public function testPayloadCarriesOnlyTheAccessTokenWithoutRefreshIssuer(): void
    {
        $service = new AuthTokenService(new FixedTokenIssuer('access'));

        self::assertSame(['token' => 'access'], $service->payloadFor(new InMemoryUser('ala@example.test', null)));
    }

    public function testPayloadCarriesARefreshTokenIssuedForTheSameUser(): void
    {
        $refresh = new RecordingRefreshTokenIssuer();
        $service = new AuthTokenService(new FixedTokenIssuer('access'), $refresh);
        $user = new InMemoryUser('ala@example.test', null);

        self::assertSame(['token' => 'access', 'refresh_token' => 'refresh-1'], $service->payloadFor($user));
        self::assertSame([$user], $refresh->users);
    }
}

final class FixedTokenIssuer implements TokenIssuerInterface
{
    public function __construct(private readonly string $token)
    {
    }

    public function issue(UserInterface $user): string
    {
        return $this->token;
    }
}

final class RecordingRefreshTokenIssuer implements RefreshTokenIssuerInterface
{
    /** @var list<UserInterface> */
    public array $users = [];

    public function issue(UserInterface $user): string
    {
        $this->users[] = $user;

        return 'refresh-' . count($this->users);
    }
}
