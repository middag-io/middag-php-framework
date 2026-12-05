<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Conformance;

use Middag\Framework\Tests\Conformance\Support\KitClasses;
use Middag\Framework\Tests\Conformance\Violation\ViolatesTheKit;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use SimpleXMLElement;

/**
 * A kit that passes everything proves nothing: every kit class is run against a
 * deliberately wrong host (`tests/Conformance/Violation`) in a child PHPUnit
 * process, and the clauses that host breaks must fail.
 *
 * @internal
 */
#[CoversNothing]
final class KitDetectsViolationsTest extends TestCase
{
    /** @var null|array<string, array<string, string>> class => clause => outcome (passed, failed, skipped) */
    private static ?array $outcomes = null;

    #[Test]
    public function everyKitClassHasExactlyOneWrongHost(): void
    {
        $byKit = [];

        foreach (self::violations() as $violation) {
            $parent = (new ReflectionClass($violation))->getParentClass();
            self::assertNotFalse($parent);
            $byKit[$parent->getName()][] = $violation;
        }

        foreach (KitClasses::all() as $kit) {
            self::assertCount(1, $byKit[$kit] ?? [], $kit . ' needs exactly one deliberately wrong host in tests/Conformance/Violation.');
        }

        self::assertSame(KitClasses::all(), array_values(array_intersect(KitClasses::all(), array_keys($byKit))));
        self::assertSame([], array_values(array_diff(array_keys($byKit), KitClasses::all())), 'a wrong host extends something that is not a kit class');
    }

    /**
     * @param class-string<ViolatesTheKit> $violation
     */
    #[Test]
    #[DataProvider('wrongHosts')]
    public function aWrongHostFailsTheClausesItBreaks(string $violation): void
    {
        $outcomes = $this->childRun()[$violation] ?? [];

        self::assertNotSame([], $outcomes, $violation . ' did not run.');
        self::assertContains('failed', $outcomes, $violation . ' passed every clause: the kit detects nothing.');

        foreach ($violation::brokenClauses() as $clause) {
            self::assertSame('failed', $outcomes[$clause] ?? 'missing', $violation . '::' . $clause);
        }
    }

    /**
     * @return iterable<string, array{class-string}>
     */
    public static function wrongHosts(): iterable
    {
        foreach (self::violations() as $violation) {
            yield (new ReflectionClass($violation))->getShortName() => [$violation];
        }
    }

    /**
     * @return list<class-string<ViolatesTheKit>>
     */
    private static function violations(): array
    {
        $classes = [];

        foreach (glob(__DIR__ . '/Violation/*Violation.php') ?: [] as $file) {
            $class = __NAMESPACE__ . '\Violation\\' . basename($file, '.php');

            if (class_exists($class) && is_subclass_of($class, ViolatesTheKit::class)) {
                $classes[] = $class;
            }
        }

        sort($classes);

        return $classes;
    }

    /**
     * @return array<string, array<string, string>>
     */
    private function childRun(): array
    {
        if (null !== self::$outcomes) {
            return self::$outcomes;
        }

        $root = \dirname(__DIR__, 2);
        $directory = sys_get_temp_dir() . '/mfw-kit-violations-' . bin2hex(random_bytes(4));
        mkdir($directory, 0o777, true);

        $files = '';
        foreach (glob(__DIR__ . '/Violation/*Violation.php') ?: [] as $file) {
            $files .= '<file>' . htmlspecialchars($file) . "</file>\n";
        }

        file_put_contents($directory . '/phpunit.xml', <<<XML
            <?xml version="1.0" encoding="UTF-8"?>
            <phpunit bootstrap="{$root}/vendor/autoload.php" executionOrder="default">
                <testsuites><testsuite name="violations">{$files}</testsuite></testsuites>
            </phpunit>
            XML);

        $command = [
            \PHP_BINARY, '-d', 'xdebug.mode=off', $root . '/vendor/phpunit/phpunit/phpunit',
            '--configuration', $directory . '/phpunit.xml',
            '--log-junit', $directory . '/junit.xml',
            '--do-not-cache-result', '--no-progress',
        ];
        $process = proc_open($command, [1 => ['file', $directory . '/out.log', 'w'], 2 => ['file', $directory . '/out.log', 'a']], $pipes);
        self::assertIsResource($process);
        proc_close($process);

        $junit = $directory . '/junit.xml';
        self::assertFileExists($junit, 'The child PHPUnit run produced no report: ' . @file_get_contents($directory . '/out.log'));

        $outcomes = [];
        $report = new SimpleXMLElement((string) file_get_contents($junit));

        foreach ($report->xpath('//testcase') ?: [] as $case) {
            $class = (string) $case['class'];
            $name = (string) $case['name'];
            $state = 'passed';

            if (isset($case->failure) || isset($case->error)) {
                $state = 'failed';
            } elseif (isset($case->skipped)) {
                $state = 'skipped';
            }

            $outcomes[$class][$name] = $state;
        }

        foreach (glob($directory . '/*') ?: [] as $file) {
            @unlink($file);
        }

        @rmdir($directory);

        return self::$outcomes = $outcomes;
    }
}
