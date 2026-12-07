<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Architecture;

use LogicException;
use Middag\Framework\Http\Auth\SessionAuthenticator;
use Middag\Framework\Http\Contract\AuthenticatorInterface;
use Middag\Framework\Http\HttpKernelFactory;
use Middag\Framework\Http\Security\CsrfTokenVerifierInterface;
use Middag\Framework\Http\Security\SymfonyCsrfTokenVerifier;
use Middag\Framework\Http\Session\SessionTarget;
use Middag\Framework\Kernel\Container\KernelPasses;
use Middag\Framework\Tests\Http\Support\CsrfHarness;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use ReflectionMethod;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Security\Csrf\TokenStorage\ClearableTokenStorageInterface;

/**
 * FW-021: `src/` never binds a permissive CSRF verifier. The accepting stub of
 * the harnesses (`tests/Http/Support/StubCsrfVerifier.php`) must never be
 * reachable from `src/`, and no verifier of `src/` may accept an unsafe
 * request that carries no token.
 *
 * Rules (the first by reflection over every class of `src/`, the others read
 * from the tokens of each file, comments left out):
 *
 * - the only classes of `src/` that are a subtype of `CsrfTokenVerifierInterface`
 *   are the allowlisted real ones, so a new verifier fails here until it is
 *   reviewed and listed; every concrete one that can be built is shown to refuse
 *   unsafe requests without a token; an anonymous class in `src/` that
 *   implements the port or extends the abstract verifier is refused by a token
 *   scan, since reflection cannot list it;
 * - no file of `src/` names `StubCsrfVerifier` or a `Tests` namespace;
 * - the only default binding of the port is the Symfony verifier of
 *   `CsrfServices`, and a composition where the CSRF step applies without a
 *   verifier does not boot.
 *
 * @internal
 */
#[CoversNothing]
final class NoPermissiveCsrfVerifierInSrcTest extends TestCase
{
    /** Files (relative to `src/`) that may implement the port. */
    private const array ALLOWED_VERIFIERS = [
        'Http/Security/AbstractCsrfTokenVerifier.php',
        'Http/Security/SymfonyCsrfTokenVerifier.php',
    ];

    /** The one file that may bind the port in a container. */
    private const array ALLOWED_BINDERS = [
        'Http/DependencyInjection/CsrfServices.php',
    ];

    private const string TEST_REFERENCE = '/(?<![\w])(?:StubCsrfVerifier|Middag\\\Framework\\\Tests\\\|Tests\\\Http\\\Support)/';

    private const string BINDING = '/\b(?:setAlias|register|setDefinition)\s*\(\s*(?:\\\?(?:[A-Za-z_]\w*\\\)*)?CsrfTokenVerifierInterface::class/';

    #[Test]
    public function onlyTheAllowlistedRealVerifiersImplementThePort(): void
    {
        $offenders = $this->implementers();

        self::assertSame(
            [],
            array_values(array_diff($offenders, self::ALLOWED_VERIFIERS)),
            'a new CsrfTokenVerifierInterface implementation in src/ must be reviewed, proven to refuse a missing token and added to the allowlist',
        );
        self::assertSame(self::ALLOWED_VERIFIERS, $offenders, 'the allowlist lists exactly the verifiers that exist, so it cannot rot');
    }

    #[Test]
    public function noAnonymousVerifierExistsInSrc(): void
    {
        self::assertSame([], $this->anonymousVerifiers($this->srcRoot()));
    }

    #[Test]
    public function everyConcreteVerifierOfSrcRefusesAnUnsafeRequestWithoutAToken(): void
    {
        $checked = 0;

        foreach ($this->implementerClasses() as $class) {
            $reflection = new ReflectionClass($class);

            if ($reflection->isAbstract() || $reflection->isInterface()) {
                continue;
            }

            $verifier = $this->construct($reflection);
            self::assertInstanceOf(CsrfTokenVerifierInterface::class, $verifier);
            $this->assertRefusesTokenless($verifier, $class);

            ++$checked;
        }

        self::assertGreaterThan(0, $checked, 'the scan sees the Symfony verifier');
    }

    #[Test]
    public function noFileOfSrcNamesTheStubOrATestNamespace(): void
    {
        self::assertSame([], $this->referencesToTests($this->srcRoot()));
    }

    #[Test]
    public function onlyCsrfServicesBindsThePortAndItBindsTheSymfonyVerifier(): void
    {
        self::assertSame(self::ALLOWED_BINDERS, $this->binders($this->srcRoot()), 'a binding of the port outside CsrfServices must be reviewed');

        $container = $this->composition(withSession: true);
        $verifier = $container->get(CsrfTokenVerifierInterface::class); // the compiled container's final instance, decorators included

        self::assertInstanceOf(SymfonyCsrfTokenVerifier::class, $verifier, 'the default binding is the real verifier');
        $this->assertAllowlisted($verifier);
        $this->assertRefusesTokenless($verifier, $verifier::class, $container->get(SessionInterface::class));
    }

    #[Test]
    public function theCsrfStepWithoutAVerifierDoesNotBootInsteadOfFallingBackToAnAcceptingOne(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('CsrfTokenVerifierInterface');

        $this->composition(withSession: false);
    }

    #[Test]
    public function theScansSeeAnAnonymousVerifierATestReferenceAndABindingInAFixtureTree(): void
    {
        $root = sys_get_temp_dir() . '/middag-csrf-scan-' . bin2hex(random_bytes(4));
        mkdir($root . '/Http', 0o777, true);

        try {
            file_put_contents($root . '/Http/Clean.php', "<?php\nnamespace Fixture;\n// implements CsrfTokenVerifierInterface and StubCsrfVerifier\nfinal class Clean {}\n");
            self::assertSame([], $this->anonymousVerifiers($root));
            self::assertSame([], $this->referencesToTests($root));

            file_put_contents($root . '/Http/Anonymous.php', "<?php\nreturn new class implements \\Middag\\Framework\\Http\\Security\\CsrfTokenVerifierInterface {};\n");
            file_put_contents($root . '/Http/Aliased.php', "<?php\nuse Middag\\Framework\\Http\\Security\\AbstractCsrfTokenVerifier as Base;\nreturn new class extends Base {};\n");
            file_put_contents($root . '/Http/Uses.php', "<?php\nuse Middag\\Framework\\Tests\\Http\\Support\\StubCsrfVerifier;\n");
            file_put_contents($root . '/Http/Binds.php', "<?php\n\$c->setAlias(CsrfTokenVerifierInterface::class, 'x');\n");

            self::assertSame(['Http/Aliased.php', 'Http/Anonymous.php'], $this->anonymousVerifiers($root));
            self::assertSame(['Http/Uses.php'], $this->referencesToTests($root));
            self::assertSame(['Http/Binds.php'], $this->binders($root));
        } finally {
            foreach (glob($root . '/Http/*.php') ?: [] as $file) {
                unlink($file);
            }

            rmdir($root . '/Http');
            rmdir($root);
        }
    }

    private function srcRoot(): string
    {
        $root = dirname(__DIR__, 2) . '/src';

        self::assertDirectoryExists($root);

        return $root;
    }

    /**
     * Every class of `src/` that is a subtype of the port, found by loading each
     * class (PSR-4 `Middag\\Framework\\` over `src/`), as paths relative to `src/`.
     *
     * @return list<string>
     */
    private function implementers(): array
    {
        $files = array_map(static fn (string $class): string => str_replace('\\', '/', substr($class, strlen('Middag\Framework\\'))) . '.php', $this->implementerClasses());
        sort($files);

        return $files;
    }

    /**
     * @return list<class-string<CsrfTokenVerifierInterface>>
     */
    private function implementerClasses(): array
    {
        $found = [];

        foreach ($this->sources($this->srcRoot()) as $relative => $_) {
            $name = 'Middag\Framework\\' . str_replace('/', '\\', substr($relative, 0, -4));

            if (!class_exists($name) && !interface_exists($name)) {
                continue;
            }

            if (is_subclass_of($name, CsrfTokenVerifierInterface::class)) {
                $found[] = $name;
            }
        }

        sort($found);

        return $found;
    }

    private function assertAllowlisted(object $verifier): void
    {
        $file = (new ReflectionClass($verifier))->getFileName();

        self::assertIsString($file);
        self::assertContains(substr($file, strlen($this->srcRoot()) + 1), self::ALLOWED_VERIFIERS, $verifier::class . ' is bound to the port but is not an allowlisted verifier');
    }

    private function assertRefusesTokenless(CsrfTokenVerifierInterface $verifier, string $label, ?SessionInterface $session = null): void
    {
        foreach (['POST', 'PUT', 'PATCH', 'DELETE'] as $method) {
            $request = Request::create(CsrfHarness::ORIGIN . '/resource', $method);
            $request->setSession($session ?? (new CsrfHarness())->session);

            self::assertFalse($verifier->isRequestValid($request, 'middag'), $label . ' accepted an unsafe ' . $method . ' with no token');
        }
    }

    /**
     * @return list<string>
     */
    private function referencesToTests(string $root): array
    {
        return $this->filesMatching($root, self::TEST_REFERENCE);
    }

    /**
     * @return list<string>
     */
    private function binders(string $root): array
    {
        return $this->filesMatching($root, self::BINDING);
    }

    /**
     * @return list<string>
     */
    /**
     * Files with an anonymous class that implements the port or extends a
     * verifier, by its own name or by a `use ... as` alias of it.
     *
     * @return list<string>
     */
    private function anonymousVerifiers(string $root): array
    {
        $found = [];

        foreach ($this->sources($root) as $relative => $code) {
            $names = ['CsrfTokenVerifierInterface', 'AbstractCsrfTokenVerifier', 'SymfonyCsrfTokenVerifier'];

            if (preg_match_all('/\buse\s+[\w\\\]*\\\(?:CsrfTokenVerifierInterface|AbstractCsrfTokenVerifier|SymfonyCsrfTokenVerifier)\s+as\s+(\w+)\s*;/', $code, $aliases) > 0) {
                $names = [...$names, ...$aliases[1]];
            }

            $pattern = '/\bnew\s+class\b[^{;]*?\b(?:implements|extends)\b[^{;]*?(?<![\w])(?:' . implode('|', array_map(static fn (string $n): string => preg_quote($n, '/'), $names)) . ')(?![\w])/';

            if (1 === preg_match($pattern, $code)) {
                $found[] = $relative;
            }
        }

        sort($found);

        return $found;
    }

    private function filesMatching(string $root, string $pattern): array
    {
        $found = [];

        foreach ($this->sources($root) as $relative => $code) {
            if (1 === preg_match($pattern, $code)) {
                $found[] = $relative;
            }
        }

        sort($found);

        return $found;
    }

    /**
     * @param ReflectionClass<object> $reflection
     */
    private function construct(ReflectionClass $reflection): object
    {
        if (SymfonyCsrfTokenVerifier::class === $reflection->getName()) {
            return (new CsrfHarness())->verifier;
        }

        $constructor = $reflection->getConstructor();

        self::assertTrue(
            !$constructor instanceof ReflectionMethod || 0 === $constructor->getNumberOfRequiredParameters(),
            $reflection->getName() . ' is a verifier of src/ that this test cannot build: teach it how, so it is proven to refuse a missing token',
        );

        return $reflection->newInstance();
    }

    /**
     * A composition as a component builds it, compiled. Without the session
     * registration the authenticator alone makes the CSRF step apply.
     */
    private function composition(bool $withSession): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.debug', false);

        foreach ([RouteCollection::class, RequestContext::class] as $id) {
            $container->register($id, $id)->setSynthetic(true)->setPublic(true);
        }

        HttpKernelFactory::register($container);

        if ($withSession) {
            HttpKernelFactory::registerSession($container, SessionTarget::Standalone, ['mock_storage' => true]);
            $container->getAlias(SessionInterface::class)->setPublic(true);
            $container->getAlias(CsrfTokenVerifierInterface::class)->setPublic(true);
        } else {
            $container->register(SessionInterface::class, SessionInterface::class)->setSynthetic(true)->setPublic(true);
            $container->register(ClearableTokenStorageInterface::class, ClearableTokenStorageInterface::class)->setSynthetic(true)->setPublic(true);
            $container->register(SessionAuthenticator::class, SessionAuthenticator::class)
                ->setArguments([new Reference(SessionInterface::class), new Reference(ClearableTokenStorageInterface::class)])
                ->setPublic(true);
            $container->setAlias(AuthenticatorInterface::class, SessionAuthenticator::class)->setPublic(true);
        }

        KernelPasses::register($container);
        $container->compile();

        $container->set(RouteCollection::class, new RouteCollection());
        $container->set(RequestContext::class, new RequestContext());

        return $container;
    }

    /**
     * @return iterable<string, string>
     */
    private function sources(string $root): iterable
    {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            if (!$file->isFile() || 'php' !== $file->getExtension()) {
                continue;
            }

            yield substr($file->getPathname(), strlen($root) + 1) => $this->withoutComments((string) file_get_contents($file->getPathname()));
        }
    }

    private function withoutComments(string $code): string
    {
        $out = '';

        foreach (token_get_all($code) as $token) {
            if (is_array($token)) {
                if (in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                    continue;
                }

                $out .= $token[1];

                continue;
            }

            $out .= $token;
        }

        return $out;
    }
}
