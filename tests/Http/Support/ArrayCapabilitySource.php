<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Support;

use Middag\Framework\Http\Contract\CapabilitySourceInterface;
use RuntimeException;

/**
 * A source kept in memory: a test changes it between two requests, takes it
 * down, and reads who was asked about.
 *
 * @internal
 */
final class ArrayCapabilitySource implements CapabilitySourceInterface
{
    public bool $down = false;

    /** @var list<int|string> */
    public array $asked = [];

    /**
     * @param array<int|string, list<string>> $capabilities by the id of the person
     */
    public function __construct(public array $capabilities = []) {}

    public function capabilitiesOf(int|string $userId): array
    {
        $this->asked[] = $userId;

        if ($this->down) {
            throw new RuntimeException('The source of the capabilities is down.');
        }

        return $this->capabilities[$userId] ?? [];
    }
}
