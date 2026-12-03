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

use Middag\Framework\Exception\MiddagNotFoundException;
use Middag\Framework\Http\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\Cache;

/**
 * Controller fixture whose preHandle() refuses every request, as an adapter's
 * login or capability gate does, in front of a cached action.
 *
 * @internal
 */
final class RefusingPreHandleController extends AbstractController
{
    public function preHandle(): void
    {
        throw new MiddagNotFoundException('Hidden.');
    }

    #[Cache(smaxage: 600, public: true)]
    public function shared(): Response
    {
        return new Response('shared');
    }
}
