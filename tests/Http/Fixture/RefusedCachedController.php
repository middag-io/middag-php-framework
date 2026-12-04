<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Fixture;

use Middag\Framework\Http\Attribute\Auth;
use Middag\Framework\Http\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\Cache;

/**
 * Controller fixture whose cached action requires login, so the access gate
 * refuses an anonymous caller in front of it.
 *
 * @internal
 */
#[Auth]
final class RefusedCachedController extends AbstractController
{
    #[Cache(smaxage: 600, public: true)]
    public function shared(): Response
    {
        return new Response('shared');
    }
}
