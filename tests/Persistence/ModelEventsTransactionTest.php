<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Persistence;

use Middag\Framework\Database\PdoConnectionAdapter;
use Middag\Framework\Persistence\Event\Created;
use Middag\Framework\Persistence\Event\Saving;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Tests\Persistence\Fixture\Gadget;
use Middag\Framework\Tests\Persistence\Fixture\GadgetDatabase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * FW-013: events fire inside the surrounding transaction; a throwing listener
 * aborts the operation; there is no after-commit dispatch.
 *
 * @internal
 */
#[CoversClass(Model::class)]
final class ModelEventsTransactionTest extends TestCase
{
    private PdoConnectionAdapter $adapter;

    private EventDispatcher $dispatcher;

    protected function setUp(): void
    {
        Model::resetSlot();
        $this->adapter = GadgetDatabase::create();
        Model::setConnection($this->adapter);
        $this->dispatcher = new EventDispatcher();
        Model::setEventDispatcher($this->dispatcher);
    }

    protected function tearDown(): void
    {
        Model::resetSlot();
    }

    #[Test]
    public function aThrowingListenerAbortsTheSaveAndIsNotSwallowed(): void
    {
        $this->dispatcher->addListener(Saving::class, static function (): never {
            throw new RuntimeException('listener failed');
        });

        try {
            (new Gadget(['name' => 'x']))->save();
            self::fail('the listener exception must propagate');
        } catch (RuntimeException $runtimeException) {
            self::assertSame('listener failed', $runtimeException->getMessage());
        }

        self::assertSame(4, Gadget::query()->count());
    }

    #[Test]
    public function insideTransactionTheThrowRollsTheWriteBack(): void
    {
        $this->dispatcher->addListener(Created::class, static function (): never {
            throw new RuntimeException('after the insert');
        });

        try {
            $this->adapter->transaction(static function (): void {
                (new Gadget(['name' => 'rolled-back']))->save();
            });
            self::fail('the exception must propagate through transaction()');
        } catch (RuntimeException) {
        }

        self::assertSame(4, Gadget::query()->count(), 'the insert was rolled back');
    }

    #[Test]
    public function createdRunsEvenIfTheTransactionRollsBackLater(): void
    {
        $created = 0;
        $this->dispatcher->addListener(Created::class, static function () use (&$created): void {
            ++$created;
        });

        try {
            $this->adapter->transaction(static function (): never {
                (new Gadget(['name' => 'x']))->save();

                throw new RuntimeException('late failure');
            });
        } catch (RuntimeException) {
        }

        self::assertSame(1, $created, 'there is no after-commit dispatch: created fired before the rollback');
        self::assertSame(4, Gadget::query()->count());
    }
}
