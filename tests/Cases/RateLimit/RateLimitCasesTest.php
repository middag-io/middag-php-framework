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
use Middag\Framework\Tests\Cases\Symfony;
use Middag\Framework\Tests\Cases\TemporaryProject;

/** @internal */
final class RateLimitCasesTest extends CaseTestCase
{
    private TemporaryProject $project;

    protected function setUp(): void
    {
        if (!Symfony::isAtLeast('7.4.22', 'symfony/rate-limiter')) {
            self::markTestSkipped('The older limiter rounds down the wait that it tells, so a case passes or not by the moment of the call.');
        }

        $this->project = TemporaryProject::from(__DIR__ . '/App');
    }

    protected function tearDown(): void
    {
        ($this->project ?? null)?->remove();
    }

    protected static function set(): string
    {
        return 'rate-limit';
    }

    protected static function known(): array
    {
        return [];
    }

    protected function adapter(array $suite, array $case, string $path): RateLimitAdapter
    {
        return new RateLimitAdapter($suite, $this->project->directory);
    }
}
