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

use Middag\Framework\Privacy\PlaceErasure;

final class StudentPlace extends Place
{
    public static function name(): string
    {
        return 'student';
    }

    protected function eraseRows(array $rows): PlaceErasure
    {
        $named = array_filter($rows, static fn (array $row): bool => $row['text'] !== null);

        foreach (array_keys($named) as $id) {
            Rows::$all[$id]['text'] = null;
        }

        return PlaceErasure::of(anonymized: count($named));
    }
}
