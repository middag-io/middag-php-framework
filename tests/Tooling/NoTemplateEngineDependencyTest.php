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
 * The framework renders through controllers and Inertia, never through a
 * template engine (FW-005): none of the engines the record names is required,
 * in `require` or in `require-dev`, by `composer.json`.
 *
 * @internal
 */
#[CoversNothing]
final class NoTemplateEngineDependencyTest extends TestCase
{
    private const array ENGINES = [
        'twig/twig',
        'symfony/twig-bundle',
        'symfony/twig-bridge',
        'illuminate/view',
        'mustache/mustache',
        'smarty/smarty',
        'latte/latte',
    ];

    #[Test]
    public function noTemplateEngineIsRequired(): void
    {
        $composer = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/composer.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($composer);

        $declared = array_keys(array_merge(
            (array) ($composer['require'] ?? []),
            (array) ($composer['require-dev'] ?? []),
        ));

        self::assertNotSame([], $declared, 'composer.json declares no dependency: the read is broken');
        self::assertSame([], array_values(array_intersect(self::ENGINES, $declared)), 'a template engine is a dependency of the framework');
    }
}
