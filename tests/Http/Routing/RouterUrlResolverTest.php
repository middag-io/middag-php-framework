<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Routing;

use Middag\Framework\Http\Routing\RouterUrlResolver;
use Middag\Ui\Routing\Contract\UrlResolverInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Exception\InvalidParameterException;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * The contract's URL seam over the Symfony generator.
 *
 * @internal
 */
#[CoversClass(RouterUrlResolver::class)]
final class RouterUrlResolverTest extends TestCase
{
    #[Test]
    public function itImplementsTheContractSeam(): void
    {
        self::assertInstanceOf(UrlResolverInterface::class, new RouterUrlResolver($this->generator()));
    }

    #[Test]
    public function itResolvesARouteWithItsParametersToARootRelativePath(): void
    {
        $url = (new RouterUrlResolver($this->generator()))->url('connectors_edit', ['id' => 7]);

        self::assertSame('/app/connectors/7/edit', $url);
    }

    /**
     * The client shell reads an absolute http(s) href as a link that leaves the
     * app, so the seam answers with a path and never with a host.
     */
    #[Test]
    public function itNeverAnswersWithAnAbsoluteUrl(): void
    {
        $url = (new RouterUrlResolver($this->generator()))->url('connectors_index');

        self::assertStringStartsWith('/', $url);
        self::assertStringNotContainsString('://', $url);
    }

    /**
     * Why a row action is resolved per row: a route whose parameter declares a
     * requirement refuses the literal placeholder, so there is no URL template
     * to put on the wire.
     */
    #[Test]
    public function itRefusesAPlaceholderWhereTheRouteDeclaresARequirement(): void
    {
        $this->expectException(InvalidParameterException::class);

        (new RouterUrlResolver($this->generator()))->url('connectors_edit', ['id' => '{id}']);
    }

    private function generator(): UrlGeneratorInterface
    {
        $routes = new RouteCollection();
        $routes->add('connectors_index', new Route('/connectors'));
        $routes->add('connectors_edit', new Route('/connectors/{id}/edit', [], ['id' => '\d+']));

        $context = new RequestContext();
        $context->setBaseUrl('/app');
        $context->setHost('example.test');
        $context->setScheme('https');

        return new UrlGenerator($routes, $context);
    }
}
