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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * A constraint states the lowest version the code works on.
 *
 * @internal
 */
final class ComposerConstraintFloorTest extends TestCase
{
    #[Test]
    public function deprecationContractsAcceptsTheTwoFiveFloor(): void
    {
        $composer = json_decode((string) file_get_contents(\dirname(__DIR__, 2) . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);
        $constraint = $composer['require']['symfony/deprecation-contracts'] ?? null;

        self::assertIsString($constraint);
        $branches = array_map('trim', preg_split('/\s*\|\|?\s*/', $constraint) ?: []);

        self::assertSame(['^2.5', '^3.0'], $branches);
    }

    /**
     * On 8.1.0 to 8.1.10 a `doctrine://` row that cannot be decoded is retried
     * without end and never reaches the failure transport.
     */
    #[Test]
    #[DataProvider('messengerVersions')]
    public function messengerRefusesTheVersionsThatRetryAnUndecodableRowWithoutEnd(string $version, bool $accepted): void
    {
        $composer = json_decode((string) file_get_contents(\dirname(__DIR__, 2) . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);
        $constraint = $composer['require']['symfony/messenger'] ?? null;

        self::assertIsString($constraint);
        self::assertSame($accepted, self::caretAccepts($constraint, $version));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function messengerVersions(): iterable
    {
        yield 'the floor of 7.4' => ['7.4.10', true];

        yield '8.0' => ['8.0.99', false];

        yield 'the first of 8.1' => ['8.1.0', false];

        yield 'the last without the fix' => ['8.1.10', false];

        yield 'the first with the fix' => ['8.1.11', true];

        yield '8.2' => ['8.2.0', true];
    }

    #[Test]
    public function srcNeverCallsTriggerDeprecation(): void
    {
        $callers = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(\dirname(__DIR__, 2) . '/src', RecursiveDirectoryIterator::SKIP_DOTS));

        foreach ($files as $file) {
            if ('php' === $file->getExtension() && str_contains((string) file_get_contents($file->getPathname()), 'trigger_deprecation(')) {
                $callers[] = $file->getPathname();
            }
        }

        self::assertSame([], $callers, 'A call of trigger_deprecation() needs the floor of the version that has it.');
    }

    /**
     * Whether a constraint made only of `^x.y[.z]` branches accepts a version.
     */
    private static function caretAccepts(string $constraint, string $version): bool
    {
        foreach (explode('||', $constraint) as $branch) {
            self::assertMatchesRegularExpression('/^\^\d+(\.\d+){1,2}$/D', trim($branch));
            $floor = substr(trim($branch), 1);

            if ((int) $floor === (int) $version && version_compare($version, $floor, '>=')) {
                return true;
            }
        }

        return false;
    }
}
