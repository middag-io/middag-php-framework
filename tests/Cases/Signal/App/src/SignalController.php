<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Signal\App\src;

use Middag\Framework\Http\Attribute\Auth;
use Middag\Framework\Observability\RequestId;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Throwable;

final readonly class SignalController
{
    public function __construct(
        private RequestId $requestId,
        private LoggerInterface $logger,
        private MessageBusInterface $bus,
        private HttpClientInterface $client,
    ) {}

    #[Route('/work', name: 'work', methods: ['GET'])]
    #[Auth(login: false)]
    public function work(): Response
    {
        Application::$seen['request'] = $this->requestId->current();
        Application::$seen['outside'] = $this->requestId->external();
        $this->logger->warning('A line of the request.');

        if (Application::$step['starts_job'] ?? false) {
            $this->bus->dispatch(new Job());
        }

        if (Application::$step['calls'] ?? false) {
            (Application::$network)($this->client);
            $this->client->request('GET', 'https://other.example/')->getStatusCode();
        }

        return new Response('done');
    }

    #[Route('/fail', name: 'fail', methods: ['GET'])]
    #[Auth(login: false)]
    public function fail(): Response
    {
        Application::$seen['request'] = $this->requestId->current();
        $this->through((Application::$step['passes_by'] ?? 1) - 1);
    }

    /** Each layer catches the error, writes it to the log, and lets the same one go on. */
    private function through(int $layers): never
    {
        if ($layers > 0) {
            try {
                $this->through($layers - 1);
            } catch (Throwable $error) {
                $this->logger->error('A layer saw an error.', ['exception' => $error]);

                throw $error;
            }
        }

        throw match (Application::$step['expected'] ?? null) {
            403 => new AccessDeniedHttpException(),
            404 => new NotFoundHttpException(),
            default => new RuntimeException(Application::$step['text'] ?? 'unexpected'),
        };
    }
}
