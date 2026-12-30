<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * A set that a new version of `middag-io/test-cases` brings does not go unseen, and
 * no list of a set speaks of a case, a step or a field that the package does not have.
 *
 * @internal
 */
final class EverySetIsReadTest extends TestCase
{
    /**
     * `grants`: who has which role, and until when, is of a host. `integration`: between
     * two systems, with both sides, and the library alone is not one of them.
     */
    private const array ELSEWHERE = ['grants', 'integration'];

    #[Test]
    public function eachFileOfThePackageHasItsTests(): void
    {
        $sets = array_map(static fn (string $file): string => basename($file, '-cases.json'), glob(CaseSet::folder() . '/*-cases.json') ?: []);
        $read = array_filter($sets, static fn (string $set): bool => is_file(self::fileOf($set)));

        self::assertNotSame([], $read);
        self::assertSame(self::ELSEWHERE, array_values(array_diff($sets, $read)));
    }

    /** `composer test:cases` runs what is in its configuration, and a folder that is not there would not run. */
    #[Test]
    public function eachSetIsInTheConfiguration(): void
    {
        $suites = [];

        foreach (simplexml_load_file(__DIR__ . '/phpunit.xml')->xpath('//testsuite[directory]') as $suite) {
            $suites[(string) $suite['name']] = (string) $suite->directory;
        }

        $sets = [];

        foreach (self::sets() as [$test]) {
            $sets[$test::lists()['set']] = basename(dirname((string) (new ReflectionClass($test))->getFileName()));
        }

        ksort($suites);
        ksort($sets);

        self::assertSame($sets, $suites);
    }

    /** @param class-string<CaseTestCase> $test */
    #[Test]
    #[DataProvider('sets')]
    public function theListsSpeakOfWhatThePackageHas(string $test): void
    {
        ['set' => $set, 'paths' => $paths, 'known' => $known, 'elsewhere' => $elsewhere] = $test::lists();
        $cases = CaseSet::named($set)->cases();

        self::assertFileExists(self::fileOf($set));

        foreach ($elsewhere as $id => $steps) {
            self::assertArrayHasKey($id, $cases, "elsewhere() of {$set}");
            self::assertSame([], array_diff($steps, array_keys(CaseTestCase::stepsOf($cases[$id]))), "The steps of {$id} in elsewhere() of {$set}.");
            self::assertNotCount(count(CaseTestCase::stepsOf($cases[$id])), $steps, "{$id} in elsewhere() of {$set} runs no step: write it with an empty list.");
        }

        foreach ($known as $key => $entry) {
            [$id, $path] = [...explode(' ', $key, 2), ''];

            self::assertArrayHasKey($id, $cases, "known() of {$set}");
            self::assertTrue($path === '' || in_array($path, $paths, true), "known() of {$set} speaks of a path that is not there: {$key}.");
            self::assertNotSame([], [...$entry->differs, ...$entry->notRun], "{$key} in known() of {$set} does not say where it differs.");

            $steps = CaseTestCase::stepsOf($cases[$id]);

            self::assertSame([], array_diff($entry->notRun, array_keys($steps)), "The steps that nobody runs of {$key}, in known() of {$set}.");
            self::assertSame([], array_intersect($entry->notRun, array_keys($entry->differs)), "A step of {$key}, in known() of {$set}, differs and does not run.");

            foreach ($entry->differs as $step => $fields) {
                self::assertArrayHasKey($step, $steps, "The steps of {$key}, in known() of {$set}.");
                self::assertNotSame([], $fields, "Step {$step} of {$key}, in known() of {$set}, names no field.");
                self::assertSame([], array_diff($fields, array_keys($steps[$step]['expect'] ?? [])), "The fields of step {$step} of {$key}, in known() of {$set}.");
            }
        }
    }

    /** @return iterable<string, array{class-string<CaseTestCase>}> */
    public static function sets(): iterable
    {
        foreach (glob(__DIR__ . '/*/*CasesTest.php') ?: [] as $file) {
            $test = __NAMESPACE__ . '\\' . basename(dirname($file)) . '\\' . basename($file, '.php');

            if (is_subclass_of($test, CaseTestCase::class)) {
                yield basename(dirname($file)) => [$test];
            }
        }
    }

    private static function fileOf(string $set): string
    {
        $name = str_replace('-', '', ucwords($set, '-'));

        return __DIR__ . "/{$name}/{$name}CasesTest.php";
    }
}
