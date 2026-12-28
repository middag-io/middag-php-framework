<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Session;

use Middag\Framework\Http\Session\RequestAwareNativeSessionStorage;
use Middag\Framework\Http\Session\SessionOptionsResolver;
use Middag\Framework\Http\Session\SessionStorageFactory;
use Middag\Framework\Tests\Http\Session\Support\BuiltInServer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The native storage opens with the resolved options in a real web SAPI.
 *
 * The built-in server is the `cli-server` SAPI, a web SAPI, where PHPUnit's own
 * CLI SAPI would refuse the native storage.
 *
 * @internal
 */
#[CoversClass(SessionStorageFactory::class)]
#[CoversClass(SessionOptionsResolver::class)]
final class NativeSessionWebSapiTest extends TestCase
{
    private BuiltInServer $server;

    protected function setUp(): void
    {
        $this->server = new BuiltInServer();
    }

    protected function tearDown(): void
    {
        $this->server->stop();
    }

    #[Test]
    public function nativeStorageUsesResolvedOptions(): void
    {
        $this->startServer([
            'session.use_strict_mode=0', 'session.cookie_httponly=0', 'session.cookie_samesite=',
            'session.cookie_secure=0', 'session.use_only_cookies=0', 'session.use_trans_sid=1',
        ]);

        $response = $this->server->get('/ini');
        $ini = json_decode($response['body'], true, flags: \JSON_THROW_ON_ERROR);

        $this->assertIsArray($ini);
        $this->assertSame(RequestAwareNativeSessionStorage::class, $ini['class']);
        $this->assertSame('1', $ini['cookie_httponly']);
        $this->assertSame('Lax', ucfirst(strtolower((string) $ini['cookie_samesite'])));
        $this->assertSame('1', $ini['use_strict_mode']);
        $this->assertSame('0', $ini['cache_limiter']);
        $this->assertSame('1', $ini['use_only_cookies'], 'forced through ini_set, outside the storage options');
        $this->assertSame('0', $ini['use_trans_sid'], 'forced through ini_set, outside the storage options');
        $this->assertSame('0', $ini['cookie_secure']);
    }

    #[Test]
    public function theSecureFlagFollowsTheRequest(): void
    {
        $this->startServer([]);

        $this->assertSame('1', $this->ini('/ini?https=1')['cookie_secure']);
        $this->assertSame('0', $this->ini('/ini')['cookie_secure']);
    }

    #[Test]
    public function aStrictIniIsNotLoosened(): void
    {
        $this->startServer(['session.cookie_samesite=Strict']);

        $this->assertSame('strict', strtolower((string) $this->ini('/ini')['cookie_samesite']));
    }

    #[Test]
    public function theRecordIsKeptForOneDayOrForTheWholeSession(): void
    {
        $this->startServer(['session.gc_maxlifetime=1440']);

        $this->assertSame('1440', $this->ini('/ini')['gc_maxlifetime'], 'with no lifetime the ini decides');
        $this->assertSame('86400', $this->ini('/ini?lifetime=43200')['gc_maxlifetime']);
        $this->assertSame('172800', $this->ini('/ini?lifetime=172800')['gc_maxlifetime']);
    }

    #[Test]
    public function aLongerSweepOfTheIniStays(): void
    {
        $this->startServer(['session.gc_maxlifetime=2592000']);

        $this->assertSame('2592000', $this->ini('/ini?lifetime=43200')['gc_maxlifetime'], 'another application may share the directory');
    }

    /**
     * @param list<string> $ini
     */
    private function startServer(array $ini): void
    {
        if (!$this->server->start($ini)) {
            $this->markTestSkipped('proc_open is not available, so no web server can be started.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function ini(string $path): array
    {
        $ini = json_decode($this->server->get($path)['body'], true, flags: \JSON_THROW_ON_ERROR);
        $this->assertIsArray($ini);

        return $ini;
    }
}
