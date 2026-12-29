<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Access;

use Doctrine\DBAL\DriverManager;
use LogicException;
use Middag\Framework\Http\Session\DatabaseSessionGenerationStore;
use Middag\Framework\Tests\Cases\Applications;
use Middag\Framework\Tests\Cases\DatabaseServer;
use Middag\Framework\Tests\Cases\TemporaryProject;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;

/**
 * Does what the browser and the other systems do, over HTTP: it keeps the
 * cookies and sends the headers. The application runs in the web server of
 * PHP, in production, behind a server that ends the https.
 */
final class AccessAdapter
{
    /** What a browser that has Sec-Fetch-Site sends. */
    public const string NEW_BROWSER = '';

    /** What a browser that does not have it sends: only the origin. */
    public const string OLD_BROWSER = 'only with the origin';

    /** The cookie of the session, that the library names after the application. */
    public const string COOKIE = 'example_access_session';

    private const string ORIGIN = 'https://app.example.org';

    private readonly WebServer $server;

    /** @var array<string, mixed> */
    private array $world;

    /** @var array<string, array<string, string>> the cookies of each session */
    private array $browsers = [];

    /** @param array<string, mixed> $suite */
    public function __construct(array $suite, private readonly TemporaryProject $project, private readonly string $browser)
    {
        $world = $suite['world'];
        $this->world = [
            'at' => 0,
            'down' => false,
            'permissions' => array_map(static fn (array $customers): array => array_merge(...array_values($customers)), $world['permissions']),
            'customers' => array_map(static fn (array $customers): string => (string) array_key_first($customers), $world['permissions']),
            'contracts' => $world['contracts'],
            'credentials' => $world['credentials'],
        ];
        $this->tell([]);
        $database = DatabaseServer::emptyDatabase($project->directory);
        DriverManager::getConnection($database->dbal)->executeStatement('CREATE TABLE ' . DatabaseSessionGenerationStore::TABLE . ' (person_key CHAR(64) NOT NULL PRIMARY KEY, generation INTEGER NOT NULL DEFAULT 0)');
        $this->server = new WebServer(Applications::process('access', __DIR__ . '/server.php'), $project->directory, ['CASE_FOLDER' => $project->directory, 'CASE_DATABASE' => $database->url]);
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function sign_in(array $step): array
    {
        $this->tell(['at' => $step['at']]);
        $cookies = isset($step['carrying']) ? $this->cookiesOf($step['carrying']) : [];
        [$answer, $cookies] = $this->fromOurScreen('/sign-in?sub=' . rawurlencode($step['sub']), $cookies);
        $this->browsers[$step['as']] = $cookies;

        return ['entered' => $answer['status'] === Response::HTTP_NO_CONTENT];
    }

    /**
     * Somebody else has a copy of the cookie, so the one of before is kept.
     *
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function sign_out(array $step): array
    {
        $this->tell(['at' => $step['at']]);
        [$answer] = $this->fromOurScreen('/sign-out', $this->cookiesOf($step['session']));

        if ($answer['status'] !== Response::HTTP_NO_CONTENT) {
            throw new LogicException("Leaving answered {$answer['status']}: {$answer['body']}");
        }

        return [];
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function end_sessions(array $step): array
    {
        $this->tell(['at' => $step['at']]);
        $answer = $this->send('POST', '/end-sessions?sub=' . rawurlencode($step['sub']), []);

        if ($answer['status'] !== Response::HTTP_NO_CONTENT) {
            throw new LogicException("Ending the sessions answered {$answer['status']}: {$answer['body']}");
        }

        return [];
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function set(array $step): array
    {
        $this->tell(['at' => $step['at']] + ($step['permissions'] === 'down'
            ? ['down' => true]
            : ['permissions' => [$step['sub'] => $step['permissions']] + $this->world['permissions']]));

        return [];
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function request(array $step): array
    {
        $this->tell(['at' => $step['at']]);
        $cookies = isset($step['session']) ? $this->cookiesOf($step['session']) : [];
        $from = $step['from'] ?? 'nothing';
        $target = $step['path'];
        $headers = $this->whereFrom($from);

        if ($from === 'app') {
            $cookies = $this->open($cookies);
            $headers += isset($cookies['XSRF-TOKEN']) ? ['X-XSRF-TOKEN' => $cookies['XSRF-TOKEN']] : [];
        }

        if (isset($step['credential'])) {
            $headers['Authorization'] = "Bearer {$step['credential']}";
        }

        if (isset($step['method_override'])) {
            $headers['X-HTTP-Method-Override'] = $step['method_override'];
            $target .= "?_method={$step['method_override']}";
        }

        @unlink($this->project->directory . '/ran');
        $answer = $this->send($step['method'], $target, $cookies, $headers, isset($step['body']) ? json_encode((object) $step['body'], JSON_THROW_ON_ERROR) : '');
        $kept = implode(', ', $answer['headers']['cache-control'] ?? []);

        return [
            'status' => $answer['status'],
            'ran' => is_file($this->project->directory . '/ran'),
            'code' => json_decode($answer['body'], true)['error'] ?? null,
            'cacheable' => !str_contains($kept, 'private') && !str_contains($kept, 'no-store'),
        ];
    }

    /**
     * The library has nothing that creates a key.
     *
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function create_key(array $step): array
    {
        return ['created' => false];
    }

    public function stop(): void
    {
        $this->server->stop();
    }

    /** @return array<string, string> a name that is not of a session is a value that somebody chose */
    private function cookiesOf(string $session): array
    {
        return $this->browsers[$session] ?? [self::COOKIE => $session];
    }

    /**
     * Opens our screen, which gives the token to who has a session.
     *
     * @param array<string, string> $cookies
     *
     * @return array<string, string>
     */
    private function open(array $cookies): array
    {
        return $this->keep($cookies, $this->send('GET', '/screen', $cookies));
    }

    /**
     * @param array<string, string> $cookies
     *
     * @return array{array{status: int, headers: array<string, list<string>>, body: string}, array<string, string>}
     */
    private function fromOurScreen(string $target, array $cookies): array
    {
        $cookies = $this->open($cookies);
        $answer = $this->send('POST', $target, $cookies, $this->whereFrom('app') + (isset($cookies['XSRF-TOKEN']) ? ['X-XSRF-TOKEN' => $cookies['XSRF-TOKEN']] : []));

        return [$answer, $this->keep($cookies, $answer)];
    }

    /** @return array<string, string> */
    private function whereFrom(string $from): array
    {
        [$origin, $site] = match ($from) {
            'app' => [self::ORIGIN, 'same-origin'],
            'other_site' => ['https://other.example', 'cross-site'],
            'sibling' => ['https://blog.example.org', 'same-site'],
            'lookalike' => [self::ORIGIN . '.other.example', 'cross-site'],
            'null_origin' => ['null', 'cross-site'],
            'nothing' => [null, null],
        };

        return ($origin === null ? [] : ['Origin' => $origin])
            + ($site === null || $this->browser === self::OLD_BROWSER ? [] : ['Sec-Fetch-Site' => $site]);
    }

    /**
     * @param array<string, string>                                                  $cookies
     * @param array{status: int, headers: array<string, list<string>>, body: string} $answer
     *
     * @return array<string, string>
     */
    private function keep(array $cookies, array $answer): array
    {
        foreach ($answer['headers']['set-cookie'] ?? [] as $line) {
            [$name, $value] = explode('=', explode(';', $line, 2)[0], 2);
            $cookies[$name] = rawurldecode($value);
        }

        return $cookies;
    }

    /**
     * @param array<string, string> $cookies
     * @param array<string, string> $headers
     *
     * @return array{status: int, headers: array<string, list<string>>, body: string}
     */
    private function send(string $method, string $target, array $cookies, array $headers = [], string $body = ''): array
    {
        return $this->server->request($method, $target, $headers + [
            'Host' => 'app.example.org',
            'X-Forwarded-For' => '192.0.2.1',
            'X-Forwarded-Host' => 'app.example.org',
            'X-Forwarded-Proto' => 'https',
            'X-Forwarded-Port' => '443',
            'Accept' => 'application/json',
        ] + ($body === '' ? [] : ['Content-Type' => 'application/json'])
          + ($cookies === [] ? [] : ['Cookie' => implode('; ', array_map(static fn (string $name, string $value): string => $name . '=' . rawurlencode($value), array_keys($cookies), $cookies))]), $body);
    }

    /** @param array<string, mixed> $change */
    private function tell(array $change): void
    {
        $this->world = $change + $this->world;
        file_put_contents($this->project->directory . '/world.json', json_encode($this->world, JSON_THROW_ON_ERROR));
    }
}
