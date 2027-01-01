<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases;

use Middag\Framework\Runtime\StandaloneApp;
use Psr\Container\ContainerInterface;
use Symfony\Component\Console\Application;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/** The application of a set with no host: the one of the framework, as it is. */
final readonly class StandaloneApplication implements RunningApplication
{
    public function __construct(private StandaloneApp $application) {}

    public function console(): Application
    {
        return $this->application->console();
    }

    public function container(): ContainerInterface
    {
        return $this->application->container();
    }

    public function handle(Request $request): Response
    {
        return $this->application->handle($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        $this->application->terminate($request, $response);
    }
}
