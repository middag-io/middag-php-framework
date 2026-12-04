<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Bus\Fixture;

use Symfony\Component\Messenger\Attribute\AsMessage;

/**
 * Routed to `async` but not a `CommandInterface`: refused at compile time when
 * `async` uses the `CommandSerializer`.
 *
 * @internal
 */
#[AsMessage('async')]
final readonly class PlainRoutedMessage
{
    public function __construct(public string $value = '') {}
}
