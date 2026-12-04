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

use Middag\Framework\Http\Security\SymfonyCsrfTokenVerifier;
use Middag\Framework\Tests\Http\Support\CsrfHarness;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Csrf\CsrfToken;

/**
 * The value handed to the client is masked afresh on every call and validates;
 * the stored token is fixed until the storage is cleared and is never the value
 * the client sees.
 *
 * @internal
 */
#[CoversClass(SymfonyCsrfTokenVerifier::class)]
final class CsrfMaskingTest extends TestCase
{
    #[Test]
    public function twoGetTokenCallsDifferAndBothValidate(): void
    {
        $harness = new CsrfHarness();
        $request = $harness->request('GET');

        $first = $harness->verifier->getToken($request, 'middag');
        $second = $harness->verifier->getToken($request, 'middag');

        self::assertNotSame($first, $second, 'masked afresh on every call');

        foreach ([$first, $second] as $value) {
            self::assertTrue($harness->factory->manager($request)->isTokenValid(new CsrfToken('middag', $value)));
        }
    }

    #[Test]
    public function theStoredTokenIsFixedUntilClearAndNeverEqualsTheValueTheClientSees(): void
    {
        $harness = new CsrfHarness();
        $request = $harness->request('GET');

        $first = $harness->verifier->getToken($request, 'middag');
        $stored = $harness->storage->getToken('https-middag');
        $second = $harness->verifier->getToken($request, 'middag');

        self::assertSame($stored, $harness->storage->getToken('https-middag'), 'the stored token does not change');
        self::assertNotSame($stored, $first);
        self::assertNotSame($stored, $second);
        self::assertStringNotContainsString($stored, $first, 'the mask hides the stored token');

        $harness->storage->clear();
        $third = $harness->verifier->getToken($request, 'middag');

        self::assertNotSame($stored, $harness->storage->getToken('https-middag'), 'a new token after clear');
        self::assertFalse($harness->factory->manager($request)->isTokenValid(new CsrfToken('middag', $first)), 'a value made before clear stops validating');
        self::assertTrue($harness->factory->manager($request)->isTokenValid(new CsrfToken('middag', $third)));
    }

    #[Test]
    public function aTokenIsBoundToItsId(): void
    {
        $harness = new CsrfHarness();
        $request = $harness->request('GET');
        $value = $harness->verifier->getToken($request, 'delete_user');

        self::assertTrue($harness->factory->manager($request)->isTokenValid(new CsrfToken('delete_user', $value)));
        self::assertFalse($harness->factory->manager($request)->isTokenValid(new CsrfToken('middag', $value)));
    }

    #[Test]
    public function aTokenMadeOnHttpIsRefusedOnHttps(): void
    {
        $harness = new CsrfHarness();
        $http = $harness->request('POST', 'http://app.example.test/resource');
        $value = $harness->verifier->getToken($http, 'middag');

        $http->headers->set('X-CSRF-Token', $value);
        self::assertTrue($harness->verifier->isRequestValid($http, 'middag'), 'valid where it was made');

        $https = $harness->request('POST', 'https://app.example.test/resource');
        $https->headers->set('X-CSRF-Token', $value);

        self::assertFalse($harness->verifier->isRequestValid($https, 'middag'), 'a token made on HTTP is not valid on HTTPS');
    }

    #[Test]
    public function aTokenMadeOnHttpsIsRefusedOnHttp(): void
    {
        $harness = new CsrfHarness();
        $value = $harness->verifier->getToken($harness->request('GET', 'https://app.example.test/'), 'middag');

        $http = $harness->request('POST', 'http://app.example.test/resource');
        $http->headers->set('X-CSRF-Token', $value);

        self::assertFalse($harness->verifier->isRequestValid($http, 'middag'));
    }

    #[Test]
    public function aGarbageValueNeverValidates(): void
    {
        $harness = new CsrfHarness();
        $harness->verifier->getToken($harness->request('GET'), 'middag');

        foreach (['x', 'a.b.c', '....', str_repeat('A', 200)] as $garbage) {
            $request = $harness->request('POST');
            $request->headers->set('X-CSRF-Token', $garbage);

            self::assertFalse($harness->verifier->isRequestValid($request, 'middag'), $garbage);
        }
    }
}
