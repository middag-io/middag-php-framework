<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Fixtures\CapabilityApp\Module\Source;

use Middag\Framework\Http\Contract\CapabilitySourceInterface;
use RuntimeException;

/**
 * The capabilities as a test left them; null is a store that is down.
 *
 * @internal
 */
final class MemorySource implements CapabilitySourceInterface
{
    /** @var null|array<int|string, list<string>> */
    public static ?array $capabilities = [];

    public static int $reads = 0;

    public function capabilitiesOf(int|string $userId): array
    {
        ++self::$reads;

        return (self::$capabilities ?? throw new RuntimeException('The store of the capabilities is down.'))[$userId] ?? [];
    }
}
