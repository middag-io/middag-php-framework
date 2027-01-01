<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Conformance;

use Middag\Framework\Kernel\Bootstrap\EnvConfigResolver;
use Middag\Framework\Kernel\Conformance\ConfigResolverConformanceTestCase;
use Middag\Framework\Kernel\Contract\ConfigResolverInterface;

/**
 * The config kit run against the standalone default, {@see EnvConfigResolver},
 * whose store is the process environment.
 *
 * @internal
 */
final class ConfigResolverDefaultsTest extends ConfigResolverConformanceTestCase
{
    /** @var list<string> */
    private array $seeded = [];

    protected function tearDown(): void
    {
        foreach ($this->seeded as $name) {
            unset($_ENV[$name]);
        }

        $this->seeded = [];
    }

    protected function createResolver(): ConfigResolverInterface
    {
        return new EnvConfigResolver();
    }

    protected function createResolverWithTwoSources(string $key, string $winner, string $loser): ConfigResolverInterface
    {
        $this->seed($key, null, $winner);

        return new EnvConfigResolver([strtoupper($key) => $loser]);
    }

    protected function createResolverWithAFixedGeneralValue(string $key, string $entitySlug, string $general, string $own): ConfigResolverInterface
    {
        $this->seed($key, null, $general);

        return new EnvConfigResolver([strtoupper($key . '_' . $entitySlug) => $own]);
    }

    protected function seed(string $key, ?string $entitySlug, string $value): void
    {
        $name = strtoupper($key) . (null !== $entitySlug ? '_' . strtoupper($entitySlug) : '');
        $_ENV[$name] = $value;
        $this->seeded[] = $name;
    }
}
