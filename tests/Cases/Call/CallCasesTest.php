<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Call;

use Middag\Framework\Tests\Cases\CaseTestCase;

/** @internal */
final class CallCasesTest extends CaseTestCase
{
    protected static function set(): string
    {
        return 'call';
    }

    protected static function known(): array
    {
        return [];
    }

    protected function adapter(array $suite, array $case, string $path): CallAdapter
    {
        return new CallAdapter($suite, $case);
    }
}
