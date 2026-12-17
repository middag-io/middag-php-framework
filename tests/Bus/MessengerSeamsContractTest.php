<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Bus;

use Middag\Framework\Bus\DependencyInjection\MessengerAutoconfiguration;
use Middag\Framework\Bus\DependencyInjection\MessengerConfigurator;
use Middag\Framework\Bus\DependencyInjection\MessengerOptions;
use Middag\Framework\Bus\DependencyInjection\TransportOptions;
use Middag\Framework\Tests\Bus\Fixture\Seams\RecordingTransportFactory;
use Middag\Framework\Tests\Bus\Fixture\Seams\RecordingTransportFactoryDecorator;
use Middag\Framework\Tests\Bus\Support\BusContainer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Transport\Sync\SyncTransport;

/**
 * The two messenger seams the `2.0.0` contract promises (API-STABILITY.md,
 * Bus and scheduler): the options declared for a transport reach the
 * transport factory unchanged, plus `transport_name`, and
 * `messenger.transport_factory` is a decoratable id whose decorator wraps the
 * whole factory chain. Every assertion reads the built transports or what a
 * factory received, never the arguments of a `messenger.transport.<name>`
 * definition, whose layout is not promised.
 *
 * @internal
 */
#[CoversClass(MessengerConfigurator::class)]
final class MessengerSeamsContractTest extends TestCase
{
    private const array ALPHA_OPTIONS = [
        'stream' => 'plugin_a',
        'group' => 'workers',
        'nested' => ['tls' => true, 'hosts' => ['one', 'two']],
        'empty' => [],
        'nothing' => null,
    ];

    protected function setUp(): void
    {
        RecordingTransportFactory::reset();
        RecordingTransportFactoryDecorator::reset();
    }

    protected function tearDown(): void
    {
        RecordingTransportFactory::reset();
        RecordingTransportFactoryDecorator::reset();
    }

    #[Test]
    public function theOptionsDeclaredForATransportReachItsFactoryUnchangedWithTheTransportName(): void
    {
        $container = $this->container(decorate: false);

        $container->get('messenger.transport.alpha');
        $container->get('messenger.transport.beta');

        self::assertSame([
            ['factory' => 'alpha', 'dsn' => 'alpha://one', 'options' => self::ALPHA_OPTIONS + ['transport_name' => 'alpha']],
            ['factory' => 'beta', 'dsn' => 'beta://two', 'options' => ['transport_name' => 'beta']],
        ], RecordingTransportFactory::$created);
    }

    #[Test]
    public function aDecoratorOfTheTransportFactorySeesEveryTransportCreationAcrossTheChain(): void
    {
        $container = $this->container(decorate: true);

        $built = [];

        foreach (['alpha', 'beta', 'queue', 'inline', 'failed'] as $name) {
            $built[$name] = $container->get('messenger.transport.' . $name);
        }

        self::assertSame([
            ['dsn' => 'alpha://one', 'options' => self::ALPHA_OPTIONS + ['transport_name' => 'alpha'], 'class' => InMemoryTransport::class],
            ['dsn' => 'beta://two', 'options' => ['transport_name' => 'beta'], 'class' => InMemoryTransport::class],
            ['dsn' => 'in-memory://', 'options' => ['transport_name' => 'queue'], 'class' => InMemoryTransport::class],
            ['dsn' => 'sync://', 'options' => ['transport_name' => 'inline'], 'class' => SyncTransport::class],
            ['dsn' => 'in-memory://', 'options' => ['transport_name' => 'failed'], 'class' => InMemoryTransport::class],
        ], RecordingTransportFactoryDecorator::$seen, 'the decorator sees each creation once, with the declared options');

        self::assertSame(['alpha', 'beta'], array_column(RecordingTransportFactory::$created, 'factory'), 'behind the decorator, each DSN still reaches its own factory');
        self::assertInstanceOf(SyncTransport::class, $built['inline']);
    }

    #[Test]
    public function aDecoratorChangesTheDsnAndTheOptionsBeforeTheChainChoosesAFactory(): void
    {
        RecordingTransportFactoryDecorator::$rewrite = static function (string $dsn, array $options): array {
            if (($options['transport_name'] ?? null) === 'alpha') {
                return ['beta://chosen-at-run-time', $options + ['stream' => 'ignored', 'plugin' => 'a']];
            }

            return [$dsn, $options];
        };

        $container = $this->container(decorate: true);

        $container->get('messenger.transport.alpha');

        self::assertSame([
            ['factory' => 'beta', 'dsn' => 'beta://chosen-at-run-time', 'options' => self::ALPHA_OPTIONS + ['transport_name' => 'alpha', 'plugin' => 'a']],
        ], RecordingTransportFactory::$created, 'the declared options win over the decorator defaults, and the chain picks the factory of the new DSN');
    }

    /**
     * A container with two factories of the chain beside the built-in
     * `in-memory://` and `sync://` ones, one transport for each, and, when
     * `$decorate` is true, a decorator of `messenger.transport_factory`.
     */
    private function container(bool $decorate): ContainerBuilder
    {
        $options = new MessengerOptions(
            transports: [
                'alpha' => new TransportOptions('alpha://one', self::ALPHA_OPTIONS),
                'beta' => new TransportOptions('beta://two'),
                'queue' => new TransportOptions('in-memory://'),
                'inline' => new TransportOptions('sync://'),
                'failed' => new TransportOptions('in-memory://'),
            ],
            failureTransport: 'failed',
        );

        return BusContainer::build([], $options, static function (ContainerBuilder $container) use ($decorate): void {
            foreach (['alpha', 'beta'] as $scheme) {
                $container->register('test.transport_factory.' . $scheme, RecordingTransportFactory::class)
                    ->setArguments([$scheme])
                    ->addTag(MessengerAutoconfiguration::TRANSPORT_FACTORY_TAG);
            }

            if ($decorate) {
                $container->register('test.transport_factory_decorator', RecordingTransportFactoryDecorator::class)
                    ->setDecoratedService('messenger.transport_factory')
                    ->setArguments([new Reference('test.transport_factory_decorator.inner')]);
            }
        });
    }
}
