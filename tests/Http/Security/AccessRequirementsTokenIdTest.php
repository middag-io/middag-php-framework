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

use InvalidArgumentException;
use Middag\Framework\Http\Attribute\Auth;
use Middag\Framework\Http\Security\AccessRequirementReader;
use Middag\Framework\Http\Security\AccessRequirements;
use Middag\Framework\Http\Security\AccessSource;
use Middag\Framework\Tests\Conformance\Fixture\FixtureHostComponentContext;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * FW-021: requirements have no fixed CSRF token id. A caller that builds them
 * by hand, for a request no route matched, names the id, and the reader gives
 * the component's id to every requirement it builds, so an unmatched request
 * and a matched route of the component check the same token.
 *
 * @internal
 */
#[CoversClass(AccessRequirements::class)]
#[CoversClass(AccessRequirementReader::class)]
final class AccessRequirementsTokenIdTest extends TestCase
{
    #[Test]
    public function theFactoriesCarryTheIdTheyAreGiven(): void
    {
        self::assertSame('acme_shop', AccessRequirements::undeclared('acme_shop')->csrfTokenId);
        self::assertSame('acme_shop', AccessRequirements::optOut('acme_shop')->csrfTokenId);
        self::assertSame('acme_shop', (new AccessRequirements(true, [], AccessSource::Declared, false, 'acme_shop'))->csrfTokenId);
    }

    #[Test]
    public function anEmptyIdIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The CSRF token id is empty');

        AccessRequirements::undeclared('');
    }

    #[Test]
    public function aHandBuiltRequirementWithTheReaderIdMatchesARouteOfTheComponent(): void
    {
        $reader = new AccessRequirementReader(new FixtureHostComponentContext('Acme-Shop'));

        $unmatched = AccessRequirements::undeclared($reader->defaultCsrfTokenId());
        $matched = $reader->forCallable(static fn (): string => 'x');

        self::assertSame($matched->csrfTokenId, $unmatched->csrfTokenId);
        self::assertSame('acme_shop', $unmatched->csrfTokenId);
    }

    #[Test]
    public function everyRequirementTheReaderBuildsCarriesTheComponentId(): void
    {
        $reader = new AccessRequirementReader(null, 'acme_shop');

        self::assertSame('acme_shop', $reader->forCallable(static fn (): string => 'x')->csrfTokenId);
        self::assertSame('acme_shop', $reader->forCallable(#[Auth(login: false)] static fn (): string => 'x')->csrfTokenId);
        self::assertSame('acme_shop', $reader->forCallable(#[Auth] static fn (): string => 'x')->csrfTokenId);
    }
}
