<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\RateLimit;

use LogicException;
use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Runtime\NoAuthenticator;
use Middag\Framework\Runtime\RateLimitPolicy;
use Middag\Framework\Tests\Cases\Applications;
use Middag\Framework\Tests\Cases\RateLimit\App\src\PublicRoute;
use Middag\Framework\Tests\Cases\RunningApplication;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Calls the route of a standalone application, with the limit of the case.
 *
 * The limiter reads the time of the machine, so the wait is a real one. The
 * period of the cases is 60 seconds, and here it is 2: RATE_PERIOD says another.
 */
final class RateLimitAdapter
{
    private readonly RunningApplication $application;

    /** @var null|array{route: string, address: string, seconds: int} the last call that was refused, and the wait that it told */
    private ?array $refused = null;

    /** @param array<string, mixed> $suite */
    public function __construct(array $suite, string $folder)
    {
        PublicRoute::$worked = 0;
        $this->application = Applications::start(
            projectDir: $folder,
            debug: false,
            authenticator: NoAuthenticator::None,
            accessDefault: AccessDefault::Public,
            environment: 'test',
            trustedHosts: ['^localhost$'],
            rateLimit: new RateLimitPolicy($suite['world']['routes']['public']['by_address'], (getenv('RATE_PERIOD') ?: '2') . ' seconds'),
        );
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function call(array $step): array
    {
        $request = Request::create("/{$step['route']}", server: ['REMOTE_ADDR' => $step['address']]);
        $response = $this->application->handle($request);
        $this->application->terminate($request, $response);
        $wait = $response->headers->get('Retry-After');

        if ($response->getStatusCode() === Response::HTTP_TOO_MANY_REQUESTS) {
            $this->refused = ['route' => $step['route'], 'address' => $step['address'], 'seconds' => (int) $wait];
        }

        return ['status' => $response->getStatusCode(), 'tells_wait' => $wait !== null && (int) $wait > 0];
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function calls(array $step): array
    {
        $answers = array_map(fn (): array => $this->call($step), range(1, $step['n']));

        return ['passed' => count(array_filter($answers, static fn (array $answer): bool => $answer['status'] === Response::HTTP_OK))];
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function again(array $step): array
    {
        $refused = $this->refused ?? throw new LogicException('Nothing was refused.');
        sleep($refused['seconds']);

        return $this->call($refused);
    }
}
