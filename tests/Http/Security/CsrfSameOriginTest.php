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

use Middag\Framework\Http\Security\RequestOriginChecker;
use Middag\Framework\Tests\Http\Support\CsrfHarness;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * The origin check joins the token and never replaces it: a mismatch with a
 * valid token is refused, and a match without a token is refused.
 *
 * @internal
 */
#[CoversClass(RequestOriginChecker::class)]
final class CsrfSameOriginTest extends TestCase
{
    /**
     * @param array<string, string> $headers
     */
    #[Test]
    #[DataProvider('provideHeaders')]
    public function theOriginCheckAnswers(array $headers, ?bool $expected): void
    {
        $request = Request::create(CsrfHarness::ORIGIN . '/resource', 'POST');

        foreach ($headers as $name => $value) {
            $request->headers->set($name, $value);
        }

        self::assertSame($expected, RequestOriginChecker::check($request));
    }

    /**
     * @return iterable<string, array{array<string, string>, null|bool}>
     */
    public static function provideHeaders(): iterable
    {
        $origin = CsrfHarness::ORIGIN;

        yield 'no header at all' => [[], null];

        yield 'Sec-Fetch-Site same-origin' => [['Sec-Fetch-Site' => 'same-origin'], true];

        yield 'Sec-Fetch-Site same-site' => [['Sec-Fetch-Site' => 'same-site'], false];

        yield 'Sec-Fetch-Site cross-site' => [['Sec-Fetch-Site' => 'cross-site'], false];

        yield 'Sec-Fetch-Site none' => [['Sec-Fetch-Site' => 'none'], false];

        yield 'Sec-Fetch-Site wins over a matching Origin' => [['Sec-Fetch-Site' => 'cross-site', 'Origin' => $origin], false];

        yield 'Origin matches' => [['Origin' => $origin], true];

        yield 'Origin of another site' => [['Origin' => 'https://evil.example.test'], false];

        yield 'Origin that only starts like the host' => [['Origin' => 'https://app.example.test.evil.example'], false];

        yield 'Origin on another scheme' => [['Origin' => 'http://app.example.test'], false];

        yield 'Origin null is a mismatch' => [['Origin' => 'null'], false];

        yield 'Referer matches' => [['Referer' => $origin . '/page?x=1'], true];

        yield 'Referer of another site' => [['Referer' => 'https://evil.example.test/page'], false];

        yield 'Origin mismatch is not rescued by a matching Referer' => [['Origin' => 'https://evil.example.test', 'Referer' => $origin . '/page'], false];

        yield 'Origin match with a foreign Referer' => [['Origin' => $origin, 'Referer' => 'https://evil.example.test/'], true];
    }

    #[Test]
    public function aMismatchWithAValidTokenIsRefused(): void
    {
        $harness = new CsrfHarness();

        foreach ([['Origin', 'https://evil.example.test'], ['Origin', 'null'], ['Sec-Fetch-Site', 'same-site'], ['Sec-Fetch-Site', 'cross-site'], ['Referer', 'https://evil.example.test/']] as [$name, $value]) {
            $request = $harness->signed();
            self::assertTrue($harness->verifier->isRequestValid($request, 'middag'), 'the token alone is valid');

            $request->headers->set($name, $value);
            self::assertFalse($harness->verifier->isRequestValid($request, 'middag'), $name . ': ' . $value);
        }
    }

    #[Test]
    public function aMatchWithoutATokenIsRefused(): void
    {
        $harness = new CsrfHarness();

        foreach ([['Origin', CsrfHarness::ORIGIN], ['Sec-Fetch-Site', 'same-origin'], ['Referer', CsrfHarness::ORIGIN . '/page']] as [$name, $value]) {
            $request = $harness->request('POST');
            $request->headers->set($name, $value);

            self::assertFalse($harness->verifier->isRequestValid($request, 'middag'), $name . ' alone never replaces the token');
        }
    }

    #[Test]
    public function aMatchOrNoHeaderStillNeedsAValidToken(): void
    {
        $harness = new CsrfHarness();

        foreach ([[], ['Origin' => CsrfHarness::ORIGIN], ['Sec-Fetch-Site' => 'same-origin']] as $headers) {
            $request = $harness->signed();
            $request->headers->add($headers);

            self::assertTrue($harness->verifier->isRequestValid($request, 'middag'), json_encode($headers, JSON_THROW_ON_ERROR));
        }
    }

    #[Test]
    public function theTargetFollowsTheHostAndThePortOfTheRequest(): void
    {
        $request = Request::create('http://localhost:8080/resource', 'POST');
        $request->headers->set('Origin', 'http://localhost:8080');
        self::assertTrue(RequestOriginChecker::check($request));

        $request->headers->set('Origin', 'http://localhost:9090');
        self::assertFalse(RequestOriginChecker::check($request));

        $request->headers->set('Origin', 'http://localhost');
        self::assertFalse(RequestOriginChecker::check($request));
    }
}
