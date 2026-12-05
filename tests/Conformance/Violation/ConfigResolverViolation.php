<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Conformance\Violation;

use Middag\Framework\Kernel\Conformance\ConfigResolverConformanceTestCase;
use Middag\Framework\Kernel\Contract\ConfigResolverInterface;
use PHPUnit\Framework\Attributes\CoversNothing;

/**
 * A host resolver that ignores the entity scope.
 *
 * @internal
 */
#[CoversNothing]
final class ConfigResolverViolation extends ConfigResolverConformanceTestCase implements ViolatesTheKit
{
    /** @var list<string> */
    private array $seeded = [];

    protected function tearDown(): void
    {
        foreach ($this->seeded as $name) {
            unset($_ENV[$name]);
        }
    }

    public static function brokenClauses(): array
    {
        return ['anEntityScopedValueDoesNotAnswerForTheGlobalKey'];
    }

    protected function createResolver(): ConfigResolverInterface
    {
        return new IgnoresEntityScopeResolver();
    }

    protected function seed(string $key, ?string $entitySlug, string $value): void
    {
        $name = strtoupper($key) . (null !== $entitySlug ? '_' . strtoupper($entitySlug) : '');
        $_ENV[$name] = $value;
        $this->seeded[] = $name;
    }
}
