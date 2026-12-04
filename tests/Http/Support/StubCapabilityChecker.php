<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Support;

use Middag\Framework\Http\Auth\CapabilityRequirement;
use Middag\Framework\Http\Contract\CapabilityCheckerInterface;

/**
 * A capability checker that grants the listed keys (every key when the list is
 * null) and records the keys it was asked, in order.
 *
 * @internal
 */
final class StubCapabilityChecker implements CapabilityCheckerInterface
{
    /** @var list<null|string> */
    public array $asked = [];

    /**
     * @param null|list<string> $granted
     */
    public function __construct(private readonly ?array $granted = null) {}

    public function isGranted(CapabilityRequirement $requirement): bool
    {
        $this->asked[] = $requirement->key();

        return null === $this->granted || in_array($requirement->key(), $this->granted, true);
    }
}
