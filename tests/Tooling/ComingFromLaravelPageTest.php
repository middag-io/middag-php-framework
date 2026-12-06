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
 * The "Coming from Laravel" page states the rule and has a section for every
 * API that borrows a Laravel name.
 *
 * @internal
 */
#[CoversNothing]
final class ComingFromLaravelPageTest extends TestCase
{
    private const array SECTIONS = ['The rule', 'Facades', 'Form requests', '`validated()`', 'Flash with redirect', 'Model', 'Collection', 'Route middleware'];

    #[Test]
    public function everyAuditedApiHasASection(): void
    {
        $page = (string) file_get_contents(\dirname(__DIR__, 2) . '/docs/coming-from-laravel.md');
        $missing = array_values(array_filter(self::SECTIONS, static fn (string $title): bool => !str_contains($page, "\n## " . $title . "\n")));

        self::assertSame([], $missing);
    }

    #[Test]
    public function theIndexLinksThePage(): void
    {
        self::assertStringContainsString('(coming-from-laravel.md)', (string) file_get_contents(\dirname(__DIR__, 2) . '/docs/index.md'));
    }
}
