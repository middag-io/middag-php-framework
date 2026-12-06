<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Fixtures\App\Module;

use Middag\Framework\Http\Attribute\Auth;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * @internal
 */
final readonly class ReportsController
{
    public function __construct(#[Autowire(param: 'reports.heading')] private string $heading) {}

    #[Route('/reports', name: 'reports', methods: ['GET'])]
    #[Auth(login: false)]
    public function index(): Response
    {
        return new Response($this->heading);
    }
}
