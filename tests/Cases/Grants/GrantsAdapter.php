<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Grants;

use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Runtime\NoAuthenticator;
use Middag\Framework\Tests\Cases\Applications;
use Middag\Framework\Tests\Cases\Grants\App\src\Things;
use Middag\Framework\Tests\Cases\RunningApplication;
use Symfony\Component\HttpFoundation\Request;

/**
 * Opens and writes the things of the case. Who may reach each one is of the
 * application, and the case g17 is not about it: the person may do both.
 */
final readonly class GrantsAdapter
{
    private RunningApplication $application;

    /** @param array<string, mixed> $suite */
    public function __construct(array $suite, string $folder)
    {
        Things::$states = array_column(array_map(static fn (string $id, array $thing): array => [$id, $thing['state']], array_keys($suite['world']['things']), $suite['world']['things']), 1, 0);
        $this->application = Applications::start(
            projectDir: $folder,
            debug: false,
            authenticator: NoAuthenticator::None,
            accessDefault: AccessDefault::Public,
            environment: 'test',
            trustedHosts: ['^localhost$'],
        );
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function open(array $step): array
    {
        $request = Request::create("/things/{$step['thing']}", isset($step['action']) ? 'POST' : 'GET', server: ['HTTP_ACCEPT' => 'application/json', 'HTTP_ORIGIN' => 'http://localhost']);
        $response = $this->application->handle($request);
        $this->application->terminate($request, $response);
        $body = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        return ['status' => $response->getStatusCode(), 'code' => $body['error'] ?? null, 'why' => $body['message'] ?? null];
    }
}
