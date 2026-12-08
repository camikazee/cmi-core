<?php

declare(strict_types=1);

namespace Core\Tests;

use Core\Auth\Social\SocialIdentityVerifier;
use Core\DependencyInjection\CoreExtension;
use Core\Scheduler\SchedulerRunListenerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;

final class CoreExtensionTest extends TestCase
{
    public function testHostRunListenersAreAutoconfigured(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', 'prod');

        (new CoreExtension())->load([], $container);

        $autoconfigured = $container->getAutoconfiguredInstanceof();
        self::assertArrayHasKey(SchedulerRunListenerInterface::class, $autoconfigured);
        self::assertArrayHasKey('core.scheduler.run_listener', $autoconfigured[SchedulerRunListenerInterface::class]->getTags());
    }

    public function testSocialClientIdsFromHostConfigReachTheVerifierAsEnvVariables(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', 'prod');
        $container->setParameter('kernel.project_dir', sys_get_temp_dir());
        $container->setParameter('env(GOOGLE_IDS)', '');
        $container->registerExtension(new CoreExtension());
        $container->loadFromExtension('core', ['social' => ['google_client_ids' => '%env(GOOGLE_IDS)%', 'apple_client_ids' => 'pl.example.app']]);
        $container->getCompilerPassConfig()->setRemovingPasses([]);
        $container->getCompilerPassConfig()->setAfterRemovingPasses([]);
        $container->compile();

        $arguments = $container->getDefinition(SocialIdentityVerifier::class)->getArguments();
        // A runtime env placeholder, not the compile-time default '' — the value is read per request.
        self::assertStringContainsString('GOOGLE_IDS', (string) $arguments[2]);
        self::assertSame('pl.example.app', $arguments[3]);
        // The seams resolve to the framework services unless a host test points them elsewhere.
        self::assertSame('http_client', (string) $arguments[0]);
        self::assertSame('cache.app', (string) $arguments[1]);
    }
}
