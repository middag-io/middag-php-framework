<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Fixture\DiscoveryRules\src;

/**
 * A class the host defines itself, with an explicit argument.
 *
 * @internal
 */
final readonly class ConfiguredService
{
    public function __construct(public string $label = 'auto') {}
}
