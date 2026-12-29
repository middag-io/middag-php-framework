<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\PersonalData\App\src;

use Fiber;
use Middag\Framework\Privacy\Contract\PersonalDataPlaceInterface;
use Middag\Framework\Privacy\PlaceErasure;
use RuntimeException;

/** Each place of the application, by what its erasure does. */
abstract class Place implements PersonalDataPlaceInterface
{
    public function export(int|string $person): iterable
    {
        $this->failWhenAsked();

        foreach (Rows::of(static::name(), (string) $person) as $id => $row) {
            yield ['id' => $id, 'text' => $row['text']];
        }
    }

    public function erase(int|string $person): PlaceErasure
    {
        if (Rows::$diesAfter !== null && Rows::$erased++ === Rows::$diesAfter) {
            Fiber::suspend();
        }
        $this->failWhenAsked();

        return $this->eraseRows(Rows::of(static::name(), (string) $person));
    }

    /** @param array<string, array<string, mixed>> $rows */
    abstract protected function eraseRows(array $rows): PlaceErasure;

    /** @param array<string, array<string, mixed>> $rows */
    protected function delete(array $rows): PlaceErasure
    {
        Rows::$all = array_diff_key(Rows::$all, $rows);

        return PlaceErasure::of(erased: count($rows));
    }

    /**
     * The row stays, and what says who it was goes.
     *
     * @param array<string, array<string, mixed>> $rows
     */
    protected function detach(array $rows): PlaceErasure
    {
        $rows = array_filter($rows, static fn (array $row): bool => !$row['detached']);

        foreach (array_keys($rows) as $id) {
            Rows::$all[$id]['detached'] = true;
        }

        return PlaceErasure::of(anonymized: count($rows));
    }

    private function failWhenAsked(): void
    {
        if (Rows::$fails === static::name()) {
            throw new RuntimeException('The place does not answer.');
        }
    }
}
