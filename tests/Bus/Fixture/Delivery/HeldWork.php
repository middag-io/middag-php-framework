<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Bus\Fixture\Delivery;

use Middag\Framework\Bus\Attribute\Delivery;
use Middag\Framework\Bus\Enum\OnLost;

/**
 * @internal
 */
#[Delivery(onLost: OnLost::Hold, deadlineSeconds: 3600)]
class HeldWork {}
