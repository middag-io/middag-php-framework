<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Security;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * Index of the security guarantees. Each guarantee is proven by one named
 * test that runs in the suite; this index fails when that test is renamed or
 * removed, and when the "Security defaults" section of API-STABILITY.md does
 * not point to it.
 *
 * @internal
 */
#[CoversNothing]
final class SecurityDefaultsTest extends TestCase
{
    /**
     * Guarantee => test, as `tests/<path>::<method>`.
     */
    public const array GUARANTEES = [
        'A route without #[Auth] requires login when an authenticator is bound' => 'tests/Http/Security/AccessDefaultMatrixTest::everyRowOfTheMatrixAnswersItsStatus',
        'A declaration whose port is missing fails the boot' => 'tests/Http/DependencyInjection/BootFailsOnUnverifiedAuthTest::theBootThrowsAndNamesTheRouteAndTheClass',
        'Access is decided before the middleware, the resolver and the action' => 'tests/Http/KernelListenerOrderTest::gateThenMiddlewareThenArguments',
        'An unsafe request with a session needs a valid CSRF token' => 'tests/Integration/CsrfWithoutAuthenticatorTest::aPostWithoutATokenGets403CsrfTokenMismatch',
        'The session cookie is HttpOnly, SameSite=Lax and Secure over HTTPS' => 'tests/Http/Session/SymfonySessionIntegrationTest::theCookieIsHttpOnlyAndLaxAndNotSecureOverHttp',
        'The XSRF-TOKEN cookie is Secure on a secure request' => 'tests/Http/Inertia/XsrfCookieListenerTest::secureFollowsIsSecureNotTheScheme',
        'Login regenerates the session id and the CSRF tokens' => 'tests/Http/Auth/SessionAuthenticatorCsrfRotationTest::loginMigratesTheSessionAndClearsTheTokens',
        'Logout invalidates the session' => 'tests/Http/Auth/SessionAuthenticatorCsrfRotationTest::logoutInvalidatesTheSessionAndClearsTheTokens',
        'A response that used the session is Cache-Control private' => 'tests/Http/Session/SessionCacheControlListenerTest::aUsedSessionIsPrivateMustRevalidateMaxAgeZero',
        'A server error shows no detail outside debug' => 'tests/Integration/StandaloneSecurityDefaultsTest::aServerErrorShowsNoDetailOutsideDebug',
        'The Inertia page object is escaped in the HTML document' => 'tests/Http/Inertia/InertiaResponseTest::htmlBootstrapHexEscapesPropMetacharacters',
        'The error page escapes the message' => 'tests/Http/DefaultExceptionRendererTest::htmlPageEscapesTheMessageAndDeclaresHtml',
        'Undeclared input fields never reach the validated data' => 'tests/Http/Request/AbstractFormRequestTest::undeclaredFieldsNeverComeBackInValidated',
        'SQL values are bound, never interpolated' => 'tests/Database/PdoConnectionAdapterTest::aValueIsBoundAndNeverInterpolatedIntoTheSql',
        'SQL identifiers outside the grammar are refused' => 'tests/Database/PdoConnectionAdapterTest::recordHelpersRejectAnIdentifierOutsideTheGrammar',
        'The queue never unserializes a payload' => 'tests/Bus/CommandSerializerSecurityTest::aPhpSerializedBodyOrStampIsNeverUnserialized',
        'Logged errors are redacted and carry no argument values' => 'tests/Http/EventListener/ErrorListenerRedactionTest::aServerErrorReachesTheHostLoggerRedactedAndWithoutArgumentValues',
        'The redacting logger redacts the context' => 'tests/Logging/RedactingLoggerTest::theContextIsRedacted',
        'A path outside the filesystem root is refused' => 'tests/Filesystem/LocalFilesystemTest::testTraversalOutsideRootIsBlockedOnRead',
        'The HTTP client refuses private destinations' => 'tests/Http/Client/HttpClientSsrfTest::aRefusedDestinationNeverReachesTheServer',
        'A replayed HMAC signature under a fresh timestamp fails' => 'tests/Security/HmacVerifyFreshTest::replayingAnOldSignatureUnderAFreshHeaderTimestampFails',
        'A payload builder that ignores the timestamp is refused' => 'tests/Security/HmacVerifyFreshTest::aBuilderThatIgnoresTheTimestampIsRefused',
    ];

    #[Test]
    #[DataProvider('guarantees')]
    public function eachGuaranteeHasARunnableNamedTest(string $test): void
    {
        [$path, $method] = explode('::', $test, 2);
        $class = 'Middag\Framework\Tests\\' . str_replace('/', '\\', substr($path, \strlen('tests/')));

        self::assertFileExists(\dirname(__DIR__, 2) . '/' . $path . '.php');
        self::assertTrue(class_exists($class), $class);
        self::assertTrue(method_exists($class, $method), $test);

        $reflection = new ReflectionMethod($class, $method);
        self::assertTrue($reflection->isPublic(), $test);
        self::assertTrue(
            [] !== $reflection->getAttributes(Test::class) || str_starts_with($method, 'test'),
            $test . ' is not collected by PHPUnit',
        );
    }

    #[Test]
    #[DataProvider('guarantees')]
    public function theSecurityDefaultsSectionPointsToEachTest(string $test): void
    {
        self::assertStringContainsString('`' . $test . '`', $this->section());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function guarantees(): iterable
    {
        foreach (self::GUARANTEES as $guarantee => $test) {
            yield $guarantee => [$test];
        }
    }

    #[Test]
    public function theNotIncludedListHoldsOnlyUploadAndPasswordPolicy(): void
    {
        self::assertSame(1, preg_match('/^\*\*Not included\.\*\*(.*?)(?:\n\n|\z)/ms', $this->section(), $match));
        preg_match_all('/^- (.+)$/m', $match[1], $lines);
        $items = $lines[1];

        self::assertCount(2, $items);
        self::assertStringContainsStringIgnoringCase('upload', $items[0]);
        self::assertStringContainsStringIgnoringCase('password policy', $items[1]);
    }

    private function section(): string
    {
        $doc = (string) file_get_contents(\dirname(__DIR__, 2) . '/API-STABILITY.md');
        $start = strpos($doc, "\n## Security defaults\n");
        self::assertNotFalse($start);
        $end = strpos($doc, "\n## ", $start + 1);

        return substr($doc, $start, false === $end ? null : $end - $start);
    }
}
