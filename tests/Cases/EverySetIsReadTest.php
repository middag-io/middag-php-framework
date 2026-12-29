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

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A set that a new version of `middag-io/test-cases` brings does not go unseen.
 *
 * @internal
 */
final class EverySetIsReadTest extends TestCase
{
    /** Between two systems, with both sides: the library alone is not one of them. */
    private const array ELSEWHERE = ['integration'];

    #[Test]
    public function eachFileOfThePackageHasItsTests(): void
    {
        $sets = array_map(static fn (string $file): string => basename($file, '-cases.json'), glob(CaseSet::folder() . '/*-cases.json') ?: []);
        $read = array_filter($sets, static function (string $set): bool {
            $name = str_replace('-', '', ucwords($set, '-'));

            return is_file(__DIR__ . "/{$name}/{$name}CasesTest.php");
        });

        self::assertNotSame([], $read);
        self::assertSame(self::ELSEWHERE, array_values(array_diff($sets, $read)));
    }
}
