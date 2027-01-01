<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\RateLimit\App\src;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class PublicRoute
{
    public static int $worked = 0;

    #[Route('/public', methods: ['GET'])]
    public function __invoke(): Response
    {
        ++self::$worked;

        return new Response('ok');
    }
}
