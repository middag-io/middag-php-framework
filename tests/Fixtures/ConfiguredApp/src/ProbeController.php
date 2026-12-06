<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Fixtures\ConfiguredApp\src;

use Middag\Framework\Http\Attribute\Auth;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Logs and mails through the services the composition resolves.
 *
 * @internal
 */
final class ProbeController
{
    #[Route('/probe', name: 'probe', methods: ['GET'])]
    #[Auth(login: false)]
    public function probe(LoggerInterface $logger, TransportInterface $transport): Response
    {
        $logger->warning('probe token=abc123');
        $transport->send((new Email())->from('app@example.test')->to('user@example.test')->subject('probe')->text('probe'));

        return new Response('probed');
    }
}
