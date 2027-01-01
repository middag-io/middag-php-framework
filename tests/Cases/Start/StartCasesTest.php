<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Start;

use Middag\Framework\Tests\Cases\CaseTestCase;

/** @internal */
final class StartCasesTest extends CaseTestCase
{
    private ?StartAdapter $adapter = null;

    protected function tearDown(): void
    {
        $this->adapter?->remove();
    }

    protected static function set(): string
    {
        return 'start';
    }

    protected static function known(): array
    {
        return [];
    }

    protected function adapter(array $suite, array $case, string $path): StartAdapter
    {
        return $this->adapter = new StartAdapter();
    }
}
