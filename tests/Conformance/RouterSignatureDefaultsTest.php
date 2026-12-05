<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Conformance;

use Middag\Framework\Http\Routing\Conformance\RouterSignatureConformanceTestCase;
use Middag\Framework\Tests\Conformance\Fixture\FixtureRouter;
use PHPUnit\Framework\Attributes\CoversNothing;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The router surface kit run against a fixture router: the framework has no
 * router, each adapter extends the kit with its own.
 *
 * @internal
 */
#[CoversNothing]
final class RouterSignatureDefaultsTest extends RouterSignatureConformanceTestCase
{
    protected function createRouter(): UrlGeneratorInterface
    {
        return new FixtureRouter();
    }
}
