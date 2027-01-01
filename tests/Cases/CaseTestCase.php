<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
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
 * A case out of {@see self::known()} has to pass. One that is there has to differ
 * in the steps and in the fields that it names, and in no other, so the list never
 * says less, nor more, than the library does.
 */
abstract class CaseTestCase extends TestCase
{
    #[Test]
    #[DataProvider('cases')]
    public function theLibraryDoesWhatTheCaseSays(string $id, string $path): void
    {
        $set = CaseSet::named(static::set());
        $case = $set->cases()[$id];
        $known = static::known()[trim("{$id} {$path}")] ?? static::known()[$id] ?? null;
        $notRun = [...static::elsewhere()[$id] ?? [], ...$known->notRun ?? []];
        $differences = $this->differences($this->adapter($set->suite, $case, $path), $case, $notRun);

        if (!$known instanceof Known) {
            self::assertSame([], $differences, $case['name']);

            return;
        }

        $places = [];

        foreach ($differences as ['step' => $step, 'field' => $field]) {
            $places[$step][] = $field;
        }

        self::assertEqualsCanonicalizing(self::named($known->differs), self::named($places), "{$case['name']}: it does not differ where the list of what is known says. What came: " . json_encode($differences, JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_UNESCAPED_SLASHES));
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

    /**
     * What the lists of this set say, for {@see EverySetIsReadTest}.
     *
     * @return array{set: string, paths: list<string>, known: array<string, Known>, elsewhere: array<string, list<int>>}
     */
    final public static function lists(): array
    {
        return ['set' => static::set(), 'paths' => static::paths(), 'known' => static::known(), 'elsewhere' => static::elsewhere()];
    }

    /**
     * The steps of a case. What it leaves behind is one more.
     *
     * @param array<string, mixed> $case
     *
     * @return array<int, array<string, mixed>> by the number of the step, from 1
     */
    final public static function stepsOf(array $case): array
    {
        $steps = [...$case['steps'], ...isset($case['state']) ? [['op' => 'state', 'expect' => $case['state']]] : []];

        return array_combine(range(1, count($steps)), $steps);
    }

    /** The name of the file of cases, without `-cases.json`. */
    abstract protected static function set(): string;

    /** @return array<string, Known> the cases that do not pass, by the code of the case, alone or with the path; one that depends on a version says it in the reason */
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
     * @param array<int, list<string>> $places
     *
     * @return list<string>
     */
    private static function named(array $places): array
    {
        return array_merge(...array_map(static fn (int $step, array $fields): array => array_map(static fn (string $field): string => "step {$step}: {$field}", $fields), array_keys($places), $places));
    }

    /**
     * @param array<string, mixed> $case
     * @param list<int>            $notRun
     *
     * @return list<array{step: int, op: string, field: string, expected: mixed, got: mixed}>
     */
    private function differences(object $adapter, array $case, array $notRun): array
    {
        $differences = [];

        foreach (self::stepsOf($case) as $number => $step) {
            if (in_array($number, $notRun, true)) {
                continue;
            }

            $got = $adapter->{$step['op']}($step);

            foreach ($step['expect'] ?? [] as $field => $value) {
                if (!array_key_exists($field, $got) || $got[$field] !== $value) {
                    $differences[] = ['step' => $number, 'op' => $step['op'], 'field' => $field, 'expected' => $value, 'got' => $got[$field] ?? null];
                }
            }
        }

        return $differences;
    }
}
