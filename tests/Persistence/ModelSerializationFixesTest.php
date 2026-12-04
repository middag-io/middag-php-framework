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

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Middag\Framework\Persistence\Event\Saving;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Tests\Persistence\Fixture\Gadget;
use Middag\Framework\Tests\Persistence\Fixture\GadgetDatabase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * FW-013: date casts serialize as strings (`serializeDate()`), fill() skips
 * integer keys, and withoutEvents() never leaves the mute counter negative.
 *
 * @internal
 */
#[CoversClass(Model::class)]
final class ModelSerializationFixesTest extends TestCase
{
    protected function tearDown(): void
    {
        Model::resetSlot();
    }

    #[Test]
    public function dateCastsSerializeAsIsoStringsInToArrayAndJson(): void
    {
        $model = $this->dated();
        $model->setAttribute('at', '2026-03-04 05:06:07');
        $model->setAttribute('imm', new DateTimeImmutable('2026-03-04 05:06:07', new DateTimeZone('America/Sao_Paulo')));
        $model->setAttribute('day', '2026-03-04 15:00:00');
        $model->setAttribute('seen', '2026-03-04 05:06:07');

        $array = $model->toArray();

        self::assertSame('2026-03-04T05:06:07.000000Z', $array['at']);
        self::assertSame('2026-03-04T08:06:07.000000Z', $array['imm']);
        self::assertSame('2026-03-04T00:00:00.000000Z', $array['day']);
        self::assertIsInt($array['seen']);
        self::assertSame(
            '{"at":"2026-03-04T05:06:07.000000Z","imm":"2026-03-04T08:06:07.000000Z","day":"2026-03-04T00:00:00.000000Z","seen":' . $array['seen'] . '}',
            json_encode($model, JSON_THROW_ON_ERROR),
        );
        // The attribute itself still reads as a date object.
        self::assertInstanceOf(DateTimeImmutable::class, $model->getAttribute('at'));
    }

    #[Test]
    public function serializeDateCanBeOverridden(): void
    {
        $model = new class extends Model {
            protected string $table = 'x';

            /** @var array<string, string> */
            protected array $casts = ['at' => 'datetime'];

            protected function serializeDate(DateTimeInterface $date): string
            {
                return $date->format('d/m/Y');
            }
        };
        $model->setAttribute('at', '2026-03-04 05:06:07');

        self::assertSame(['at' => '04/03/2026'], $model->toArray());
    }

    #[Test]
    public function fillSkipsIntegerKeys(): void
    {
        $gadget = new Gadget();
        $gadget->fill(['ignored', 'name' => 'a', 5 => 'x']);

        self::assertSame('a', $gadget->getAttribute('name'));
        self::assertSame(['name' => 'a'], $gadget->getAttributes());
    }

    #[Test]
    public function aResetInsideWithoutEventsLeavesTheCounterAtZero(): void
    {
        Model::setConnection(GadgetDatabase::create());
        $saving = 0;
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(Saving::class, static function () use (&$saving): void {
            ++$saving;
        });

        Model::withoutEvents(static function () use ($dispatcher): void {
            Model::resetSlot();
            Model::setConnection(GadgetDatabase::create());
            Model::setEventDispatcher($dispatcher);
        });

        Model::withoutEvents(static function (): void {
            (new Gadget(['name' => 'quiet']))->save();
        });
        self::assertSame(0, $saving, 'the second withoutEvents() mutes');

        (new Gadget(['name' => 'loud']))->save();
        self::assertSame(1, $saving, 'events fire again outside');
    }

    private function dated(): Model
    {
        return new class extends Model {
            protected string $table = 'x';

            /** @var array<string, string> */
            protected array $casts = [
                'at' => 'datetime',
                'imm' => 'immutable_datetime',
                'day' => 'date',
                'seen' => 'timestamp',
            ];
        };
    }
}
