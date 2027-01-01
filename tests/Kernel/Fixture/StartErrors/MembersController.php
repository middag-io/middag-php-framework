<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Kernel\Fixture\StartErrors;

use Middag\Framework\Http\Attribute\Auth;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * An action that asks for a login.
 *
 * @internal
 */
final class MembersController
{
    #[Route('/members', name: 'members')]
    #[Auth]
    public function __invoke(): Response
    {
        return new Response();
    }
}
