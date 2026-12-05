<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Fixture\DiscoveryClasses\classes;

/**
 * A class of a plugin that keeps its classes in classes/.
 *
 * @internal
 */
final class GadgetService
{
    public function name(): string
    {
        return 'gadget';
    }
}
