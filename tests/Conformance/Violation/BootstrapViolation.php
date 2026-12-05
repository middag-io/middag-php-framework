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

use Middag\Framework\Kernel\Conformance\BootstrapConformanceTestCase;
use Middag\Framework\Kernel\Contract\BootstrapInterface;
use PHPUnit\Framework\Attributes\CoversNothing;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * A host bootstrap whose platform is not a lowercase identifier.
 *
 * @internal
 */
#[CoversNothing]
final class BootstrapViolation extends BootstrapConformanceTestCase implements ViolatesTheKit
{
    public static function brokenClauses(): array
    {
        return ['thePlatformIsANonEmptyLowercaseIdentifier', 'theProjectRootIsEmptyOrAnExistingDirectory'];
    }

    protected function createBootstrap(): BootstrapInterface
    {
        return new class implements BootstrapInterface {
            public function configure(ContainerBuilder $builder): void {}

            public function platform(): string
            {
                return 'Not A Platform';
            }

            public function getProjectRoot(): string
            {
                return '/no/such/project';
            }

            public function getOptions(): array
            {
                return [];
            }
        };
    }
}
