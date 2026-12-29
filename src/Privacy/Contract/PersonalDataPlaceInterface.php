<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Privacy\Contract;

use Middag\Framework\Filesystem\Contract\OpenFileInterface;
use Middag\Framework\Privacy\Conformance\PersonalDataPlaceConformanceTestCase;
use Middag\Framework\Privacy\PersonalData;
use Middag\Framework\Privacy\PlaceErasure;

/**
 * One place where a module keeps data of a person: a table, a folder of files,
 * the queue. A module writes one class for each place, and one that keeps no
 * data of a person writes none. {@see PersonalData} calls all of them.
 *
 * A class that implements this and is a service of the container is found by
 * itself. Two places with the same name fail when the container compiles.
 *
 * `$person` is only the identifier, the same in every place: the id of the
 * account, never an e-mail or a name. A place finds its data by it alone, in
 * every customer of the application, and never by what another place holds: the
 * order of the places is not promised.
 *
 * {@see PersonalDataPlaceConformanceTestCase} is the kit that a module runs
 * over its own class.
 *
 * @api
 */
interface PersonalDataPlaceInterface
{
    /**
     * The name of the place, such as `shop.orders`. It starts with a lower-case
     * letter and has only lower-case letters, digits, `.`, `_` and `-`. It goes
     * to the answer and to the log, and does not change.
     *
     * It is static, so the names are known without building any place.
     */
    public static function name(): string;

    /**
     * What this place has about the person, one item at a time, and about nobody
     * else. No item when it has nothing.
     *
     * An item is a list of named fields. A value is a text, a number, true or
     * false, null, an array of these, or an {@see OpenFileInterface} for the
     * content of a file, which who receives it reads in pieces and closes.
     *
     * An export may be large: give each item with `yield`, read in parts. While
     * the data does not change, the items come in the same order, so a host can
     * ask for them page by page.
     *
     * @return iterable<array<string, mixed>>
     */
    public function export(int|string $person): iterable;

    /**
     * Erase what this place has about the person, or make it anonymous, and say
     * what happened. What stays with the person in it is counted as kept, with
     * its reason, or as expiring, with the days, when it is gone by itself. A
     * thing of others that only pointed to the person is detached.
     *
     * It may be called again, to complete a request that stopped halfway: when
     * there is nothing left, it answers so and never fails.
     */
    public function erase(int|string $person): PlaceErasure;
}
