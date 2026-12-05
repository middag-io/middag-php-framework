<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Runtime;

use Middag\Framework\Kernel\ContainerFactory;
use Middag\Framework\Kernel\Contract\BootstrapInterface;
use Middag\Framework\Tests\Bus\Fixture\RecordCommand;
use Middag\Framework\Tests\Bus\Fixture\RecordCommandHandler;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The framework composed with no host adapter: a bootstrap that binds nothing but
 * the application's own handler.
 *
 * The bus is read through a public alias the test adds, not by its own id, so
 * the test keeps working when the framework's services are private.
 *
 * @internal
 */
#[CoversClass(ContainerFactory::class)]
final class StandaloneCompositionTest extends TestCase
{
    public const string BUS_ALIAS = 'test.bus';

    protected function setUp(): void
    {
        RecordCommandHandler::reset();
    }

    #[Test]
    public function commandThroughTheBus(): void
    {
        $bus = $this->container()->get(self::BUS_ALIAS);

        self::assertInstanceOf(MessageBusInterface::class, $bus);

        $bus->dispatch(new RecordCommand('standalone'));

        self::assertSame(['standalone'], RecordCommandHandler::$handled);
    }

    private function container(): ContainerInterface
    {
        return (new ContainerFactory())->build(new class implements BootstrapInterface {
            public function configure(ContainerBuilder $builder): void
            {
                $builder->register(RecordCommandHandler::class, RecordCommandHandler::class)
                    ->setAutoconfigured(true)
                    ->setAutowired(true);
                $builder->setAlias(StandaloneCompositionTest::BUS_ALIAS, MessageBusInterface::class)->setPublic(true);
            }

            public function platform(): string
            {
                return 'standalone';
            }

            public function getProjectRoot(): string
            {
                return '';
            }

            public function getOptions(): array
            {
                return [];
            }
        });
    }
}
