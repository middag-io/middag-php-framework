<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\RateLimit;

use Middag\Framework\Tests\Cases\CaseTestCase;
use Middag\Framework\Tests\Cases\Known;
use Middag\Framework\Tests\Cases\Outcome;
use Middag\Framework\Tests\Cases\Symfony;
use Middag\Framework\Tests\Cases\TemporaryProject;

/** @internal */
final class RateLimitCasesTest extends CaseTestCase
{
    private TemporaryProject $project;

    protected function setUp(): void
    {
        $this->project = TemporaryProject::from(__DIR__ . '/App');
    }

    protected function tearDown(): void
    {
        $this->project->remove();
    }

    protected static function set(): string
    {
        return 'rate-limit';
    }

    protected static function known(): array
    {
        // From 7.4.22, the limiter of Symfony tells the whole wait.
        return Symfony::isAtLeast('7.4.22', 'symfony/rate-limiter') ? [] : array_fill_keys(['r02', 'r03'], new Known(Outcome::Fails, 'With symfony/rate-limiter before 7.4.22, the wait that is told is shorter than the one that is needed, so who comes back then is refused again.', [2 => ['status']]));
    }

    protected function adapter(array $suite, array $case, string $path): RateLimitAdapter
    {
        return new RateLimitAdapter($suite, $this->project->directory);
    }
}
