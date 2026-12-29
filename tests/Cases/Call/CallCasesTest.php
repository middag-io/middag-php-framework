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
            'h34' => new Known(Outcome::Fails, 'Decided: an answer whose status arrived is an answer, also when it is a 500. So the caller reads the status, and no exception says that nobody knows if the write was done.', [1 => ['outcome']]),
            'h36' => new Known(Outcome::NotHere, 'The library gives the status. Which one is good is of the code that reads it, and the client takes no list of them.', [2 => ['outcome', 'code']]),
            'h37' => new Known(Outcome::Fails, 'Decided: an answer whose status arrived is an answer. Content that cannot be read is the exception of Symfony for that, also for a write, and it does not say that nobody knows if the write was done.', [2 => ['outcome']]),
        ];
    }

    protected function adapter(array $suite, array $case, string $path): CallAdapter
    {
        return new CallAdapter($suite, $case);
    }
}
