<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Kernel\Container;

use LogicException;
use Middag\Framework\Database\AfterCommitQueue;
use Middag\Framework\Http\Client\OutsideTransactionHttpClient;
use Middag\Framework\Kernel\Container\KernelPasses;
use Middag\Framework\Kernel\Container\SyntheticDecorationPass;
use Middag\Framework\Mail\Transport\ApplicationTransport;
use Middag\Framework\Mail\Transport\OutsideTransactionTransport;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use stdClass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\Mailer\Transport\NullTransport;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * @internal
 */
#[CoversClass(SyntheticDecorationPass::class)]
final class SyntheticDecorationPassTest extends TestCase
{
    /** @param list<string> $around */
    #[Test]
    #[DataProvider('protectedServices')]
    public function aServiceThatIsGivenReadyStopsTheCompileAndTheErrorSaysWhatToDo(string $id, array $around): void
    {
        $container = $this->container();
        $container->register($id)->setSynthetic(true)->setPublic(true);

        $message = $this->failure($container);

        self::assertStringContainsString(sprintf('The service "%s" is synthetic', $id), $message);
        self::assertStringContainsString('"' . implode('", "', $around) . '"', $message);
        self::assertStringContainsString('Register a definition with a class or with a factory', $message);
    }

    /** @param list<string> $around */
    #[Test]
    #[DataProvider('protectedServices')]
    public function anAliasOfOneThatIsGivenReadyStopsItToo(string $id, array $around): void
    {
        $container = $this->container();
        $container->register('app.ready')->setSynthetic(true)->setPublic(true);
        $container->setAlias($id, 'app.ready')->setPublic(true);

        $message = $this->failure($container);

        self::assertStringContainsString(sprintf('The service "%s", an alias of "app.ready", is synthetic', $id), $message);
        self::assertStringContainsString('"' . implode('", "', $around) . '"', $message);
    }

    /** @param list<string> $around */
    #[Test]
    #[DataProvider('protectedServices')]
    public function aClassOrAFactoryIsDecorated(string $id, array $around, string $class): void
    {
        foreach ([new Definition($class), (new Definition($id))->setFactory([self::class, $id === HttpClientInterface::class ? 'client' : 'transport'])] as $definition) {
            $container = $this->container();
            $container->setDefinition($id, $definition->setPublic(true));
            KernelPasses::register($container);
            $container->compile();

            self::assertInstanceOf($around[array_key_last($around)], $container->get($id));
        }
    }

    /** @return iterable<string, array{string, list<string>, class-string}> the service, what goes around it from the inside, and a class of it */
    public static function protectedServices(): iterable
    {
        yield 'HTTP client' => [HttpClientInterface::class, [OutsideTransactionHttpClient::class], MockHttpClient::class];

        yield 'mail transport' => [TransportInterface::class, [ApplicationTransport::class, OutsideTransactionTransport::class], NullTransport::class];
    }

    #[Test]
    public function everyServiceIsToldAtOnceWhoeverDecoratesIt(): void
    {
        $container = $this->container();
        $container->register('app.one')->setSynthetic(true);
        $container->register('app.two')->setSynthetic(true);
        $container->register('around.one', stdClass::class)->setDecoratedService('app.one')->setArguments([new Reference('.inner')]);
        $container->register('around.two', stdClass::class)->setDecoratedService('app.two')->setArguments([new Reference('.inner')]);

        $message = $this->failure($container);

        self::assertStringContainsString('"app.one" is synthetic', $message);
        self::assertStringContainsString('"app.two" is synthetic', $message);
    }

    #[Test]
    public function oneThatNobodyDecoratesIsStillGivenReady(): void
    {
        $container = $this->container();
        $container->register('app.ready')->setSynthetic(true)->setPublic(true);
        $container->register('around.nothing', stdClass::class)->setDecoratedService('app.absent', null, 0, ContainerInterface::IGNORE_ON_INVALID_REFERENCE);
        KernelPasses::register($container);
        $container->compile();
        $container->set('app.ready', $ready = new stdClass());

        self::assertSame($ready, $container->get('app.ready'));
    }

    public static function client(): HttpClientInterface
    {
        return new MockHttpClient();
    }

    public static function transport(): TransportInterface
    {
        return new NullTransport();
    }

    private function container(): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', 'prod');
        $container->setParameter('kernel.debug', false);
        $container->register(LoggerInterface::class, NullLogger::class);
        $container->register(AfterCommitQueue::class, AfterCommitQueue::class)->setArguments([new Reference(LoggerInterface::class)]);

        return $container;
    }

    private function failure(ContainerBuilder $container): string
    {
        KernelPasses::register($container);

        try {
            $container->compile();
        } catch (LogicException $logicException) {
            return $logicException->getMessage();
        }

        self::fail('The compile goes on.');
    }
}
