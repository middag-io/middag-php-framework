<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Privacy\Fixture;

use Middag\Framework\Privacy\Contract\PersonalDataPlaceInterface;
use Middag\Framework\Privacy\PlaceErasure;

/**
 * A place whose name is not a code.
 *
 * @internal
 */
final class BadNamePlace implements PersonalDataPlaceInterface
{
    public static function name(): string
    {
        return 'Orders of Ana';
    }

    public function export(int|string $person): iterable
    {
        return [];
    }

    public function erase(int|string $person): PlaceErasure
    {
        return PlaceErasure::nothing();
    }
}
