<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      Michael Meneses <michael@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Fixture\AuthResolution;

use Middag\Framework\Http\Attribute\Auth;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * Declares #[Auth] without capabilities: the parent's capability still applies.
 *
 * @internal
 */
#[Auth(login: true)]
final class CapChildWithoutCaps extends CapParent
{
    public function act(): JsonResponse
    {
        return new JsonResponse(['area' => 'cap-child']);
    }
}
