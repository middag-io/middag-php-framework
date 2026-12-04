<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Fixture\AccessReview;

use Middag\Framework\Http\Attribute\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Static actions inherited by a protected subclass.
 *
 * @internal
 */
class StaticBase
{
    #[Auth(login: false)]
    public static function open(): Response
    {
        return new Response('open');
    }

    public static function plain(): Response
    {
        return new Response('plain');
    }
}
