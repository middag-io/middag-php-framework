<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Fixture\Discovery\src;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * Discovery fixture: a static factory cannot be autowired, so the class
 * carries `#[Exclude]`.
 *
 * @internal
 */
#[Exclude]
final class FactoryOnlyService
{
    private function __construct() {}

    public static function create(): self
    {
        return new self();
    }
}
