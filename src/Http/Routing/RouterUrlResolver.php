<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Routing;

use Middag\Ui\Routing\Contract\UrlResolverInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Resolves a route name to a URL through the Symfony URL generator.
 *
 * The contract's single URL seam ({@see UrlResolverInterface}), over the
 * generator the application already routes with: the navigation tree, an
 * action and a redirect all ask this one object, so a host has one answer for
 * "where does this route live" instead of one per caller.
 *
 * Reference type is {@see UrlGeneratorInterface::ABSOLUTE_PATH}, so the URL is
 * root-relative, as the contract requires: a client shell reads an absolute
 * `http(s)` href as a link that leaves the app, opens it in a new tab and
 * never lets the SPA router intercept the click.
 *
 * A route parameter that declares a requirement refuses a literal `{id}`, so a
 * row action is resolved per row and the row carries the URL. This class does
 * not special-case a token: it asks the generator, and the generator decides.
 *
 * @api
 */
final readonly class RouterUrlResolver implements UrlResolverInterface
{
    public function __construct(
        private UrlGeneratorInterface $generator,
    ) {}

    /**
     * @param array<string, mixed> $params
     */
    public function url(string $route, array $params = []): string
    {
        return $this->generator->generate($route, $params, UrlGeneratorInterface::ABSOLUTE_PATH);
    }
}
