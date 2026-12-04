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

use Middag\Framework\Persistence\Event\Saving;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Tests\Persistence\Fixture\Gadget;
use Middag\Framework\Tests\Persistence\Fixture\GadgetDatabase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * FW-013 `withoutEvents()` / `saveQuietly()`.
 *
 * @internal
 */
#[CoversClass(Model::class)]
final class ModelWithoutEventsTest extends TestCase
{
    private int $saving = 0;

    protected function setUp(): void
    {
        Model::resetSlot();
        Model::setConnection(GadgetDatabase::create());
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(Saving::class, function (): void {
            ++$this->saving;
        });
        Model::setEventDispatcher($dispatcher);
        $this->saving = 0;
    }

    protected function tearDown(): void
    {
        Model::resetSlot();
    }

    #[Test]
    public function withoutEventsSilencesEveryModelAndReturnsTheResult(): void
    {
        $result = Model::withoutEvents(static function (): string {
            (new Gadget(['name' => 'a']))->save();
            (new Gadget(['name' => 'b']))->save();

            return 'done';
        });

        self::assertSame('done', $result);
        self::assertSame(0, $this->saving);

        (new Gadget(['name' => 'c']))->save();
        self::assertSame(1, $this->saving, 'events fire again after it returns');
    }

    #[Test]
    public function saveQuietlyIsWithoutEventsAroundSave(): void
    {
        self::assertTrue((new Gadget(['name' => 'q']))->saveQuietly());
        self::assertSame(0, $this->saving);
    }

    #[Test]
    public function theCounterDropsAfterAnException(): void
    {
        try {
            Model::withoutEvents(static function (): never {
                throw new RuntimeException('boom');
            });
            self::fail('the exception must propagate');
        } catch (RuntimeException) {
        }

        self::assertSame(0, (new ReflectionProperty(Model::class, 'mutedEvents'))->getValue());
        (new Gadget(['name' => 'x']))->save();
        self::assertSame(1, $this->saving);
    }

    #[Test]
    public function nestedCallsKeepTheModelSilentUntilTheOuterReturns(): void
    {
        Model::withoutEvents(function (): void {
            Model::withoutEvents(static fn (): null => null);
            (new Gadget(['name' => 'x']))->save();
        });

        self::assertSame(0, $this->saving);
    }
}
