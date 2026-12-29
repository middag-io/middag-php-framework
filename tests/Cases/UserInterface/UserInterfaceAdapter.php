<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\UserInterface;

use LogicException;
use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Runtime\NoAuthenticator;
use Middag\Framework\Runtime\SecurityHeaders;
use Middag\Framework\Tests\Cases\Applications;
use Middag\Framework\Tests\Cases\DatabaseServer;
use Middag\Framework\Tests\Cases\RunningApplication;
use Middag\Framework\Tests\Cases\TemporaryProject;
use Middag\Ui\Table\CrudBuilder;
use PDO;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Asks a standalone application, and reads the headers as a browser does. What
 * the address of a list says is written by the browser, and has no answer here.
 */
final class UserInterfaceAdapter
{
    private ?RunningApplication $application = null;

    /** @param array<string, mixed> $suite */
    public function __construct(private readonly array $suite, private readonly TemporaryProject $project) {}

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function frame(array $step): array
    {
        $headers = $this->send(Request::create('/screen'))->headers;

        if (preg_match('/^frame-ancestors (.+)$/', (string) $headers->get('Content-Security-Policy'), $match) !== 1) {
            return ['shows' => true];
        }

        // A browser reads the older header only when there is no `frame-ancestors`.
        return ['shows' => in_array($step['by'], explode(' ', $match[1]), true)];
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function open(array $step): array
    {
        $response = $this->send(Request::create('/text', 'GET', ['content' => $step['content'], 'status' => $step['status'] ?? 200]));

        if ($response->getStatusCode() !== ($step['status'] ?? 200) || $response->getContent() !== $step['content']) {
            throw new LogicException("Another answer came: {$response->getStatusCode()} {$response->getContent()}");
        }

        // Without this header the browser looks at the content, and guesses.
        return ['opened_as' => $response->headers->get('X-Content-Type-Options') === 'nosniff' ? strtok((string) $response->headers->get('Content-Type'), ';') : 'guessed'];
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function read_from(array $step): array
    {
        $allowed = $this->send(Request::create('/shared', server: ['HTTP_ORIGIN' => $step['site']]))->headers->get('Access-Control-Allow-Origin');

        return ['reads' => $allowed === '*' || $allowed === $step['site']];
    }

    /**
     * The library has its own names in the address: the ones of the case
     * become them.
     *
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function open_address(array $step): array
    {
        parse_str(ltrim($step['address'], '?'), $asked);
        $state = ['page' => $asked['page'], 'sort' => $asked['order'], 'direction' => 'asc', 'filter' => array_diff_key($asked, ['page' => 1, 'order' => 1])];
        $response = $this->send(Request::create('/records', 'GET', [CrudBuilder::tableKey('records') => array_filter($state)]));

        if ($response->getStatusCode() !== 200) {
            return ['error' => $response->getStatusCode()];
        }

        $table = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR)['layout']['regions']['content'][0]['data'];

        return ['page' => $table['pagination']['page'], 'order' => $table['sort']['column'], 'filters' => $table['filters']['applied'], 'error' => null];
    }

    private function send(Request $request): Response
    {
        $this->application ??= Applications::start(
            projectDir: $this->project->directory,
            databaseUrl: $this->database(),
            debug: false,
            authenticator: NoAuthenticator::None,
            accessDefault: AccessDefault::Public,
            environment: 'test',
            trustedHosts: ['^localhost$'],
            rateLimit: null,
            securityHeaders: new SecurityHeaders(frameAncestors: ["'self'", ...$this->suite['world']['frames_from']]),
        );
        $response = $this->application->handle($request);
        $this->application->terminate($request, $response);

        return $response;
    }

    /** The rows of the list. */
    private function database(): string
    {
        $database = DatabaseServer::emptyDatabase($this->project->directory);
        $connection = new PDO(...$database->pdo);
        $connection->exec('CREATE TABLE records (id INTEGER NOT NULL PRIMARY KEY, name VARCHAR(20) NOT NULL, state VARCHAR(20) NOT NULL, created_at INTEGER NOT NULL)');

        foreach ($this->suite['world']['rows'] as ['id' => $id, 'state' => $state]) {
            $connection->prepare('INSERT INTO records (id, name, state, created_at) VALUES (?, ?, ?, ?)')->execute([$id, "Record {$id}", $state, $id]);
        }

        return $database->url;
    }
}
