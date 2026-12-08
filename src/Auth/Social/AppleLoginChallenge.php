<?php

declare(strict_types=1);

namespace Core\Auth\Social;

use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * Server-issued, single-use nonce for Sign in with Apple. The app passes it to Apple, Apple signs it into
 * the ID token and the server consumes it exactly once, so a captured token cannot be replayed.
 */
final class AppleLoginChallenge
{
    private const TTL_SECONDS = 300;

    public function __construct(
        private readonly CacheItemPoolInterface $cache,
        private readonly LockFactory $lockFactory,
    ) {
    }

    public function issue(): string
    {
        $nonce = bin2hex(random_bytes(32));
        $item = $this->cache->getItem($this->key($nonce));
        $item->set(true)->expiresAfter(self::TTL_SECONDS);
        if (!$this->cache->save($item)) {
            throw new SocialLoginException('Logowanie przez Apple jest chwilowo niedostępne.', 503);
        }

        return $nonce;
    }

    public function consume(string $nonce): void
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $nonce)) {
            throw new SocialLoginException('Rozpocznij logowanie przez Apple ponownie.');
        }
        $key = $this->key($nonce);
        $lock = $this->lockFactory->createLock($key, 30);
        if (!$lock->acquire()) {
            throw new SocialLoginException('Logowanie przez Apple jest już przetwarzane.', 409);
        }
        try {
            if (!$this->cache->getItem($key)->isHit()) {
                throw new SocialLoginException('Próba logowania wygasła lub została już użyta. Spróbuj ponownie.');
            }
            if (!$this->cache->deleteItem($key)) {
                throw new SocialLoginException('Logowanie przez Apple jest chwilowo niedostępne.', 503);
            }
        } finally {
            $lock->release();
        }
    }

    private function key(string $nonce): string
    {
        return 'core_apple_login_' . hash('sha256', $nonce);
    }
}
