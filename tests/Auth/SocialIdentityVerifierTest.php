<?php

declare(strict_types=1);

namespace Core\Tests\Auth;

use Core\Auth\Social\AppleLoginChallenge;
use Core\Auth\Social\SocialIdentityVerifier;
use Core\Auth\Social\SocialLoginException;
use Core\Auth\Social\SocialProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

final class SocialIdentityVerifierTest extends TestCase
{
    private const GOOGLE_AUDIENCE = 'web-client.apps.googleusercontent.com';
    private const APPLE_AUDIENCE = 'pl.example.app';

    private static \OpenSSLAsymmetricKey $key;
    private static \OpenSSLAsymmetricKey $foreignKey;
    private int $jwksRequests = 0;
    private ArrayAdapter $cache;
    private AppleLoginChallenge $challenge;

    public static function setUpBeforeClass(): void
    {
        self::$key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        self::$foreignKey = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    }

    protected function setUp(): void
    {
        $this->cache = new ArrayAdapter();
        $this->challenge = new AppleLoginChallenge($this->cache, new LockFactory(new InMemoryStore()));
    }

    public function testAcceptsAGoogleTokenSignedByAPublishedKey(): void
    {
        $identity = $this->verifier()->verify(SocialProvider::Google, $this->token(self::googleClaims(['email' => 'Ala@Example.TEST'])));

        self::assertSame(SocialProvider::Google, $identity->provider);
        self::assertSame('google-sub-1', $identity->subject);
        self::assertSame('ala@example.test', $identity->email);
        self::assertFalse($identity->privateRelay);
    }

    public function testCachesKeysAndRefreshesOnceForAnUnknownKeyId(): void
    {
        $verifier = $this->verifier();
        $verifier->verify(SocialProvider::Google, $this->token(self::googleClaims()));
        $verifier->verify(SocialProvider::Google, $this->token(self::googleClaims()));
        self::assertSame(1, $this->jwksRequests);

        try {
            $verifier->verify(SocialProvider::Google, $this->token(self::googleClaims(), kid: 'rotated-away'));
            self::fail('Unknown key accepted');
        } catch (SocialLoginException) {
            self::assertSame(2, $this->jwksRequests);
        }
    }

    /** @return iterable<string, array{0: array<string,mixed>, 1?: bool}> */
    public static function untrustedGoogleTokens(): iterable
    {
        yield 'other audience' => [self::googleClaims(['aud' => 'someone-else'])];
        yield 'other issuer' => [self::googleClaims(['iss' => 'https://evil.example'])];
        yield 'expired' => [self::googleClaims(['exp' => time() - 120])];
        yield 'issued in the future' => [self::googleClaims(['iat' => time() + 600])];
        yield 'unverified e-mail' => [self::googleClaims(['email_verified' => false])];
        yield 'no e-mail' => [self::googleClaims(['email' => null])];
        yield 'no subject' => [self::googleClaims(['sub' => ''])];
        yield 'foreign signature' => [self::googleClaims(), true];
    }

    /** @param array<string,mixed> $claims */
    #[DataProvider('untrustedGoogleTokens')]
    public function testRejectsUntrustedGoogleTokens(array $claims, bool $foreignSignature = false): void
    {
        $this->expectException(SocialLoginException::class);
        $this->verifier()->verify(SocialProvider::Google, $this->token($claims, $foreignSignature ? self::$foreignKey : null));
    }

    public function testRejectsAlgorithmOtherThanRs256(): void
    {
        $this->expectException(SocialLoginException::class);
        $this->verifier()->verify(SocialProvider::Google, $this->token(self::googleClaims(), alg: 'none'));
    }

    public function testProviderWithoutClientIdsFailsClosed(): void
    {
        $verifier = new SocialIdentityVerifier($this->http(), $this->cache, '', self::APPLE_AUDIENCE, $this->challenge);
        self::assertSame([SocialProvider::Apple], $verifier->enabledProviders());

        try {
            $verifier->verify(SocialProvider::Google, $this->token(self::googleClaims()));
            self::fail('Unconfigured provider accepted a token');
        } catch (SocialLoginException $e) {
            self::assertSame(503, $e->status);
            self::assertSame(0, $this->jwksRequests);
        }
    }

    public function testAppleIsDisabledWithoutANonceStore(): void
    {
        $verifier = new SocialIdentityVerifier($this->http(), $this->cache, self::GOOGLE_AUDIENCE, self::APPLE_AUDIENCE);

        self::assertFalse($verifier->isEnabled(SocialProvider::Apple));
    }

    public function testAcceptsAppleTokenBoundToAnIssuedNonceExactlyOnce(): void
    {
        $nonce = $this->challenge->issue();
        $token = $this->token(self::appleClaims(['nonce' => $nonce, 'is_private_email' => 'true', 'email' => 'x1@privaterelay.appleid.com']));

        $identity = $this->verifier()->verify(SocialProvider::Apple, $token, $nonce);
        self::assertSame('apple-sub-1', $identity->subject);
        self::assertTrue($identity->privateRelay);

        $this->expectException(SocialLoginException::class);
        $this->verifier()->verify(SocialProvider::Apple, $token, $nonce);
    }

    public function testAcceptsAppleNonceSentAsItsSha256(): void
    {
        $nonce = $this->challenge->issue();

        $identity = $this->verifier()->verify(SocialProvider::Apple, $this->token(self::appleClaims(['nonce' => hash('sha256', $nonce)])), $nonce);

        self::assertSame('apple-sub-1', $identity->subject);
    }

    public function testRejectsAppleTokenWithANonceTheServerNeverIssued(): void
    {
        $forged = str_repeat('a', 64);

        $this->expectException(SocialLoginException::class);
        $this->verifier()->verify(SocialProvider::Apple, $this->token(self::appleClaims(['nonce' => $forged])), $forged);
    }

    public function testRejectsAppleTokenForADifferentNonce(): void
    {
        $issued = $this->challenge->issue();

        $this->expectException(SocialLoginException::class);
        $this->verifier()->verify(SocialProvider::Apple, $this->token(self::appleClaims(['nonce' => $this->challenge->issue()])), $issued);
    }

    private function verifier(): SocialIdentityVerifier
    {
        return new SocialIdentityVerifier($this->http(), $this->cache, ' ' . self::GOOGLE_AUDIENCE . ', ios-client ', self::APPLE_AUDIENCE, $this->challenge);
    }

    private function http(): MockHttpClient
    {
        return new MockHttpClient(function (): MockResponse {
            ++$this->jwksRequests;
            $details = openssl_pkey_get_details(self::$key)['rsa'];
            $b64 = static fn (string $v): string => rtrim(strtr(base64_encode($v), '+/', '-_'), '=');

            return new MockResponse(json_encode(['keys' => [['kty' => 'RSA', 'kid' => 'key-1', 'alg' => 'RS256', 'n' => $b64($details['n']), 'e' => $b64($details['e'])]]]));
        });
    }

    /** @param array<string,mixed> $claims */
    private function token(array $claims, ?\OpenSSLAsymmetricKey $key = null, string $kid = 'key-1', string $alg = 'RS256'): string
    {
        $b64 = static fn (string $v): string => rtrim(strtr(base64_encode($v), '+/', '-_'), '=');
        $signingInput = $b64(json_encode(['alg' => $alg, 'kid' => $kid, 'typ' => 'JWT'])) . '.' . $b64(json_encode(array_filter($claims, static fn ($v) => $v !== null)));
        openssl_sign($signingInput, $signature, $key ?? self::$key, OPENSSL_ALGO_SHA256);

        return $signingInput . '.' . $b64($signature);
    }

    /** @param array<string,mixed> $overrides @return array<string,mixed> */
    private static function googleClaims(array $overrides = []): array
    {
        return $overrides + ['iss' => 'https://accounts.google.com', 'aud' => self::GOOGLE_AUDIENCE, 'sub' => 'google-sub-1', 'email' => 'ala@example.test', 'email_verified' => true, 'iat' => time(), 'exp' => time() + 600];
    }

    /** @param array<string,mixed> $overrides @return array<string,mixed> */
    private static function appleClaims(array $overrides = []): array
    {
        return $overrides + ['iss' => 'https://appleid.apple.com', 'aud' => self::APPLE_AUDIENCE, 'sub' => 'apple-sub-1', 'email' => 'ala@example.test', 'email_verified' => 'true', 'iat' => time(), 'exp' => time() + 600];
    }
}
