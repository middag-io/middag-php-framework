<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Fixtures\EndSessionsApp\src;

use Middag\Framework\Http\Attribute\Auth;
use Middag\Framework\Http\Attribute\Csrf;
use Middag\Framework\Http\Contract\AuthenticatorInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The routes of an application that binds the store of session generations.
 *
 * @internal
 */
final class SessionsController
{
    #[Route('/login/{id}', name: 'login', methods: ['POST'])]
    #[Auth(login: false)]
    #[Csrf(disabled: true)]
    public function login(int $id, AuthenticatorInterface $authenticator): JsonResponse
    {
        $authenticator->login($id);

        return new JsonResponse(['id' => $authenticator->id()]);
    }

    /** No #[Auth]: login is required. */
    #[Route('/me', name: 'me', methods: ['GET'])]
    public function me(AuthenticatorInterface $authenticator): JsonResponse
    {
        return new JsonResponse(['id' => $authenticator->id()]);
    }

    /** The person ends the other sessions of their own. */
    #[Route('/others/end', name: 'end_others', methods: ['POST'])]
    #[Csrf(disabled: true)]
    public function endOthers(AuthenticatorInterface $authenticator): JsonResponse
    {
        $authenticator->endAllSessions((int) $authenticator->id(), keepCurrent: true);

        return new JsonResponse(['id' => $authenticator->id()]);
    }

    #[Route('/people/{id}/end', name: 'end_person', methods: ['POST'])]
    #[Csrf(disabled: true)]
    public function endPerson(int $id, AuthenticatorInterface $authenticator): JsonResponse
    {
        $authenticator->endAllSessions($id);

        return new JsonResponse(['ended' => $id]);
    }
}
