<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Kernel\Facade\Fixture;

use Symfony\Contracts\Service\ResetInterface;

/**
 * @internal
 */
final class RealGreeter implements GreeterInterface, ResetInterface
{
    public int $resets = 0;

    public function greet(): string
    {
        return 'real';
    }

    public function reset(): void
    {
        ++$this->resets;
    }
}
