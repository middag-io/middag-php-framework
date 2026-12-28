<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Conformance\Violation;

use Closure;
use Middag\Framework\Bus\Conformance\RecurringTurnConformanceTestCase;
use Middag\Framework\Bus\Contract\RecurringTurnInterface;
use Middag\Framework\Bus\Schedule\RecurringCommandDeclaration;

/**
 * A turn that every run gets, also over another one.
 *
 * @internal
 */
final class RecurringTurnViolation extends RecurringTurnConformanceTestCase implements ViolatesTheKit
{
    public static function brokenClauses(): array
    {
        return ['theWorkDoesNotRunOverAnotherRun'];
    }

    protected function createTurn(): RecurringTurnInterface
    {
        return new class implements RecurringTurnInterface {
            public function run(RecurringCommandDeclaration $declaration, Closure $work): bool
            {
                $work();

                return true;
            }
        };
    }

    protected function whileAnotherProcessRuns(RecurringCommandDeclaration $declaration, callable $meanwhile): void
    {
        self::assertTrue($this->createTurn()->run($declaration, static fn () => $meanwhile()));
    }
}
