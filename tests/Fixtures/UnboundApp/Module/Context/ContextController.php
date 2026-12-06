<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Fixtures\UnboundApp\Module\Context;

use Middag\Framework\Kernel\Contract\HostComponentContextInterface;
use Middag\Framework\Http\Attribute\Auth;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * A route that needs the HostComponentContextInterface port.
 *
 * @internal
 */
final class ContextController
{
    public function __construct(
        private readonly HostComponentContextInterface $port,
    ) {}

    #[Route('/context', name: 'context', methods: ['GET'])]
    #[Auth(login: false)]
    public function show(): Response
    {
        return new Response($this->port::class);
    }
}
