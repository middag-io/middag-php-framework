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

use Symfony\Component\HttpFoundation\Response;

/**
 * A controller registered as a service without the controller tag.
 */
final class UntaggedController
{
    public function action(Greeter $greeter): Response
    {
        return new Response($greeter->greet());
    }
}
