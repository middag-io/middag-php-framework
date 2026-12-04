<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http;

use Middag\Framework\Http\SapiResponseEmitter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * The default emitter sends the status, the headers and the body of the
 * response. The status and the body are read in a separate process, where no
 * output has been sent yet; the headers are read back through Xdebug in a child
 * process, because the CLI SAPI keeps no header list.
 *
 * @internal
 */
#[CoversClass(SapiResponseEmitter::class)]
final class SapiResponseEmitterTest extends TestCase
{
    #[Test]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function itSendsTheStatusAndTheBody(): void
    {
        $response = new Response('the body', 201, ['X-Probe' => 'one', 'Content-Type' => 'text/plain']);

        ob_start();

        try {
            (new SapiResponseEmitter())->emit($response);
            $body = (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }

        self::assertSame('the body', $body);
        self::assertSame(201, http_response_code());
    }

    #[Test]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function aNoContentResponseSendsItsStatusAndNoBody(): void
    {
        $response = new Response('', 204);

        ob_start();

        try {
            (new SapiResponseEmitter())->emit($response);
            $body = (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }

        self::assertSame('', $body);
        self::assertSame(204, http_response_code());
    }

    #[Test]
    public function itSendsTheHeadersOfTheResponse(): void
    {
        if (!extension_loaded('xdebug')) {
            self::markTestSkipped('The CLI SAPI keeps no header list; Xdebug records what header() was given.');
        }

        $autoload = dirname(__DIR__, 2) . '/vendor/autoload.php';
        $script = sprintf(
            '<?php require %s; ob_start(); (new %s())->emit(new %s("x", 202, ["X-Probe" => "one", "Content-Type" => "text/plain"])); ob_end_clean(); echo json_encode(xdebug_get_headers());',
            var_export($autoload, true),
            SapiResponseEmitter::class,
            Response::class,
        );

        $file = tempnam(sys_get_temp_dir(), 'emit');
        self::assertNotFalse($file);
        file_put_contents($file, $script);

        try {
            $output = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' -d xdebug.mode=develop ' . escapeshellarg($file) . ' 2>/dev/null');
        } finally {
            unlink($file);
        }

        /** @var list<string> $headers */
        $headers = json_decode($output, true);

        self::assertIsArray($headers, 'the child process printed the recorded headers');
        self::assertContains('X-Probe: one', $headers);
        self::assertNotEmpty(array_filter($headers, static fn (string $header): bool => str_starts_with(strtolower($header), 'content-type: text/plain')));
    }
}
