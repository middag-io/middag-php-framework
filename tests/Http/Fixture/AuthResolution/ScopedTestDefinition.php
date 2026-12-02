<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      Michael Meneses <michael@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Fixture\AuthResolution;

use Middag\Framework\Http\Auth\CapabilityReference;
use Middag\Framework\Http\Contract\CapabilityDefinitionInterface;

/**
 * A definition of one key whose scope options are given when it is built.
 *
 * @internal
 */
final readonly class ScopedTestDefinition implements CapabilityDefinitionInterface
{
    public function __construct(
        private string $contextlevel,
        private int $instanceid,
    ) {}

    public function capabilityReference(): CapabilityReference
    {
        return new CapabilityReference('shared:cap');
    }

    public function capabilityOptions(): array
    {
        return ['contextlevel' => $this->contextlevel, 'instanceid' => $this->instanceid];
    }
}
