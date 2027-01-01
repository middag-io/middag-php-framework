<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Queue\App\src;

use Middag\Framework\Bus\Attribute\Delivery;
use Middag\Framework\Bus\Enum\OnLost;
use Symfony\Component\Messenger\Attribute\AsMessage;

#[AsMessage(transport: 'receipt')]
#[Delivery(onLost: OnLost::Repeat, deadlineSeconds: 259200)]
final readonly class Receipt extends Work {}
