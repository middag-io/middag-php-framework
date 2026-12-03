<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Fixture\DiscoveryRules;

use Middag\Framework\Kernel\ServiceProvider;

/**
 * A ServiceProvider over the DiscoveryRules fixture tree: the Symfony loader
 * rules (host ids win, ambiguous interfaces, #[Exclude], #[When], #[WhenNot],
 * #[AsAlias]).
 *
 * @internal
 */
final class DiscoveryRulesServiceProvider extends ServiceProvider
{
    protected const SCAN_DIRS = ['src'];

    protected const ROOT_NAMESPACE = 'Middag\Framework\Tests\Fixture\DiscoveryRules\src';
}
