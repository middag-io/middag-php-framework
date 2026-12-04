<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Architecture;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * None of the bus types of "Not in the framework" exists (FW-008): the framework
 * has no handler attribute, no shadow bus, no worker or retry engine of its own;
 * the Symfony types are the types. A type is a class that loads, a file under
 * `src/Bus`, or a reference by its fully qualified name in `src/` or `tests/`.
 *
 * The short names `MessageBusInterface` and `InMemoryTransport` are Symfony's
 * as well, so only the framework's fully qualified names count.
 *
 * @internal
 */
#[CoversNothing]
final class NoShadowBusTypesTest extends TestCase
{
    /**
     * The framework names that must not exist, by the part under
     * `Middag\Framework\Bus\`. `Command\AbstractCommand` does not belong to the
     * scheduler stage of FW-008 and is not on this list.
     */
    private const array NAMES = [
        'Attribute\AsCommandHandler',
        'Command\AttributeHandlersLocator',
        'Command\ConventionHandlersLocator',
        'Command\CommandWorker',
        'Command\WorkerLimits',
        'Command\WorkerHeartbeatInterface',
        'Contract\TransportInterface',
        'Contract\MessageBusInterface',
        'MessageBus',
        'Transport\MiddagDoctrineTransport',
        'Transport\InMemoryTransport',
        'Transport\TransportLocator',
        'Retry\AttemptableInterface',
        'Retry\AttemptStoreInterface',
        'Retry\AttemptStamp',
        'Retry\RetryPolicyInterface',
        'Retry\MultiplierRetryPolicy',
        'Retry\FailureClassifier',
        'Retry\RedeliveryAttempt',
        'Attribute\Schedule',
        'Schedule\ScheduleRunner',
        'Schedule\ScheduleReader',
        'Schedule\CronFieldMatcher',
        'Contract\ScheduleReaderInterface',
    ];

    #[Test]
    public function noneOfTheTypesLoads(): void
    {
        $found = [];

        foreach (self::NAMES as $name) {
            $fqcn = 'Middag\Framework\Bus\\' . $name;

            if ($this->loads($fqcn)) {
                $found[] = $fqcn;
            }
        }

        self::assertSame([], $found);
    }

    #[Test]
    public function noFileOfTheTypesExistsUnderSrc(): void
    {
        $found = [];

        foreach (self::NAMES as $name) {
            $path = dirname(__DIR__, 2) . '/src/Bus/' . str_replace('\\', '/', $name) . '.php';

            if (is_file($path)) {
                $found[] = $path;
            }
        }

        self::assertSame([], $found);
        self::assertDirectoryDoesNotExist(dirname(__DIR__, 2) . '/src/Bus/Retry');
    }

    #[Test]
    public function noSourceOrTestReferencesAType(): void
    {
        $needles = [];

        foreach (self::NAMES as $name) {
            $needles[] = 'Middag\Framework\Bus\\' . $name;
        }

        $found = [];

        foreach (['src', 'tests'] as $directory) {
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/' . $directory));

            /** @var SplFileInfo $file */
            foreach ($files as $file) {
                if (!$file->isFile() || $file->getExtension() !== 'php' || $file->getRealPath() === __FILE__) {
                    continue;
                }

                $source = (string) file_get_contents($file->getPathname());

                foreach ($needles as $needle) {
                    // A longer name that starts with a listed one (`MessageBusFactory`) is another type.
                    if (preg_match('/' . preg_quote($needle, '/') . '(?![A-Za-z0-9_])/', $source) === 1) {
                        $found[] = $file->getPathname() . ' names ' . $needle;
                    }
                }
            }
        }

        self::assertSame([], $found);
    }

    private function loads(string $fqcn): bool
    {
        return class_exists($fqcn) || interface_exists($fqcn) || trait_exists($fqcn) || enum_exists($fqcn);
    }
}
