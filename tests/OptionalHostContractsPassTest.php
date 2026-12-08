<?php

declare(strict_types=1);

namespace Core\Tests;

use Core\Audit\Contract\AuditPersisterInterface;
use Core\Audit\Service\AuditLogger;
use Core\Auth\Social\AppleLoginChallenge;
use Core\Auth\Social\SocialIdentityVerifier;
use Core\Command\SeedDictionariesCommand;
use Core\DependencyInjection\Compiler\OptionalHostContractsPass;
use Core\Dictionary\DictionarySeederRunner;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\Lock\LockFactory;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class OptionalHostContractsPassTest extends TestCase
{
    public function testRemovesFeaturesWhoseHostContractIsMissing(): void
    {
        $container = $this->containerWithFeatureServices();

        (new OptionalHostContractsPass())->process($container);

        self::assertFalse($container->has(AuditLogger::class));
        self::assertFalse($container->has(DictionarySeederRunner::class));
        self::assertFalse($container->has(SeedDictionariesCommand::class));
    }

    public function testKeepsFeaturesWhoseHostContractIsBound(): void
    {
        $container = $this->containerWithFeatureServices();
        $container->setDefinition('app.audit_persister', new Definition(InMemoryAuditPersister::class));
        $container->setAlias(AuditPersisterInterface::class, 'app.audit_persister');

        (new OptionalHostContractsPass())->process($container);

        self::assertTrue($container->has(AuditLogger::class));
        self::assertFalse($container->has(DictionarySeederRunner::class));
    }

    public function testSocialLoginNeedsTheHostsHttpClientCacheAndLocks(): void
    {
        $container = $this->containerWithFeatureServices();
        $container->setDefinition(SocialIdentityVerifier::class, new Definition(SocialIdentityVerifier::class));
        $container->setDefinition(AppleLoginChallenge::class, new Definition(AppleLoginChallenge::class));
        $container->setDefinition('cache.app', new Definition(\stdClass::class));
        $container->setDefinition(HttpClientInterface::class, new Definition(\stdClass::class));
        $container->setAlias('core.social.http_client', HttpClientInterface::class);

        (new OptionalHostContractsPass())->process($container);

        self::assertTrue($container->has(SocialIdentityVerifier::class), 'Google sign-in works without locks');
        self::assertFalse($container->has(AppleLoginChallenge::class), 'Apple nonce store needs the lock component');

        $container->setDefinition(AppleLoginChallenge::class, new Definition(AppleLoginChallenge::class));
        $container->setDefinition(LockFactory::class, new Definition(\stdClass::class));
        $container->removeDefinition(HttpClientInterface::class);
        (new OptionalHostContractsPass())->process($container);

        self::assertFalse($container->has(SocialIdentityVerifier::class), 'Token verification needs an HTTP client');
        self::assertFalse($container->hasAlias('core.social.http_client'), 'No alias left pointing at a missing client');
        self::assertTrue($container->has(AppleLoginChallenge::class));
    }

    private function containerWithFeatureServices(): ContainerBuilder
    {
        $container = new ContainerBuilder();
        foreach (OptionalHostContractsPass::FEATURES as $services) {
            foreach ($services as $service) {
                $container->setDefinition($service, new Definition($service));
            }
        }

        return $container;
    }
}
