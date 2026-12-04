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

use Middag\Framework\Http\Security\AbstractCsrfTokenVerifier;
use Middag\Framework\Http\Security\SymfonyCsrfTokenVerifier;
use Middag\Framework\Tests\Http\Support\CsrfHarness;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Symfony\Component\HttpFoundation\Request;

/**
 * Where the verifier reads the token from, and which requests need one: unsafe
 * methods only, a method override never makes a POST safe, a host adds its own
 * sources, and any valid candidate wins.
 *
 * @internal
 */
#[CoversClass(AbstractCsrfTokenVerifier::class)]
#[CoversClass(SymfonyCsrfTokenVerifier::class)]
final class CsrfTokenReaderTest extends TestCase
{
    protected function tearDown(): void
    {
        // Symfony has no public switch to turn the override off again.
        (new ReflectionProperty(Request::class, 'httpMethodParameterOverride'))->setValue(null, false);
    }

    #[Test]
    public function readsBothHeadersAndTheTokenFieldOfFormAndJsonBodies(): void
    {
        $harness = new CsrfHarness();
        $value = static fn (): string => $harness->verifier->getToken($harness->request('GET'), 'middag');

        $header = $harness->request('POST');
        $header->headers->set('X-CSRF-Token', $value());
        self::assertTrue($harness->verifier->isRequestValid($header, 'middag'), 'X-CSRF-Token');

        $xsrf = $harness->request('POST');
        $xsrf->headers->set('X-XSRF-TOKEN', $value());
        self::assertTrue($harness->verifier->isRequestValid($xsrf, 'middag'), 'X-XSRF-TOKEN');

        $form = $harness->request('POST', parameters: ['_token' => $value()]);
        self::assertTrue($harness->verifier->isRequestValid($form, 'middag'), 'form body');

        $json = $harness->request('POST', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode(['_token' => $value()], JSON_THROW_ON_ERROR));
        self::assertTrue($harness->verifier->isRequestValid($json, 'middag'), 'JSON body');

        foreach (['PUT', 'PATCH', 'DELETE'] as $method) {
            $request = $harness->request($method);
            $request->headers->set('X-CSRF-Token', $value());
            self::assertTrue($harness->verifier->isRequestValid($request, 'middag'), $method);
        }
    }

    #[Test]
    public function onlyUnsafeMethodsNeedAToken(): void
    {
        $harness = new CsrfHarness();

        foreach (['GET', 'HEAD', 'OPTIONS', 'TRACE'] as $method) {
            self::assertTrue($harness->verifier->isRequestValid($harness->request($method), 'middag'), $method . ' is safe');
        }

        foreach (['POST', 'PUT', 'PATCH', 'DELETE'] as $method) {
            self::assertFalse($harness->verifier->isRequestValid($harness->request($method), 'middag'), $method . ' needs a token');
        }
    }

    #[Test]
    public function anOverriddenPostIsNotSafe(): void
    {
        Request::enableHttpMethodParameterOverride();
        $harness = new CsrfHarness();

        // A POST that asks to be an OPTIONS is accepted by Request::getMethod()
        // on every supported Symfony line, and its method reads as safe.
        $request = $harness->request('POST', parameters: ['_method' => 'OPTIONS']);

        self::assertSame('OPTIONS', $request->getMethod());
        self::assertTrue($request->isMethodSafe());
        self::assertSame('POST', $request->getRealMethod());
        self::assertFalse($harness->verifier->isRequestValid($request, 'middag'), 'the real method is POST, so the token is required');

        $request->headers->set('X-CSRF-Token', $harness->verifier->getToken($request, 'middag'));
        self::assertTrue($harness->verifier->isRequestValid($request, 'middag'));
    }

    #[Test]
    public function aHostCandidateIsAcceptedAndAValidCandidateBeatsAnInvalidOne(): void
    {
        $verifier = new class extends AbstractCsrfTokenVerifier {
            public function getToken(Request $request, string $tokenId): string
            {
                return 'host-secret-' . $tokenId;
            }

            protected function candidates(Request $request): array
            {
                return [...parent::candidates($request), ...array_filter([(string) $request->query->get('sesskey')])];
            }

            protected function isTokenValid(Request $request, string $tokenId, string $value): bool
            {
                return 'host-secret-' . $tokenId === $value;
            }
        };

        $host = Request::create(CsrfHarness::ORIGIN . '/resource?sesskey=host-secret-middag', 'POST');
        self::assertTrue($verifier->isRequestValid($host, 'middag'), 'the host source is read');

        $mixed = Request::create(CsrfHarness::ORIGIN . '/resource?sesskey=host-secret-middag', 'POST');
        $mixed->headers->set('X-CSRF-Token', 'wrong');
        $mixed->headers->set('X-XSRF-TOKEN', 'also wrong');
        self::assertTrue($verifier->isRequestValid($mixed, 'middag'), 'a valid candidate wins over invalid ones, in any position');

        $none = Request::create(CsrfHarness::ORIGIN . '/resource?sesskey=wrong', 'POST');
        $none->headers->set('X-CSRF-Token', 'wrong');
        self::assertFalse($verifier->isRequestValid($none, 'middag'));
    }

    #[Test]
    public function anAutomaticXsrfHeaderDoesNotMaskTheCorrectToken(): void
    {
        $harness = new CsrfHarness();
        $request = $harness->request('POST');
        $harness->verifier->getToken($request, 'middag');

        // The axios client sends the cookie token (id "middag") on its own; the
        // route checks the id "delete_user" and the form carries that token.
        $request = $harness->request('POST', parameters: ['_token' => $harness->verifier->getToken($request, 'delete_user')]);
        $request->headers->set('X-XSRF-TOKEN', $harness->verifier->getToken($request, 'middag'));

        self::assertTrue($harness->verifier->isRequestValid($request, 'delete_user'));
        self::assertFalse($harness->verifier->isRequestValid($request, 'another_id'));
    }

    #[Test]
    public function emptyAndNonStringValuesAreNoCandidates(): void
    {
        $harness = new CsrfHarness();
        $request = $harness->request('POST', parameters: ['_token' => ['not', 'a', 'string']]);
        $request->headers->set('X-CSRF-Token', '');

        self::assertFalse($harness->verifier->isRequestValid($request, 'middag'));

        $malformed = $harness->request('POST', server: ['CONTENT_TYPE' => 'application/json'], content: '{not json');
        self::assertFalse($harness->verifier->isRequestValid($malformed, 'middag'), 'a body that cannot be read has no token, and is refused');
    }
}
