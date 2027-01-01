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

use Psr\Container\ContainerInterface;
use Symfony\Component\Console\Application;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/** What an adapter asks of the application of its set, with a host or without one. */
interface RunningApplication
{
    public function console(): Application;

    public function container(): ContainerInterface;

    public function handle(Request $request): Response;

    public function terminate(Request $request, Response $response): void;
}
