<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Conformance\Violation;

use Middag\Framework\Tests\Conformance\Fixture\FixtureRouter;
use Symfony\Component\Routing\Exception\RouteNotFoundException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * A router that answers an empty string for a route it does not know.
 *
 * @internal
 */
final class EmptyUrlRouter extends FixtureRouter
{
    public function generateUrl(string $route, array $parameters = [], int $referenceType = UrlGeneratorInterface::ABSOLUTE_PATH): string
    {
        try {
            return parent::generateUrl($route, $parameters, $referenceType);
        } catch (RouteNotFoundException) {
            return '';
        }
    }
}
