<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Fixtures\BrokenRoutesApp\src;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** @internal */
final class LongVariableController
{
    #[Route('/orders/{theNumberOfTheOrderInTheOtherSystem}', name: 'long')]
    public function action(): Response
    {
        return new Response('ok');
    }
}
