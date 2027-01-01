<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Bus\Schedule;

use Middag\Framework\Bus\Contract\RecurringTurnStoreInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * The turns of queued runs in an application with no host: in the state of its
 * schedules. A cache has no "change it only if", so a short lock is around it.
 *
 * @internal
 */
final readonly class CacheTurnStore implements RecurringTurnStoreInterface
{
    public function __construct(private LockFactory $locks, private CacheInterface $state, private string $application) {}

    public function get(string $id): ?string
    {
        return $this->state->get($this->name($id), static function (ItemInterface $item, bool &$save): ?string {
            $save = false;

            return null;
        });
    }

    public function swap(string $id, ?string $from, ?string $to): bool
    {
        $lock = $this->locks->createLock($this->name($id) . '.swap', 30);
        $lock->acquire(true);

        try {
            if ($this->get($id) !== $from) {
                return false;
            }

            if ($to === null) {
                $this->state->delete($this->name($id));
            } else {
                $this->state->get($this->name($id), static fn (): string => $to, INF);
            }

            return true;
        } finally {
            $lock->release();
        }
    }

    private function name(string $id): string
    {
        return 'queued_turn_' . hash('xxh128', $this->application . "\n" . $id);
    }
}
