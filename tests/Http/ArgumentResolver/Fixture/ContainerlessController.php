<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\ArgumentResolver\Fixture;

use Middag\Framework\Http\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;

/**
 * A base-class controller; used with and without a container.
 */
final class ContainerlessController extends AbstractController
{
    public function action(): Response
    {
        return new Response('ok');
    }
}
