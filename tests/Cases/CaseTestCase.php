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

/**
 * Runs the cases of one set. The adapter turns each step into calls of the public
 * interface of the library, and answers with what the library did.
 *
 * A case out of {@see self::known()} has to pass. One that is there has to not
 * pass, so the list never says less than the library does.
 */
abstract class CaseTestCase extends TestCase
{
    #[Test]
    #[DataProvider('cases')]
    public function theLibraryDoesWhatTheCaseSays(string $id, string $path): void
    {
        $set = CaseSet::named(static::set());
        $case = $set->cases()[$id];
        $differences = $this->differences($this->adapter($set->suite, $case, $path), $case, static::elsewhere()[$id] ?? []);
        $known = static::known()[trim("{$id} {$path}")] ?? static::known()[$id] ?? null;

        if ($known instanceof Known) {
            self::assertNotSame([], $differences, "{$case['name']}: passes now. Take it out of the list of what is known not to pass.");

            return;
        }

        self::assertSame([], $differences, $case['name']);
    }

    /** @return iterable<string, array{string, string}> */
    public static function cases(): iterable
    {
        $ids = array_diff(array_keys(CaseSet::named(static::set())->cases()), array_keys(static::elsewhere(), [], true));

        foreach (static::paths() as $path) {
            foreach ($ids as $id) {
                yield trim("{$id} {$path}") => [$id, $path];
            }
        }
    }

    /** The name of the file of cases, without `-cases.json`. */
    abstract protected static function set(): string;

    /** @return array<string, Known> the cases that do not pass, by the code of the case, alone or with the path */
    abstract protected static function known(): array;

    /**
     * @param array<string, mixed> $suite
     * @param array<string, mixed> $case
     */
    abstract protected function adapter(array $suite, array $case, string $path): object;

    /** @return list<string> the ways into the library that run the same cases */
    protected static function paths(): array
    {
        return [''];
    }

    /**
     * What the browser or a host answers, and not the library alone: the steps
     * that do not run, or none of the case, with an empty list.
     *
     * @return array<string, list<int>>
     */
    protected static function elsewhere(): array
    {
        return [];
    }

    /**
     * @param array<string, mixed> $case
     * @param list<int>            $elsewhere
     *
     * @return list<array{step: int, op: string, field: string, expected: mixed, got: mixed}>
     */
    private function differences(object $adapter, array $case, array $elsewhere): array
    {
        $differences = [];
        $steps = $case['steps'];

        // What a case leaves behind is one more step.
        if (isset($case['state'])) {
            $steps[] = ['op' => 'state', 'expect' => $case['state']];
        }

        foreach ($steps as $index => $step) {
            if (in_array($index + 1, $elsewhere, true)) {
                continue;
            }

            $got = $adapter->{$step['op']}($step);

            foreach ($step['expect'] ?? [] as $field => $value) {
                if (!array_key_exists($field, $got) || $got[$field] !== $value) {
                    $differences[] = ['step' => $index + 1, 'op' => $step['op'], 'field' => $field, 'expected' => $value, 'got' => $got[$field] ?? null];
                }
            }
        }

        return $differences;
    }
}
