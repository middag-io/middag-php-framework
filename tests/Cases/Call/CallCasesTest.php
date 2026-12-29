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
use Middag\Framework\Tests\Cases\Known;
use Middag\Framework\Tests\Cases\Outcome;

/** @internal */
final class CallCasesTest extends CaseTestCase
{
    protected static function set(): string
    {
        return 'call';
    }

    protected static function known(): array
    {
        return [
            'h34' => new Known(Outcome::Missing, 'The library says the status, and gives no name to this end of a call.'),
            'h37' => new Known(Outcome::Missing, 'The library says the status, and gives no name to this end of a call.'),
        ];
    }

    protected function adapter(array $suite, array $case, string $path): CallAdapter
    {
        return new CallAdapter($suite, $case);
    }
}
