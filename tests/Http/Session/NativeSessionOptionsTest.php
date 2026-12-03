<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Session;

use Middag\Framework\Http\Session\NativeSessionOptions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(NativeSessionOptions::class)]
final class NativeSessionOptionsTest extends TestCase
{
    /**
     * PHP's built-in values for the directives the resolver reads.
     *
     * @var array<string, string>
     */
    private const array PHP_DEFAULTS = [
        'use_strict_mode' => '0',
        'use_only_cookies' => '1',
        'cookie_httponly' => '0',
        'cookie_samesite' => '',
        'cookie_secure' => '0',
    ];

    #[Test]
    public function tightensPhpDefaultsOverPlainHttp(): void
    {
        $this->assertSame(
            ['use_strict_mode' => 1, 'cookie_httponly' => 1, 'cookie_samesite' => 'Lax'],
            NativeSessionOptions::resolve(self::PHP_DEFAULTS, []),
        );
    }

    /**
     * @param array<string, mixed> $server
     */
    #[Test]
    #[DataProvider('httpsServers')]
    public function marksTheCookieSecureWhenTheRequestIsHttps(array $server, bool $secure): void
    {
        $options = NativeSessionOptions::resolve(self::PHP_DEFAULTS, $server);

        $this->assertSame($secure, ($options['cookie_secure'] ?? null) === 1);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, bool}>
     */
    public static function httpsServers(): iterable
    {
        yield 'https on' => [['HTTPS' => 'on'], true];

        yield 'https 1' => [['HTTPS' => '1'], true];

        yield 'https off' => [['HTTPS' => 'off'], false];

        yield 'https OFF' => [['HTTPS' => 'OFF'], false];

        yield 'https empty' => [['HTTPS' => ''], false];

        yield 'no https' => [[], false];
    }

    #[Test]
    public function turnsOnUseOnlyCookiesWhenTheHostLeftItOff(): void
    {
        $options = NativeSessionOptions::resolve(['use_only_cookies' => '0'] + self::PHP_DEFAULTS, []);

        $this->assertSame(1, $options['use_only_cookies']);
    }

    #[Test]
    public function keepsWhatTheHostAlreadyConfigured(): void
    {
        $ini = [
            'use_strict_mode' => '1',
            'use_only_cookies' => '1',
            'cookie_httponly' => '1',
            'cookie_samesite' => 'Strict',
            'cookie_secure' => '1',
        ];

        $this->assertSame([], NativeSessionOptions::resolve($ini, ['HTTPS' => 'on']));
        $this->assertSame([], NativeSessionOptions::resolve(['cookie_samesite' => 'None'] + $ini, []));
    }

    #[Test]
    public function treatsAnUnknownDirectiveAsOff(): void
    {
        $options = NativeSessionOptions::resolve(array_fill_keys(array_keys(self::PHP_DEFAULTS), false), []);

        $this->assertSame(
            ['use_strict_mode' => 1, 'use_only_cookies' => 1, 'cookie_httponly' => 1, 'cookie_samesite' => 'Lax'],
            $options,
        );
    }

    #[Test]
    public function readsTheCurrentSessionIni(): void
    {
        $ini = NativeSessionOptions::currentIni();

        $this->assertSame(array_keys(self::PHP_DEFAULTS), array_keys($ini));
        $this->assertSame(\ini_get('session.cookie_samesite'), $ini['cookie_samesite']);
    }
}
