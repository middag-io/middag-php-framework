<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Access\App\src;

use Middag\Framework\Http\Contract\CapabilitySourceInterface;
use RuntimeException;

final readonly class Permissions implements CapabilitySourceInterface
{
    public function __construct(private World $world) {}

    public function capabilitiesOf(int|string $userId): array
    {
        $world = $this->world->read();

        if ($world['down']) {
            throw new RuntimeException('The source of the permissions does not answer.');
        }

        return $world['permissions'][$userId] ?? [];
    }
}
