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
 * FW-013: the framework ships its own query builder over the connection seam,
 * so `composer.json` neither requires nor suggests `illuminate/*` for it.
 *
 * @internal
 */
#[CoversNothing]
final class ComposerSuggestTest extends TestCase
{
    #[Test]
    public function composerJsonHasNoIlluminateDatabaseSuggestion(): void
    {
        $composer = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/composer.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($composer);

        $suggest = (array) ($composer['suggest'] ?? []);
        self::assertNotSame([], $suggest, 'composer.json has no suggest block: the read is broken');

        $declared = array_keys(array_merge(
            (array) ($composer['require'] ?? []),
            (array) ($composer['require-dev'] ?? []),
            $suggest,
        ));

        self::assertSame([], array_values(array_filter($declared, static fn (string $name): bool => $name === 'illuminate/database')));
    }
}
