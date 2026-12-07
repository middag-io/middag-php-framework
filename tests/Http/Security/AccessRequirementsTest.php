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
use Middag\Framework\Http\Auth\CapabilityRequirement;
use Middag\Framework\Http\Security\AccessRequirements;
use Middag\Framework\Http\Security\AccessSource;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The constructor refuses an inconsistent access: only declared access carries
 * a login flag or capability requirements, and declared access always requires
 * login (a public route is an opt-out, never a declared access without login).
 *
 * @internal
 */
#[CoversClass(AccessRequirements::class)]
final class AccessRequirementsTest extends TestCase
{
    #[Test]
    #[DataProvider('undeclaredAccessWithALoginOrCapability')]
    public function onlyDeclaredAccessCarriesALoginOrCapabilities(bool $login, bool $withCapability, AccessSource $source): void
    {
        $requirements = $withCapability ? [CapabilityRequirement::from('acme/shop:view')] : [];

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Only declared access carries a login flag or capability requirements.');

        new AccessRequirements($login, $requirements, $source, false, 'acme_shop');
    }

    /**
     * @return iterable<string, array{bool, bool, AccessSource}>
     */
    public static function undeclaredAccessWithALoginOrCapability(): iterable
    {
        foreach ([AccessSource::Undeclared, AccessSource::OptOut] as $source) {
            yield $source->name . ' with login' => [true, false, $source];

            yield $source->name . ' with a capability' => [false, true, $source];

            yield $source->name . ' with both' => [true, true, $source];
        }
    }

    #[Test]
    public function declaredAccessWithoutLoginIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Declared access always requires login');

        new AccessRequirements(false, [], AccessSource::Declared, false, 'acme_shop');
    }

    #[Test]
    public function theConsistentShapesAreAccepted(): void
    {
        $requirement = CapabilityRequirement::from('acme/shop:view');
        $declared = new AccessRequirements(true, [$requirement], AccessSource::Declared, false, 'acme_shop');

        self::assertTrue($declared->login);
        self::assertSame(['acme/shop:view'], $declared->capabilityKeys());
        self::assertFalse((new AccessRequirements(false, [], AccessSource::Undeclared, false, 'acme_shop'))->login);
        self::assertFalse((new AccessRequirements(false, [], AccessSource::OptOut, true, 'acme_shop'))->login);
    }

    #[Test]
    public function withCsrfKeepsTheInvariantsOfTheAccess(): void
    {
        $declared = (new AccessRequirements(true, [], AccessSource::Declared, false, 'acme_shop'))->withCsrf(true, 'acme_blog');

        self::assertTrue($declared->login);
        self::assertSame(AccessSource::Declared, $declared->source);
        self::assertTrue($declared->csrfExempt);
        self::assertSame('acme_blog', $declared->csrfTokenId);
    }
}
