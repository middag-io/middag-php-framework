<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\InternalEvents\App\src;

/** The fact of a case. Its name is the one that the case gives to the event. */
final readonly class Happened
{
    /** @param array<string, mixed> $facts */
    public function __construct(public array $facts) {}
}
