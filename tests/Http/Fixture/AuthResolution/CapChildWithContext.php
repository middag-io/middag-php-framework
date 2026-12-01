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
 * Declares its own capability and context: capabilities join, the nearest
 * context wins.
 *
 * @internal
 */
#[Auth(login: true, capabilities: ['child:cap'], context: 'module')]
final class CapChildWithContext extends CapParent
{
    public function act(): JsonResponse
    {
        return new JsonResponse(['area' => 'cap-context']);
    }
}
