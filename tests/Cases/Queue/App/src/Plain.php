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

use Symfony\Component\Messenger\Attribute\AsMessage;

/** The type that declares nothing. */
#[AsMessage(transport: 'plain')]
final readonly class Plain extends Work {}
