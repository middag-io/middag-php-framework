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
use Middag\Framework\Privacy\StoredMessagesPlace;

/**
 * The place of an application over the messages, in place of the one of the library.
 *
 * @internal
 */
final class OwnMessagesPlace implements PersonalDataPlaceInterface
{
    public static function name(): string
    {
        return StoredMessagesPlace::name();
    }

    public function export(int|string $person): iterable
    {
        yield ['mine' => $person];
    }

    public function erase(int|string $person): PlaceErasure
    {
        return PlaceErasure::of(erased: 41);
    }
}
