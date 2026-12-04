<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Tooling;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The bus and the scheduler are Symfony's (FW-008, Scheduler): the packages are
 * required, and `suggest` offers no worker, schedule runner or cron engine of the
 * framework.
 *
 * @internal
 */
#[CoversNothing]
final class ComposerBusRequirementsTest extends TestCase
{
    private const array REQUIRED = [
        'symfony/messenger',
        'symfony/scheduler',
        'dragonmantank/cron-expression',
        'symfony/console',
    ];

    #[Test]
    public function theMessengerSchedulerCronExpressionAndConsolePackagesAreRequired(): void
    {
        $require = array_keys((array) ($this->composer()['require'] ?? []));

        self::assertSame([], array_values(array_diff(self::REQUIRED, $require)), 'a package of the bus is not in require');
    }

    #[Test]
    public function suggestNamesNoWorkerScheduleRunnerOrCronEngineOfTheFramework(): void
    {
        $suggest = (array) ($this->composer()['suggest'] ?? []);

        self::assertNotSame([], $suggest, 'composer.json declares no suggestion: the read is broken');

        foreach ($suggest as $package => $reason) {
            self::assertDoesNotMatchRegularExpression(
                '/command worker|schedule runner|built-in cron engine|cron engine of the framework/i',
                $package . ' ' . $reason,
                sprintf('suggest "%s" names a worker, schedule runner or cron engine of the framework', $package),
            );
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function composer(): array
    {
        $composer = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/composer.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($composer);

        return $composer;
    }
}
