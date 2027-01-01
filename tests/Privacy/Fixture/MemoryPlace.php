<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Privacy\Fixture;

use Middag\Framework\Privacy\Contract\PersonalDataPlaceInterface;
use Middag\Framework\Privacy\PlaceErasure;
use Throwable;

/**
 * A place in memory. With a failure, an export fails after the first item and
 * an erasure fails before it erases.
 *
 * @internal
 */
final class MemoryPlace implements PersonalDataPlaceInterface
{
    public int $read = 0;

    /**
     * @param array<int|string, list<string>> $texts person => texts
     */
    public function __construct(
        public array $texts = [],
        public ?Throwable $failure = null,
    ) {}

    public static function name(): string
    {
        return 'memory';
    }

    public function export(int|string $person): iterable
    {
        foreach ($this->texts[$person] ?? [] as $text) {
            ++$this->read;

            yield ['text' => $text];

            if ($this->failure instanceof Throwable) {
                throw $this->failure;
            }
        }
    }

    public function erase(int|string $person): PlaceErasure
    {
        if ($this->failure instanceof Throwable) {
            throw $this->failure;
        }

        $erased = count($this->texts[$person] ?? []);
        unset($this->texts[$person]);

        return PlaceErasure::of(erased: $erased);
    }
}
