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

use Middag\Framework\Http\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * Controller with an optional constructor parameter, not in the container.
 *
 * @internal
 */
final class OptionalCtorController extends AbstractController
{
    public static int $calls = 0;

    public function __construct(public string $label = 'default') {}

    public function act(): JsonResponse
    {
        ++self::$calls;

        return new JsonResponse(['area' => $this->label]);
    }
}
