<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Cache;

use Middag\Framework\Tests\Cases\CaseTestCase;
use Middag\Framework\Tests\Cases\Known;
use Middag\Framework\Tests\Cases\Outcome;
use Middag\Framework\Tests\Cases\TemporaryProject;

/** @internal */
final class CacheCasesTest extends CaseTestCase
{
    private ?TemporaryProject $project = null;

    protected function tearDown(): void
    {
        $this->project?->remove();
    }

    protected static function set(): string
    {
        return 'cache';
    }

    protected static function known(): array
    {
        return [
            'k06' => new Known(Outcome::Missing, 'The library keeps whatever the area accepts, and does not know a secret. Its documentation says not to keep one.', [2 => ['kept'], 3 => ['from', 'kept']]),
            'k21' => new Known(Outcome::NotHere, 'Nobody runs it. An area has no group. With a pool that has tags, the application writes the name of the group, and the customer in it.', notRun: [1, 2, 3, 4, 5]),
            'k22' => new Known(Outcome::NotHere, 'Nobody runs it. An area has no group. The number of one is of the pool with tags that the application binds, which is of Symfony.', notRun: [1, 2, 3, 4, 5, 6]),
        ];
    }

    protected function adapter(array $suite, array $case, string $path): CacheAdapter
    {
        $this->project = TemporaryProject::from(__DIR__ . '/App');

        return new CacheAdapter($suite, $case, $this->project->directory);
    }
}
