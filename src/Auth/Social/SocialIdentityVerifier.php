<?php

declare(strict_types=1);

namespace Core\Auth\Social;

use Psr\Cache\CacheItemPoolInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Verifies a provider ID token server-side: RS256 signature against the provider's published JWKS,
 * issuer, audience (our OAuth client IDs), expiry, a verified e-mail and, for Apple, the single-use
 * nonce issued by {@see AppleLoginChallenge}. The client never asserts an identity on its own.
 *
 * Fails closed: a provider without configured client IDs rejects every token with 503.
 */
final class SocialIdentityVerifier
{
    private const LEEWAY_SECONDS = 60;

    /** @var array<string, list<string>> provider => accepted audiences */
    private readonly array $clientIds;

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly CacheItemPoolInterface $cache,
        string $googleClientIds = '',
        string $appleClientIds = '',
        private readonly ?AppleLoginChallenge $appleChallenge = null,
    ) {
        $this->clientIds = [
            SocialProvider::Google->value => self::list($googleClientIds),
            SocialProvider::Apple->value => self::list($appleClientIds),
        ];
    }

    public function isEnabled(SocialProvider $provider): bool
    {
        return $this->clientIds[$provider->value] !== []
            && (!$provider->requiresNonce() || $this->appleChallenge !== null);
    }

    /** @return list<SocialProvider> */
    public function enabledProviders(): array
    {
        return array_values(array_filter(SocialProvider::cases(), $this->isEnabled(...)));
    }

    public function verify(SocialProvider $provider, string $idToken, ?string $nonce = null): SocialIdentity
    {
        $label = $provider->label();
        if (!$this->isEnabled($provider)) {
            throw new SocialLoginException(sprintf('Logowanie przez %s nie jest skonfigurowane.', $label), 503);
        }
        $invalid = sprintf('Nieprawidłowy token %s.', $label);

        $parts = explode('.', trim($idToken));
        if (\count($parts) !== 3) {
            throw new SocialLoginException($invalid);
        }
        [$headerB64, $payloadB64, $signatureB64] = $parts;

        $header = $this->decodeJson($headerB64, $invalid);
        if (($header['alg'] ?? null) !== 'RS256' || !\is_string($header['kid'] ?? null)) {
            throw new SocialLoginException($invalid);
        }
        $signature = self::b64UrlDecode($signatureB64);
        $publicKey = $this->publicKeyFor($provider, $header['kid']);
        if ($signature === '' || openssl_verify($headerB64 . '.' . $payloadB64, $signature, $publicKey, OPENSSL_ALGO_SHA256) !== 1) {
            throw new SocialLoginException(sprintf('Nieprawidłowy podpis tokenu %s.', $label));
        }

        $claims = $this->decodeJson($payloadB64, $invalid);
        $now = time();
        if (!\in_array($claims['iss'] ?? null, $provider->issuers(), true)) {
            throw new SocialLoginException(sprintf('Token nie pochodzi od %s.', $label));
        }
        $aud = $claims['aud'] ?? null;
        if (!\is_string($aud) || !\in_array($aud, $this->clientIds[$provider->value], true)) {
            throw new SocialLoginException(sprintf('Token %s wydano dla innej aplikacji.', $label));
        }
        $exp = $claims['exp'] ?? null;
        if (!\is_int($exp) || $exp + self::LEEWAY_SECONDS < $now) {
            throw new SocialLoginException(sprintf('Token %s wygasł. Zaloguj się ponownie.', $label));
        }
        $iat = $claims['iat'] ?? null;
        if (\is_int($iat) && $iat - self::LEEWAY_SECONDS > $now) {
            throw new SocialLoginException($invalid);
        }
        $subject = $claims['sub'] ?? null;
        if (!\is_string($subject) || $subject === '' || \strlen($subject) > 255) {
            throw new SocialLoginException($invalid);
        }
        $email = $claims['email'] ?? null;
        if (!\is_string($email) || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new SocialLoginException(sprintf('Konto %s nie udostępniło adresu e-mail.', $label));
        }
        if (!self::isTrue($claims['email_verified'] ?? false)) {
            throw new SocialLoginException(sprintf('Adres e-mail konta %s nie jest zweryfikowany.', $label));
        }

        if ($provider->requiresNonce()) {
            $claimed = $claims['nonce'] ?? null;
            // Clients either pass the raw nonce or its SHA-256 (Firebase style); both bind the same challenge.
            if ($nonce === null || $nonce === '' || !\is_string($claimed)
                || (!hash_equals($nonce, $claimed) && !hash_equals(hash('sha256', $nonce), $claimed))) {
                throw new SocialLoginException(sprintf('Nieprawidłowa próba logowania %s. Spróbuj ponownie.', $label));
            }
            \assert($this->appleChallenge !== null);
            $this->appleChallenge->consume($nonce);
        }

        return new SocialIdentity(
            $provider,
            $subject,
            mb_strtolower($email),
            $provider === SocialProvider::Apple && self::isTrue($claims['is_private_email'] ?? false),
        );
    }

    private function publicKeyFor(SocialProvider $provider, string $kid): \OpenSSLAsymmetricKey
    {
        $keys = $this->jwks($provider, false);
        if (!isset($keys[$kid])) {
            // Providers rotate keys; refresh once before giving up.
            $keys = $this->jwks($provider, true);
        }
        if (!isset($keys[$kid])) {
            throw new SocialLoginException(sprintf('Nieznany klucz podpisu tokenu %s.', $provider->label()));
        }
        $key = openssl_pkey_get_public($keys[$kid]);
        if ($key === false) {
            throw new SocialLoginException(sprintf('Nieprawidłowy klucz podpisu %s.', $provider->label()), 502);
        }

        return $key;
    }

    /** @return array<string,string> kid => PEM public key */
    private function jwks(SocialProvider $provider, bool $forceRefresh): array
    {
        $item = $this->cache->getItem('core_social_jwks_' . $provider->value);
        if (!$forceRefresh && $item->isHit()) {
            /** @var array<string,string> $cached */
            $cached = $item->get();

            return $cached;
        }
        $unavailable = sprintf('Nie udało się pobrać kluczy %s. Spróbuj za chwilę.', $provider->label());
        try {
            $response = $this->httpClient->request('GET', $provider->jwksUrl(), ['timeout' => 5]);
            $status = $response->getStatusCode();
            $content = $response->getContent(false);
            $data = json_decode($content, true, flags: JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            throw new SocialLoginException($unavailable, 502);
        }
        if ($status !== 200 || !\is_array($data)) {
            throw new SocialLoginException($unavailable, 502);
        }

        $pems = [];
        foreach (\is_array($data['keys'] ?? null) ? $data['keys'] : [] as $jwk) {
            if (!\is_array($jwk) || ($jwk['kty'] ?? null) !== 'RSA' || !\is_string($jwk['kid'] ?? null)
                || !\is_string($jwk['n'] ?? null) || !\is_string($jwk['e'] ?? null)) {
                continue;
            }
            $pems[$jwk['kid']] = self::rsaJwkToPem($jwk['n'], $jwk['e']);
        }
        if ($pems === []) {
            throw new SocialLoginException($unavailable, 502);
        }
        $item->set($pems);
        $item->expiresAfter(3600);
        $this->cache->save($item);

        return $pems;
    }

    /** Build a PEM SubjectPublicKeyInfo from base64url-encoded RSA modulus and exponent. */
    public static function rsaJwkToPem(string $n, string $e): string
    {
        $integer = static function (string $bytes): string {
            $bytes = ltrim($bytes, "\x00");
            if ($bytes === '' || (\ord($bytes[0]) & 0x80)) {
                $bytes = "\x00" . $bytes;
            }

            return "\x02" . self::derLength(\strlen($bytes)) . $bytes;
        };
        $rsaPublicKey = $integer(self::b64UrlDecode($n)) . $integer(self::b64UrlDecode($e));
        $rsaPublicKey = "\x30" . self::derLength(\strlen($rsaPublicKey)) . $rsaPublicKey;
        // AlgorithmIdentifier: rsaEncryption OID + NULL
        $algorithm = "\x30\x0d\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01\x05\x00";
        $bitString = "\x03" . self::derLength(\strlen($rsaPublicKey) + 1) . "\x00" . $rsaPublicKey;
        $spki = "\x30" . self::derLength(\strlen($algorithm) + \strlen($bitString)) . $algorithm . $bitString;

        return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($spki), 64, "\n") . "-----END PUBLIC KEY-----\n";
    }

    private static function derLength(int $length): string
    {
        if ($length < 0x80) {
            return \chr($length);
        }
        $bytes = ltrim(pack('N', $length), "\x00");

        return \chr(0x80 | \strlen($bytes)) . $bytes;
    }

    /** @return array<string,mixed> */
    private function decodeJson(string $segment, string $invalid): array
    {
        try {
            $data = json_decode(self::b64UrlDecode($segment), true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new SocialLoginException($invalid);
        }
        if (!\is_array($data)) {
            throw new SocialLoginException($invalid);
        }

        /** @var array<string,mixed> $data */
        return $data;
    }

    private static function b64UrlDecode(string $value): string
    {
        $decoded = base64_decode(strtr($value, '-_', '+/'), true);

        return $decoded === false ? '' : $decoded;
    }

    private static function isTrue(mixed $value): bool
    {
        return $value === true || $value === 'true';
    }

    /** @return list<string> */
    private static function list(string $value): array
    {
        return array_values(array_filter(array_map('trim', explode(',', $value)), static fn (string $id): bool => $id !== ''));
    }
}
