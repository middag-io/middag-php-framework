<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Fixture\PrivateDefaults\src;

/**
 * The real greeting: a private discovered service.
 *
 * @internal
 */
final class Greeting implements GreetingInterface
{
    public function greet(): string
    {
        return 'real';
    }
}
