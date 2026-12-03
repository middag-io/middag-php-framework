<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Kernel\Fixture;

use Countable;
use Stringable;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\When;
use Symfony\Component\DependencyInjection\Attribute\WhenNot;

/**
 * Invalid loader attributes, kept out of every scanned tree: #[When] and
 * #[WhenNot] together, and an #[AsAlias] whose id cannot be inferred.
 *
 * @internal
 */
#[When('dev')]
#[WhenNot('prod')]
#[AsAlias]
final class ConflictingDiscoveryAttributes implements Countable, Stringable
{
    public function __toString(): string
    {
        return '';
    }

    public function count(): int
    {
        return 0;
    }
}
