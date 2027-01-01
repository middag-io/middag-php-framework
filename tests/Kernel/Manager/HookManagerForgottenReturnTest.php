<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Kernel\Manager;

use Middag\Framework\Kernel\Contract\HookManagerInterface;
use Middag\Framework\Kernel\FrameworkDefaults;
use Middag\Framework\Kernel\Manager\HookManager;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * A filter with no `return` is told to who develops, and changes nothing else.
 *
 * @internal
 */
#[CoversClass(HookManager::class)]
#[CoversClass(FrameworkDefaults::class)]
final class HookManagerForgottenReturnTest extends TestCase
{
    private TestHandler $log;

    protected function setUp(): void
    {
        $this->log = new TestHandler();
    }

    #[Test]
    public function whoDevelopsReadsTheNameOfTheFilterOnce(): void
    {
        $hooks = $this->hooks(debug: true);
        $line = __LINE__ + 1;
        $hooks->addFilter('price', static function (int $value): void {});
        $hooks->addFilter('price', self::forgetful(...), 20);

        self::assertNull($hooks->applyFilters('price', 100));
        self::assertNull($hooks->applyFilters('price', 100));

        $records = $this->log->getRecords();
        self::assertCount(1, $records, 'the second filter received null, so it lost nothing');
        self::assertSame('warning', $records[0]->level->toPsrLogLevel());
        self::assertSame(['callback' => 'at ' . __FILE__ . ':' . $line, 'tag' => 'price'], $records[0]->context);
    }

    #[Test]
    public function aMethodIsNamedByItsClass(): void
    {
        $hooks = $this->hooks(debug: true);
        $hooks->addFilter('price', [self::class, 'forgetful']);
        $hooks->applyFilters('price', 100);

        self::assertSame(self::class . '::forgetful', $this->log->getRecords()[0]->context['callback']);
    }

    /**
     * @param list<null|int> $returns what each filter returns, in order
     */
    #[Test]
    #[DataProvider('silences')]
    public function nothingIsSaid(bool $debug, ?int $value, array $returns, ?int $expected): void
    {
        $hooks = $this->hooks($debug);

        foreach ($returns as $return) {
            $hooks->addFilter('price', static fn (): ?int => $return);
        }

        self::assertSame($expected, $hooks->applyFilters('price', $value));
        self::assertCount(0, $this->log->getRecords());
    }

    /**
     * @return iterable<string, array{bool, null|int, list<null|int>, null|int}>
     */
    public static function silences(): iterable
    {
        yield 'with debug off' => [false, 100, [null], null];

        yield 'when every filter returns' => [true, 100, [90, 80], 80];

        yield 'when a filter returns zero' => [true, 100, [0], 0];

        yield 'when there was no value to lose' => [true, null, [null], null];

        yield 'with no filter' => [true, 100, [], 100];
    }

    #[Test]
    public function theDebugOfTheContainerTurnsItOn(): void
    {
        // The host may say it before or after the defaults.
        foreach ([[true, true], [true, false], [false, true], [false, false]] as [$debug, $before]) {
            $this->log->clear();
            $container = new ContainerBuilder();
            $container->register(LoggerInterface::class)->setSynthetic(true);

            if ($before) {
                $container->setParameter('kernel.debug', $debug);
            }

            FrameworkDefaults::register($container);
            $container->setParameter('kernel.debug', $debug);
            $container->getDefinition(HookManagerInterface::class)->setPublic(true);
            $container->compile();
            $container->set(LoggerInterface::class, new Logger('test', [$this->log]));

            $hooks = $container->get(HookManagerInterface::class);
            self::assertInstanceOf(HookManager::class, $hooks);
            $hooks->addFilter('price', self::forgetful(...));
            $hooks->applyFilters('price', 100);

            self::assertCount($debug ? 1 : 0, $this->log->getRecords());
        }
    }

    public static function forgetful(mixed $value): void {}

    private function hooks(bool $debug): HookManager
    {
        return new HookManager(new Logger('test', [$this->log]), debug: $debug);
    }
}
