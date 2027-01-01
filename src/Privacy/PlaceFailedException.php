<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Privacy;

use Middag\Framework\Exception\MiddagInfrastructureException;
use Throwable;

/**
 * One place failed to export or to erase. It names the place and the class of
 * the failure. The original exception is left out, also as the previous one,
 * because its text may hold data of the person and a log would write it.
 *
 * @api
 */
final class PlaceFailedException extends MiddagInfrastructureException
{
    /**
     * @param string                  $place   the name of the place
     * @param class-string<Throwable> $failure the class of the original exception
     */
    public function __construct(
        public readonly string $place,
        public readonly string $failure,
    ) {
        parent::__construct(\sprintf('The place "%s" of personal data failed with %s. The text of the failure is left out, because it may hold data of the person.', $place, $failure));
    }
}
