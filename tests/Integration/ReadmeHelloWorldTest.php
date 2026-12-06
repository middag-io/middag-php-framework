<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Integration;

use Middag\Framework\Runtime\StandaloneApp;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The hello world of the README runs: its marked blocks, written by
 * `bin/readme-hello-world.php` into a fresh project, answer `GET /` with 200
 * over PHP's built-in server. The `readme-hello-world` CI job runs the same
 * blocks with a real Composer install; here the project's autoloader is this
 * repository's, with the `App\` prefix of the README added.
 *
 * @internal
 */
#[CoversClass(StandaloneApp::class)]
final class ReadmeHelloWorldTest extends TestCase
{
    private string $project = '';

    /** @var null|resource */
    private $server;

    protected function setUp(): void
    {
        $this->project = sys_get_temp_dir() . '/middag-readme-' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        if (\is_resource($this->server)) {
            proc_terminate($this->server);
            proc_close($this->server);
        }

        (new Filesystem())->remove($this->project);
    }

    #[Test]
    public function theReadmeHelloWorldAnswersGetSlash(): void
    {
        $root = \dirname(__DIR__, 2);
        exec(sprintf('%s %s %s %s 2>&1', escapeshellarg(\PHP_BINARY), escapeshellarg($root . '/bin/readme-hello-world.php'), escapeshellarg($root . '/README.md'), escapeshellarg($this->project)), $output, $code);
        self::assertSame(0, $code, implode("\n", $output));

        (new Filesystem())->dumpFile($this->project . '/vendor/autoload.php', sprintf(
            "<?php\n\n\$loader = require %s;\n\$loader->addPsr4('App\\\\', __DIR__ . '/../src/');\n\nreturn \$loader;\n",
            var_export($root . '/vendor/autoload.php', true),
        ));

        $port = $this->start();
        $handle = curl_init(sprintf('http://127.0.0.1:%d/', $port));
        curl_setopt_array($handle, [\CURLOPT_RETURNTRANSFER => true, \CURLOPT_TIMEOUT => 20]);
        $body = curl_exec($handle);

        self::assertSame(200, curl_getinfo($handle, \CURLINFO_RESPONSE_CODE));
        self::assertSame('Hello, world!', $body);
    }

    private function start(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertNotFalse($socket);
        $address = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        $port = (int) substr($address, (int) strrpos($address, ':') + 1);

        $process = proc_open(
            [\PHP_BINARY, '-S', '127.0.0.1:' . $port, 'public/index.php'],
            [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            $this->project,
            ['PATH' => (string) getenv('PATH')],
        );

        if (!\is_resource($process)) {
            throw new RuntimeException('The built-in server did not start.');
        }

        $this->server = $process;

        for ($attempt = 0; $attempt < 100; ++$attempt) {
            $probe = @fsockopen('127.0.0.1', $port, $errno, $error, 0.1);

            if (false !== $probe) {
                fclose($probe);

                return $port;
            }

            usleep(50_000);
        }

        throw new RuntimeException('The built-in server did not answer.');
    }
}
