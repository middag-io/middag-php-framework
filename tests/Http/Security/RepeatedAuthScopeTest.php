<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Security;

use Middag\Framework\Http\Attribute\Auth;
use Middag\Framework\Http\Security\AccessRequirementReader;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Two `#[Auth]` on one target, each with its own scope, keep one scope per
 * declaration: the join does not merge the scopes into one.
 *
 * @internal
 */
#[CoversClass(AccessRequirementReader::class)]
final class RepeatedAuthScopeTest extends TestCase
{
    #[Test]
    public function repeatedDeclarationsKeepTheirOwnScopes(): void
    {
        $controller = new class {
            #[Auth(capabilities: ['course:view'], context: 'course', instanceId: 5)]
            #[Auth(capabilities: ['site:config'])]
            public function act(): void {}
        };

        $scopes = [];

        foreach ((new AccessRequirementReader())->forAction($controller, 'act')->requirements as $requirement) {
            $scope = $requirement->declarationScope();
            self::assertNotNull($scope);
            $scopes[(string) $requirement->key()] = $scope;
        }

        self::assertCount(2, $scopes);
        self::assertNotEquals($scopes['course:view'], $scopes['site:config'], 'each requirement keeps the scope of its own declaration');
    }
}
