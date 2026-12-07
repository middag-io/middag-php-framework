<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Bus\DependencyInjection;

use LogicException;
use Middag\Framework\Bus\DependencyInjection\DropTransportsParameterPass;
use Middag\Framework\Bus\DependencyInjection\MessengerConfigurator;
use Middag\Framework\Bus\DependencyInjection\MessengerOptions;
use Middag\Framework\Bus\DependencyInjection\MessengerTopology;
use Middag\Framework\Bus\DependencyInjection\RecurringCommandPass;
use Middag\Framework\Bus\DependencyInjection\TransportDeclaration;
use Middag\Framework\Bus\DependencyInjection\TransportOptions;
use Middag\Framework\Bus\Schedule\RecurrenceKind;
use Middag\Framework\Bus\Schedule\RecurringCommandCatalog;
use Middag\Framework\Bus\Schedule\RecurringCommandDeclaration;
use Middag\Framework\Tests\Bus\Fixture\Recurring\ArgumentCommand;
use Middag\Framework\Tests\Bus\Fixture\Recurring\NightlyCommand;
use Middag\Framework\Tests\Bus\Fixture\Recurring\RecurringHandler;
use Middag\Framework\Tests\Bus\Support\BusContainer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\Clock\ClockInterface as SymfonyClockInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;

/**
 * FW-008: an adapter's compiler pass reads the transports and the recurring
 * commands through the compile-time readers, never through the parameters
 * and definition arguments the framework writes. The example pass runs in
 * `TYPE_BEFORE_OPTIMIZATION` at priority 0, after `RecurringCommandPass` (10).
 *
 * @internal
 */
#[CoversClass(MessengerTopology::class)]
#[CoversClass(TransportDeclaration::class)]
#[CoversClass(RecurringCommandCatalog::class)]
final class CompileTimeReadersTest extends TestCase
{
    #[Test]
    public function anAdapterPassReadsTheTransportsAndTheRecurringCommands(): void
    {
        $options = new MessengerOptions(
            [
                'async' => new TransportOptions('in-memory://', ['queue_name' => 'jobs'], failureTransport: 'failed'),
                'failed' => new TransportOptions('in-memory://'),
                'now' => new TransportOptions('sync://'),
            ],
            'failed',
        );
        $pass = new class implements CompilerPassInterface {
            /** @var list<TransportDeclaration> */
            public array $transports = [];

            /** @var list<RecurringCommandDeclaration> */
            public array $recurring = [];

            public function process(ContainerBuilder $container): void
            {
                $this->transports = MessengerTopology::fromContainer($container);
                $this->recurring = RecurringCommandCatalog::declarationsFrom($container);
            }
        };

        $this->compile([NightlyCommand::class, ArgumentCommand::class, RecurringHandler::class], $options, $pass, 0);

        self::assertEquals(new TransportDeclaration('async', 'in-memory://', ['queue_name' => 'jobs'], TransportOptions::DEFAULT_SERIALIZER, 'failed', false), $pass->transports[0]);
        self::assertSame(['async', 'failed', 'now'], array_map(static fn (TransportDeclaration $t): string => $t->name, $pass->transports));
        self::assertTrue($pass->transports[2]->synchronous);

        $classes = array_map(static fn (RecurringCommandDeclaration $d): string => $d->commandClass, $pass->recurring);
        sort($classes);
        self::assertSame([ArgumentCommand::class, NightlyCommand::class], $classes);

        $arguments = array_values(array_filter($pass->recurring, static fn (RecurringCommandDeclaration $d): bool => $d->commandClass === ArgumentCommand::class))[0];
        self::assertSame(RecurrenceKind::Frequency, $arguments->kind);
        self::assertSame(['name' => 'sync', 'tags' => ['a', 'b']], $arguments->arguments);
    }

    #[Test]
    public function aPassBeforeTheRecurringPassFailsInsteadOfSeeingNoCommand(): void
    {
        $pass = new class implements CompilerPassInterface {
            public function process(ContainerBuilder $container): void
            {
                RecurringCommandCatalog::declarationsFrom($container);
            }
        };

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('before ' . RecurringCommandPass::class . ' ran');

        $this->compile([NightlyCommand::class, RecurringHandler::class], null, $pass, RecurringCommandPass::PRIORITY + 1);
    }

    #[Test]
    public function theTransportsAreNotAParameterOfTheCompiledContainer(): void
    {
        $pass = new class implements CompilerPassInterface {
            /** @var list<TransportDeclaration> */
            public array $transports = [];

            public function process(ContainerBuilder $container): void
            {
                $this->transports = MessengerTopology::fromContainer($container);
            }
        };
        $options = new MessengerOptions(['async' => new TransportOptions('in-memory://user:secret@host'), 'failed' => new TransportOptions('in-memory://')], 'failed');

        $container = $this->compile([NightlyCommand::class, RecurringHandler::class], $options, $pass, 0);

        self::assertSame('in-memory://user:secret@host', $pass->transports[0]->dsn, 'the reader still sees it at compile time');
        // Gone after the compile: neither getParameter() nor the dumped
        // container, the one a host or the standalone composition loads,
        // holds it. On a builder the configurator alone fills (a host
        // adapter's), the DSN stays only as the transport factory's argument,
        // as under FrameworkBundle; the standalone composition moves even that
        // out of the dump (StandaloneTransportDsnDumpTest).
        self::assertFalse($container->hasParameter(MessengerConfigurator::TRANSPORTS_PARAMETER));
        $dumped = (string) (new PhpDumper($container))->dump(['class' => 'CompileTimeReadersDumpedContainer']);
        self::assertStringNotContainsString(MessengerConfigurator::TRANSPORTS_PARAMETER, $dumped);
        self::assertSame(1, substr_count($dumped, 'user:secret'), 'the DSN appears only in the transport definition');
    }

    #[Test]
    public function aReceiverWithoutTheRecordedTopologyFails(): void
    {
        $container = new ContainerBuilder();
        $container->register('messenger.transport.async', stdClass::class)->addTag('messenger.receiver', ['alias' => 'async']);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('transport receivers "async" but no recorded topology');

        MessengerTopology::fromContainer($container);
    }

    #[Test]
    public function aReceiverWithoutAnEntryOrADsnFails(): void
    {
        foreach ([[], ['async' => ['serializer' => 'x']], ['async' => ['dsn' => 42]], ['async' => ['dsn' => '']]] as $metadata) {
            $container = new ContainerBuilder();
            $container->register('messenger.transport.async', stdClass::class)->addTag('messenger.receiver', ['alias' => 'async']);
            $container->setParameter(MessengerConfigurator::TRANSPORTS_PARAMETER, $metadata);

            try {
                MessengerTopology::fromContainer($container);
                self::fail('A transport without a DSN was read: ' . json_encode($metadata));
            } catch (LogicException $logicException) {
                self::assertStringContainsString('"async" has no DSN', $logicException->getMessage());
            }
        }
    }

    #[Test]
    public function aSchedulerReceiverNeedsNoRecordedTopology(): void
    {
        $container = new ContainerBuilder();
        $container->register('messenger.transport.scheduler_default', stdClass::class)->addTag('messenger.receiver');

        self::assertSame([], MessengerTopology::fromContainer($container));
    }

    #[Test]
    public function aReadAfterTheTopologyWasRemovedFails(): void
    {
        $pass = new class implements CompilerPassInterface {
            public ?LogicException $refusal = null;

            public function process(ContainerBuilder $container): void
            {
                try {
                    MessengerTopology::fromContainer($container);
                } catch (LogicException $logicException) {
                    $this->refusal = $logicException;
                }
            }
        };
        $options = new MessengerOptions(['async' => new TransportOptions('in-memory://'), 'failed' => new TransportOptions('in-memory://')], 'failed');

        $container = BusContainer::builder([NightlyCommand::class, RecurringHandler::class], $options, static function (ContainerBuilder $container) use ($pass): void {
            $container->register(SymfonyClockInterface::class, MockClock::class)->setArguments(['2026-12-04 02:59:00', 'UTC']);
            $container->addCompilerPass($pass, PassConfig::TYPE_AFTER_REMOVING, DropTransportsParameterPass::PRIORITY - 1);
        });
        $container->compile();

        self::assertInstanceOf(LogicException::class, $pass->refusal);
        self::assertStringContainsString('read after', $pass->refusal->getMessage());
    }

    #[Test]
    public function aBuilderWithoutMessengerHasNoTransport(): void
    {
        self::assertSame([], MessengerTopology::fromContainer(new ContainerBuilder()));
        self::assertSame([], RecurringCommandCatalog::declarationsFrom(new ContainerBuilder()));
    }

    /**
     * @param list<class-string> $classes
     */
    private function compile(array $classes, ?MessengerOptions $options, CompilerPassInterface $pass, int $priority): ContainerBuilder
    {
        $container = BusContainer::builder($classes, $options, static function (ContainerBuilder $container) use ($pass, $priority): void {
            $container->register(SymfonyClockInterface::class, MockClock::class)->setArguments(['2026-12-04 02:59:00', 'UTC']);
            RecurringCommandPass::register($container);
            $container->addCompilerPass($pass, PassConfig::TYPE_BEFORE_OPTIMIZATION, $priority);
        });
        $container->compile();

        return $container;
    }
}
