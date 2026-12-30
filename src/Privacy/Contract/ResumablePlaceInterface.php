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

use Middag\Framework\Privacy\ErasurePart;
use Middag\Framework\Privacy\ExportPart;
use Middag\Framework\Privacy\PersonalData;

/**
 * A place that has to read much to find what is of one person, and can do it in
 * parts. It is optional: a place that finds its data by the person needs none.
 *
 * A host whose privacy tool runs inside web requests, each with a limit of time,
 * asks for one part in each ({@see PersonalData::exportPart()}).
 *
 * @api
 */
interface ResumablePlaceInterface extends PersonalDataPlaceInterface
{
    /**
     * Some of what `export()` gives. It reads a limited amount, so it may have no
     * item and still not be the last part.
     *
     * @param null|string $after the `next` of the part before, or null for the first one
     */
    public function exportPart(int|string $person, ?string $after = null): ExportPart;

    /**
     * Some of what `erase()` does, with the numbers of this part only.
     *
     * @param null|string $after the `next` of the part before, or null for the first one
     */
    public function erasePart(int|string $person, ?string $after = null): ErasurePart;
}
