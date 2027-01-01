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

use Middag\Framework\Http\Auth\CapabilityRequirement;
use Middag\Framework\Http\Contract\CapabilityCheckerInterface;
use Middag\Framework\Http\Contract\DeclaresCapabilitiesInterface;

/**
 * A checker that knows which capabilities exist and grants every one.
 *
 * @internal
 */
final class DeclaringCapabilityChecker implements CapabilityCheckerInterface, DeclaresCapabilitiesInterface
{
    /** @var list<string> */
    public array $askedToDeclare = [];

    /**
     * @param list<string> $declared
     */
    public function __construct(private readonly array $declared = []) {}

    public function isGranted(CapabilityRequirement $requirement): bool
    {
        return true;
    }

    public function declares(string $capability): bool
    {
        $this->askedToDeclare[] = $capability;

        return in_array($capability, $this->declared, true);
    }
}
