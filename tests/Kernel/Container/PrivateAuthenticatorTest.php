<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Kernel\Container;

use Middag\Framework\Http\Contract\AuthenticatorInterface;
use Middag\Framework\Http\Contract\CapabilityCheckerInterface;
use Middag\Framework\Tests\Http\Fixture\AccessMatrixController;
use Middag\Framework\Tests\Http\Support\KernelHarness;
use Middag\Framework\Tests\Http\Support\StubAuthenticator;
use Middag\Framework\Tests\Http\Support\StubCapabilityChecker;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * An authenticator that is a private service, which nothing but the access
 * gate injects, survives the compile: the gate gets it through an optional
 * reference, which the container counts, so a protected route is guarded and
 * not silently open (or silently refused).
 *
 * @internal
 */
#[CoversNothing]
final class PrivateAuthenticatorTest extends TestCase
{
    #[Test]
    public function aPrivateAuthenticatorStillGuardsTheRoute(): void
    {
        // Logged out: a browser gets the redirect only an authenticator can give
        // (a gate without one answers 401 for every client).
        $response = $this->send(false, 'login', ['Accept' => 'text/html']);
        self::assertSame(303, $response->getStatusCode());
        self::assertSame('/login', $response->getHeaderLine('Location'));

        // Logged in: the same private authenticator lets the request through.
        self::assertSame(200, $this->send(true, 'login', ['Accept' => 'application/json'])->getStatusCode());

        // And an undeclared route follows the default it implies.
        self::assertSame(303, $this->send(false, 'undeclared', ['Accept' => 'text/html'])->getStatusCode());
    }

    #[Test]
    public function aPrivateCapabilityCheckerSurvivesTheCompile(): void
    {
        self::assertSame(403, $this->send(true, 'capability', ['Accept' => 'application/json'], false)->getStatusCode());
        self::assertSame(200, $this->send(true, 'capability', ['Accept' => 'application/json'], true)->getStatusCode());
    }

    /**
     * @param array<string, string> $headers
     */
    private function send(bool $authenticated, string $action, array $headers, bool $grants = true): ResponseInterface
    {
        $request = new ServerRequest('GET', '/' . $action);

        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }

        return KernelHarness::create()
            ->controller(AccessMatrixController::class)
            ->route($action, '/' . $action, [AccessMatrixController::class, $action])
            ->withAccessBootCheck()
            ->configure(static function (ContainerBuilder $container) use ($authenticated, $grants): void {
                $container->register(AuthenticatorInterface::class, StubAuthenticator::class)
                    ->setArguments([$authenticated])
                    ->setPublic(false);

                $container->register(CapabilityCheckerInterface::class, StubCapabilityChecker::class)
                    ->setArguments([$grants ? null : []])
                    ->setPublic(false);
            })
            ->handle($request);
    }
}
