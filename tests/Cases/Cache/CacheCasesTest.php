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
        return [];
    }

    protected function adapter(array $suite, array $case, string $path): CacheAdapter
    {
        $this->project = TemporaryProject::from(__DIR__ . '/App');

        return new CacheAdapter($suite, $case, $this->project->directory);
    }
}
