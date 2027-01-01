<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Fixtures\MaintenanceApp\src;

use Middag\Framework\Http\Attribute\Auth;
use Middag\Framework\Http\Attribute\Csrf;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

/** @internal */
final class PageController
{
    /** @var list<string> what reached an action */
    public static array $reached = [];

    #[Route('/', name: 'home', methods: ['GET', 'POST'])]
    #[Auth(login: false)]
    #[Csrf(disabled: true)]
    public function home(): Response
    {
        self::$reached[] = 'home';

        return new Response('home');
    }

    #[Route('/login', name: 'login', methods: ['GET'])]
    #[Auth(login: false)]
    public function login(): Response
    {
        return new Response('sign in');
    }

    #[Route('/send', name: 'send', methods: ['GET'])]
    #[Auth(login: false)]
    public function send(MessageBusInterface $bus): Response
    {
        $bus->dispatch(new Note(1));
        $bus->dispatch(new Note(2));

        return new Response('sent');
    }
}
