<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Runtime;

use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Kernel\Facade\AbstractFacade;
use Middag\Framework\Persistence\Model;
use Middag\Framework\Runtime\Internal\VersionMarkListener;
use Middag\Framework\Runtime\NoAuthenticator;
use Middag\Framework\Runtime\StandaloneApp;
use Middag\Framework\Shared\Util\Environment;
use Middag\Framework\Tests\Bus\Command\Fixture\RecordingLogger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * One request of the whole composition: the same id in the answer and in the log.
 *
 * @internal
 */
#[CoversClass(StandaloneApp::class)]
#[CoversClass(VersionMarkListener::class)]
final class StandaloneRequestIdTest extends TestCase
{
    private RecordingLogger $logger;

    protected function setUp(): void
    {
        $this->logger = new RecordingLogger();
    }

    protected function tearDown(): void
    {
        Request::setTrustedProxies([], -1);
        Request::setTrustedHosts([]);
        Environment::reset();
        AbstractFacade::clearResolvedInstances();
        AbstractFacade::setFacadeContainer(null);
        Model::unsetEventDispatcher();
    }

    #[Test]
    public function theAnswerAndTheLinesHaveTheSameId(): void
    {
        $app = $this->app(environment: 'testing');
        $first = $this->serve($app, Request::create('http://localhost/log', server: ['HTTP_X_REQUEST_ID' => 'x-9']));
        $second = $this->serve($app, Request::create('http://localhost/log'));

        $ids = [$first->headers->get('X-Request-Id'), $second->headers->get('X-Request-Id')];
        self::assertNotContains('x-9', $ids);
        self::assertNotSame($ids[0], $ids[1]);
        self::assertSame($ids, array_column($this->traces('login failed'), 'requestId'));
        self::assertSame(['requestId' => $ids[0], 'version' => 'unknown', 'environment' => 'testing', 'event' => 'library_message'], $this->traces('login failed')[0]);
    }

    #[Test]
    public function theAnswerOfAnErrorHasTheIdOfItsLine(): void
    {
        $response = $this->serve($this->app(), Request::create('http://localhost/boom'));

        self::assertSame(500, $response->getStatusCode());
        self::assertSame([$response->headers->get('X-Request-Id')], array_column($this->traces('connect failed'), 'requestId'));
    }

    #[Test]
    public function aNewVersionLeavesOneMark(): void
    {
        $app = $this->app(version: '1.5.0%');
        $this->serve($app, Request::create('http://localhost/'));
        $this->serve($app, Request::create('http://localhost/'));

        $marks = $this->traces('version_started');
        self::assertCount(1, $marks);
        self::assertSame('1.5.0%', $marks[0]['version']);
        self::assertSame('version_started', $marks[0]['event']);
        self::assertNotNull($marks[0]['requestId']);
    }

    #[Test]
    public function theCopiesThatShareThePoolMarkEachChangeOnce(): void
    {
        $pool = new ArrayAdapter();

        foreach (['1.4.0', '1.5.0', '1.5.0', '1.4.0'] as $version) {
            (new VersionMarkListener($pool, $this->logger, $version))->mark();
        }

        self::assertCount(3, $this->logger->records);
        self::assertSame(['warning'], array_values(array_unique(array_column($this->logger->records, 'level'))), 'the log of production has it');
    }

    private function serve(StandaloneApp $app, Request $request): Response
    {
        $response = $app->handle($request);
        $app->terminate($request, $response);

        return $response;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function traces(string $fragment): array
    {
        $traces = [];

        foreach ($this->logger->records as $record) {
            if (str_contains((string) $record['message'], $fragment)) {
                self::assertSame('_trace', array_key_last($record['context']));
                $traces[] = $record['context']['_trace'];
            }
        }

        return $traces;
    }

    private function app(string $environment = 'test', ?string $version = null): StandaloneApp
    {
        return StandaloneApp::create(
            projectDir: __DIR__ . '/../Fixtures/App',
            debug: true,
            authenticator: NoAuthenticator::None,
            accessDefault: AccessDefault::Public,
            environment: $environment,
            logger: $this->logger,
            version: $version,
        );
    }
}
