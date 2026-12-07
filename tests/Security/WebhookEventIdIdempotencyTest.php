<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Security;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\CacheItem;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * FW-023: the documented event-id recipe for providers without a timestamp. It
 * is best effort, not a lock: the guarantee that holds is a unique key in the
 * component's database.
 *
 * @internal
 */
#[CoversNothing]
final class WebhookEventIdIdempotencyTest extends TestCase
{
    #[Test]
    public function aHandlerRunsOncePerEventIdInSequence(): void
    {
        $cache = new ArrayAdapter();
        $runs = 0;
        $handle = static function () use (&$runs): int {
            return ++$runs;
        };

        self::assertSame(1, $this->handleOnce($cache, 'evt_1', $handle));
        self::assertSame(1, $this->handleOnce($cache, 'evt_1', $handle), 'the redelivery gets the stored result');
        self::assertSame(1, $runs);

        self::assertSame(2, $this->handleOnce($cache, 'evt_2', $handle), 'another id runs again');
        self::assertSame(2, $runs);
    }

    #[Test]
    public function anIdWithReservedCharactersIsAccepted(): void
    {
        $cache = new ArrayAdapter();
        $runs = 0;
        $handle = static function () use (&$runs): bool {
            ++$runs;

            return true;
        };

        // "{}()/\@:" are refused by the cache key validation when used raw.
        $id = 'evt:{1}(a)/b\c@d';

        $this->handleOnce($cache, $id, $handle);
        $this->handleOnce($cache, $id, $handle);

        self::assertSame(1, $runs);

        // The raw id would be refused by the key validation; the hashed key the
        // recipe uses has none of the reserved characters. Asserted directly:
        // ArrayAdapter validates keys only when zend.assertions is on.
        self::assertNotFalse(strpbrk('webhook.' . $id, CacheItem::RESERVED_CHARACTERS));
        self::assertFalse(strpbrk('webhook.' . hash('xxh128', $id), CacheItem::RESERVED_CHARACTERS));
    }

    #[Test]
    public function betaZeroNeverRecomputesEarly(): void
    {
        $cache = new ArrayAdapter();
        $runs = 0;
        $handle = static function () use (&$runs): int {
            return ++$runs;
        };

        for ($i = 0; $i < 200; ++$i) {
            $this->handleOnce($cache, 'evt_x', $handle);
        }

        self::assertSame(1, $runs);
    }

    /**
     * The recipe exactly as the ADR documents it.
     */
    private function handleOnce(CacheInterface $cache, string $eventId, callable $handle): mixed
    {
        return $cache->get('webhook.' . hash('xxh128', $eventId), static function (CacheItemInterface $item) use ($handle): mixed {
            $item->expiresAfter(86400);

            return $handle();
        }, beta: 0);
    }
}
