<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Access\App\src;

use Middag\Framework\Exception\MiddagAuthenticationException;
use Middag\Framework\Http\Attribute\Auth;
use Middag\Framework\Http\Attribute\Csrf;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The address that another system calls, as API-STABILITY.md says: it opts out
 * of the login and of the check of the origin. The library has no key of another system, so
 * who checks it is the application.
 */
#[Auth(login: false)]
#[Csrf(disabled: true)]
final readonly class External
{
    public function __construct(private World $world) {}

    #[Route('/v1/contracts', methods: ['POST'])]
    public function __invoke(Request $request): JsonResponse
    {
        if (!isset($this->world->read()['credentials'][substr((string) $request->headers->get('Authorization'), strlen('Bearer '))])) {
            throw new MiddagAuthenticationException('The key is not known.');
        }

        $this->world->ran();

        return new JsonResponse(['ok' => true]);
    }
}
