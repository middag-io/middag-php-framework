<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Bus\Attribute;

use Attribute;
use InvalidArgumentException;
use Middag\Framework\Bus\DeliveryPolicy;
use Middag\Framework\Bus\Enum\OnLost;

/**
 * Declares, on the class of a message, what happens when its delivery is lost
 * and how long the work may take in all, from its first dispatch to its last
 * try.
 *
 * A part that is left null takes the default of {@see DeliveryPolicy}.
 * An application declares the same for a type that it cannot annotate, such
 * as a message of another library, and what the application says comes first.
 *
 * @api
 */
#[Attribute(Attribute::TARGET_CLASS)]
final readonly class Delivery
{
    /**
     * @param null|OnLost $onLost          to repeat or to hold; null takes the default, and counts as not declared
     * @param null|int    $deadlineSeconds the total time of the work, in seconds; null takes the default
     */
    public function __construct(
        public ?OnLost $onLost = null,
        public ?int $deadlineSeconds = null,
    ) {
        if (null !== $deadlineSeconds && $deadlineSeconds < 1) {
            throw new InvalidArgumentException('#[Delivery] "deadlineSeconds" is at least 1 second.');
        }
    }
}
