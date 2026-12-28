<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Fixtures\PersonalDataApp\src;

use Middag\Framework\Privacy\Contract\PersonalDataPlaceInterface;
use Middag\Framework\Privacy\PlaceErasure;

/**
 * @internal
 */
final class ProfilePlace implements PersonalDataPlaceInterface
{
    public static function name(): string
    {
        return 'app.profiles';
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
