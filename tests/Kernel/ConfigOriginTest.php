<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Kernel;

use InvalidArgumentException;
use Middag\Framework\Kernel\ConfigOrigin;
use Middag\Framework\Kernel\Enum\ConfigSource;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(ConfigOrigin::class)]
final class ConfigOriginTest extends TestCase
{
    #[Test]
    public function namesTheSourceThatAnsweredAndWhoLost(): void
    {
        $origin = new ConfigOrigin(ConfigSource::Environment, 'PAYMENT_SECRETKEY', [ConfigSource::Screen]);

        $this->assertSame(ConfigSource::Environment, $origin->source);
        $this->assertSame('PAYMENT_SECRETKEY', $origin->name);
        $this->assertSame([ConfigSource::Screen], $origin->overridden);
    }

    #[Test]
    public function theDefaultHasNoNameAndOverridesNobody(): void
    {
        $origin = new ConfigOrigin(ConfigSource::Default);

        $this->assertNull($origin->name);
        $this->assertSame([], $origin->overridden);
    }

    #[Test]
    public function theSourceThatAnsweredIsNotAlsoOverridden(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new ConfigOrigin(ConfigSource::Screen, 'payment_secretkey', [ConfigSource::Screen]);
    }

    #[Test]
    public function theFourSourcesAreTheWholeList(): void
    {
        $this->assertSame(['environment', 'screen', 'file', 'default'], array_map(static fn (ConfigSource $source): string => $source->value, ConfigSource::cases()));
    }
}
