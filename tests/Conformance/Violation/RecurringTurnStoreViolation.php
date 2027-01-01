<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Conformance\Violation;

use Middag\Framework\Bus\Conformance\RecurringTurnStoreConformanceTestCase;
use Middag\Framework\Bus\Contract\RecurringTurnStoreInterface;

/**
 * A store that writes over what another process wrote.
 *
 * @internal
 */
final class RecurringTurnStoreViolation extends RecurringTurnStoreConformanceTestCase implements ViolatesTheKit
{
    private ?RecurringTurnStoreInterface $store = null;

    public static function brokenClauses(): array
    {
        return ['itChangesOnlyWhatItWasToldThatIsThere', 'whatWasTakenOutIsGone'];
    }

    protected function createStore(): RecurringTurnStoreInterface
    {
        return $this->store ??= new class implements RecurringTurnStoreInterface {
            /** @var array<string, null|string> */
            private array $kept = [];

            public function get(string $id): ?string
            {
                return $this->kept[$id] ?? null;
            }

            public function swap(string $id, ?string $from, ?string $to): bool
            {
                $this->kept[$id] = $to;

                return true;
            }
        };
    }
}
