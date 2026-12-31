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

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionEnum;

/**
 * "Enum evolution" in API-STABILITY.md names every `@api` enum once, as a
 * control enum or as an open one: the kind says whether a new value is a MAJOR
 * or a MINOR, and an enum in no list promises neither.
 *
 * @internal
 */
final class EnumEvolutionListTest extends TestCase
{
    #[Test]
    public function everyPublicEnumIsInExactlyOneOfTheTwoLists(): void
    {
        $enums = array_values(array_filter(
            StabilityScanner::scan(dirname(__DIR__, 2) . '/src')['api'],
            enum_exists(...),
        ));
        $listed = [...$this->listed('Control enums'), ...$this->listed('Open enums')];
        sort($listed);

        self::assertNotEmpty($enums, 'no @api enum found: the scan is broken');
        self::assertSame($enums, $listed);
    }

    #[Test]
    public function anOpenEnumSaysSoInItsOwnText(): void
    {
        foreach ($this->listed('Open enums') as $enum) {
            self::assertTrue(enum_exists($enum));
            self::assertMatchesRegularExpression('/\bopen enum\b|\benum is open\b/', (string) (new ReflectionEnum($enum))->getDocComment(), $enum);
        }
    }

    /**
     * The enums that the bullet of a kind names.
     *
     * @return list<string>
     */
    private function listed(string $kind): array
    {
        $document = (string) file_get_contents(dirname(__DIR__, 2) . '/API-STABILITY.md');
        self::assertSame(1, preg_match('/^- \*\*' . $kind . '\*\*.*$/m', $document, $bullet), $kind);
        preg_match_all('/`((?:\w+\\\)+\w+)`/', $bullet[0], $names);

        return array_map(static fn (string $name): string => 'Middag\Framework\\' . $name, $names[1]);
    }
}
