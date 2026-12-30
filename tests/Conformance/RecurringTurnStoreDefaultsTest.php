<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Conformance;

use Middag\Framework\Bus\Conformance\RecurringTurnStoreConformanceTestCase;
use Middag\Framework\Bus\Contract\RecurringTurnStoreInterface;
use Middag\Framework\Bus\Schedule\CacheTurnStore;
use PDO;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Cache\Adapter\PdoAdapter;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\PdoStore;

/**
 * @internal
 */
final class RecurringTurnStoreDefaultsTest extends RecurringTurnStoreConformanceTestCase
{
    private ?PDO $database = null;

    #[Test]
    public function twoApplicationsInOneCacheHaveEachItsTurn(): void
    {
        $one = $this->createStore();
        $other = new CacheTurnStore(new LockFactory(new PdoStore($this->database ?? new PDO('sqlite::memory:'))), new PdoAdapter($this->database ?? new PDO('sqlite::memory:')), 'another');

        self::assertTrue($one->swap('same', null, 'one'));
        self::assertNull($other->get('same'));
        self::assertTrue($other->swap('same', null, 'other'));
        self::assertSame('one', $one->get('same'));
    }

    protected function createStore(): RecurringTurnStoreInterface
    {
        $this->database ??= new PDO('sqlite::memory:');

        return new CacheTurnStore(new LockFactory(new PdoStore($this->database)), new PdoAdapter($this->database), 'app');
    }
}
