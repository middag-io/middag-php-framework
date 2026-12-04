<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Tooling;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * FW-023: the packages the infrastructure ports stand on are required, the
 * Symfony ones on both supported lines.
 *
 * @internal
 */
#[CoversNothing]
final class RequiredPackagesTest extends TestCase
{
    private const string SYMFONY_LINES = '^7.4 || ^8.1';

    /** @var list<string> */
    private const array SYMFONY_PACKAGES = [
        'symfony/password-hasher',
        'symfony/mailer',
        'symfony/mime',
        'symfony/http-client',
        'symfony/cache',
        'symfony/translation',
    ];

    #[Test]
    public function theInfrastructurePackagesAreRequired(): void
    {
        $require = $this->require();

        foreach (self::SYMFONY_PACKAGES as $package) {
            self::assertArrayHasKey($package, $require, $package);
            self::assertSame(self::SYMFONY_LINES, $require[$package], $package);
        }

        self::assertArrayHasKey('egulias/email-validator', $require);
        self::assertSame('^4.0', $require['egulias/email-validator']);
    }

    /**
     * @return array<string, string>
     */
    private function require(): array
    {
        $json = json_decode((string) file_get_contents(\dirname(__DIR__, 2) . '/composer.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($json['require'] ?? null);

        return $json['require'];
    }
}
