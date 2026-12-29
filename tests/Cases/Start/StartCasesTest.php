<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Start;

use Middag\Framework\Tests\Cases\CaseTestCase;
use Middag\Framework\Tests\Cases\Known;
use Middag\Framework\Tests\Cases\Outcome;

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
        return [
            'a05' => new Known(Outcome::Fails, '`debug` has no default, so an application that does not say it does not start. The second step, the environment, is as the case says.', [1 => ['started', 'details']]),
            'a28' => new Known(Outcome::Fails, '`accessDefault` has no default, so an application that does not say it does not start. The second step is as the case says: with a sign-in, the open one is refused.', [1 => ['started', 'access']]),
        ];
    }

    protected function adapter(array $suite, array $case, string $path): StartAdapter
    {
        return $this->adapter = new StartAdapter();
    }
}
