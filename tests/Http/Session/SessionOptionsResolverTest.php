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

use Middag\Framework\Http\Session\SessionOptionsResolver;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * @internal
 */
#[CoversClass(SessionOptionsResolver::class)]
final class SessionOptionsResolverTest extends TestCase
{
    #[Test]
    public function itStatesTheHardenedOptionsOverAnEmptyIni(): void
    {
        $options = (new SessionOptionsResolver())->resolve([], false);

        $this->assertSame(1, $options['use_strict_mode']);
        $this->assertSame(1, $options['use_cookies']);
        $this->assertSame(1, $options['lazy_write']);
        $this->assertSame(1, $options['cookie_httponly']);
        $this->assertSame('lax', $options['cookie_samesite']);
        $this->assertArrayNotHasKey('cookie_secure', $options, 'the storage skips "auto"; a plain HTTP request states nothing');
    }

    #[Test]
    public function itStatesCacheLimiterAndCacheExpireAndNeverInheritsThem(): void
    {
        $options = (new SessionOptionsResolver())->resolve(['cache_limiter' => 'nocache', 'cache_expire' => '180'], false);

        $this->assertSame('0', $options['cache_limiter']);
        $this->assertSame(0, $options['cache_expire']);
    }

    #[Test]
    public function itPassesNoDirectiveThatOnlyOneSymfonyLineAccepts(): void
    {
        $options = (new SessionOptionsResolver())->resolve(['use_only_cookies' => '0', 'use_trans_sid' => '1'], true);

        $this->assertArrayNotHasKey('use_only_cookies', $options);
        $this->assertArrayNotHasKey('use_trans_sid', $options);
    }

    #[Test]
    #[DataProvider('sameSiteCases')]
    public function sameSiteNeverLoosens(false|string $ini, bool $secure, bool $allowNone, string $expected): void
    {
        $options = (new SessionOptionsResolver())->resolve(['cookie_samesite' => $ini], $secure, $allowNone);

        $this->assertSame($expected, $options['cookie_samesite']);
    }

    /**
     * @return iterable<string, array{false|string, bool, bool, string}>
     */
    public static function sameSiteCases(): iterable
    {
        yield 'strict stays strict' => ['Strict', false, false, 'strict'];

        yield 'lax stays lax' => ['Lax', false, false, 'lax'];

        yield 'empty becomes lax' => ['', false, false, 'lax'];

        yield 'unset becomes lax' => [false, false, false, 'lax'];

        yield 'none becomes lax' => ['None', true, false, 'lax'];

        yield 'none without secure becomes lax even with the option' => ['None', false, true, 'lax'];

        yield 'none is kept with the option and secure' => ['None', true, true, 'none'];

        yield 'an unknown value becomes lax' => ['whatever', true, true, 'lax'];
    }

    #[Test]
    public function aForcedSecureKeepsNoneOnANonSecureRequest(): void
    {
        $resolver = new SessionOptionsResolver();
        $options = $resolver->resolve(['cookie_samesite' => 'None', 'cookie_secure' => '1'], false, true);

        $this->assertSame('none', $options['cookie_samesite'], 'the cookie is secure, as the XSRF-TOKEN cookie is');
        $this->assertSame(1, $options['cookie_secure']);
        $this->assertSame('lax', $resolver->resolve(['cookie_samesite' => 'None', 'cookie_secure' => '1'], false)['cookie_samesite'], 'none still needs the option');
        $this->assertSame('lax', $resolver->resolve(['cookie_samesite' => 'None', 'cookie_secure' => '0'], false, true)['cookie_samesite'], 'none still needs a secure cookie');
    }

    #[Test]
    public function secureFollowsTheRequestOrAnIniThatIsAlreadyOn(): void
    {
        $resolver = new SessionOptionsResolver();

        $this->assertSame(1, $resolver->resolve([], true)['cookie_secure']);
        $this->assertSame(1, $resolver->resolve(['cookie_secure' => '1'], false)['cookie_secure']);
        $this->assertSame(1, $resolver->resolve(['cookie_secure' => 'On'], false)['cookie_secure']);
        $this->assertArrayNotHasKey('cookie_secure', $resolver->resolve(['cookie_secure' => '0'], false));
    }

    #[Test]
    public function secureIsResolvedFromARequestBehindATrustedProxy(): void
    {
        Request::setTrustedProxies(['10.0.0.1'], Request::HEADER_X_FORWARDED_PROTO);

        try {
            $request = Request::create('http://app.test/', server: ['REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_FORWARDED_PROTO' => 'https']);
            $behindProxy = (new SessionOptionsResolver())->resolve([], $request->isSecure());

            $untrusted = Request::create('http://app.test/', server: ['REMOTE_ADDR' => '10.9.9.9', 'HTTP_X_FORWARDED_PROTO' => 'https']);
            $notTrusted = (new SessionOptionsResolver())->resolve([], $untrusted->isSecure());
        } finally {
            Request::setTrustedProxies([], 0);
        }

        $this->assertSame(1, $behindProxy['cookie_secure']);
        $this->assertArrayNotHasKey('cookie_secure', $notTrusted);
    }

    #[Test]
    public function aDirectiveTheStorageDoesNotAcceptIsForcedOutsideIt(): void
    {
        $resolver = new SessionOptionsResolver();

        $this->assertSame(['use_only_cookies' => '1'], $resolver->directivesOutsideStorage(['use_only_cookies' => '0', 'use_trans_sid' => '0']));
        $this->assertSame(['use_trans_sid' => '0'], $resolver->directivesOutsideStorage(['use_only_cookies' => '1', 'use_trans_sid' => '1']));
        $this->assertSame([], $resolver->directivesOutsideStorage(['use_only_cookies' => '1', 'use_trans_sid' => '0']));
    }

    #[Test]
    public function currentIniReadsTheDirectivesWithoutThePrefix(): void
    {
        $ini = SessionOptionsResolver::currentIni();

        $this->assertArrayHasKey('use_only_cookies', $ini);
        $this->assertArrayHasKey('cookie_samesite', $ini);
        $this->assertSame(\ini_get('session.use_trans_sid'), $ini['use_trans_sid']);
    }
}
