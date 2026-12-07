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

    /**
     * Composer never enforces a suggest constraint, so every optional package
     * whose version an `@api` type depends on carries the floor as a
     * `conflict`. The host adapters and the PHPUnit base of the kits are left
     * out: an adapter pins the framework itself, and a host suite on another
     * PHPUnit must still install the framework.
     */
    #[Test]
    public function everyVersionedSuggestionHasAConflictFloor(): void
    {
        $composer = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/composer.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($composer);
        $conflict = (array) ($composer['conflict'] ?? []);
        $missing = [];

        foreach ((array) ($composer['suggest'] ?? []) as $package => $text) {
            if (!is_string($package) || !is_string($text) || preg_match('/\(\^[0-9]/', $text) !== 1) {
                continue;
            }

            if (str_starts_with($package, 'middag-io/') || $package === 'phpunit/phpunit') {
                continue;
            }

            if (!isset($conflict[$package])) {
                $missing[] = $package;
            }
        }

        self::assertSame([], $missing, 'a versioned suggestion without a conflict floor');
        self::assertSame('<4.4.5', $conflict['doctrine/dbal'] ?? null);
    }
}
