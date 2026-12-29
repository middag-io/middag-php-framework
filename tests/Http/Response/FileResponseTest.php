<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Response;

use Middag\Framework\Exception\MiddagInfrastructureException;
use Middag\Framework\Filesystem\Contract\OpenFileInterface;
use Middag\Framework\Filesystem\LocalFilesystem;
use Middag\Framework\Http\Response\FileResponse;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * @internal
 */
#[CoversClass(FileResponse::class)]
final class FileResponseTest extends TestCase
{
    private const string PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';

    private const string GIF = 'R0lGODlhAQABAIAAAAAAAP///ywAAAAAAQABAAACAUwAOw==';

    #[Test]
    public function aFileIsDownloadedAndNothingIsGuessedOrKept(): void
    {
        $file = $this->file(['<html><script>', 'steal()</script></html>']);
        $response = FileResponse::download($file, 'report.html');

        self::assertSame('application/octet-stream', $response->headers->get('Content-Type'));
        self::assertSame('attachment; filename=report.html', $response->headers->get('Content-Disposition'));
        self::assertSame('37', $response->headers->get('Content-Length'));
        self::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        self::assertTrue($response->headers->hasCacheControlDirective('private'));
        self::assertSame('<html><script>steal()</script></html>', $this->sent($response));
        self::assertTrue($file->closed);
    }

    #[Test]
    #[DataProvider('contents')]
    public function onlyAPictureOpensInThePage(string $content, string $name, ?string $type): void
    {
        $response = FileResponse::picture($this->file([$content]), $name);

        self::assertSame($type ?? 'application/octet-stream', $response->headers->get('Content-Type'));
        self::assertStringStartsWith(null === $type ? 'attachment;' : 'inline;', (string) $response->headers->get('Content-Disposition'));
        self::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        self::assertSame($content, $this->sent($response), 'the piece that was read is not lost');
    }

    /**
     * @return iterable<string, array{string, string, null|string}>
     */
    public static function contents(): iterable
    {
        yield 'a PNG' => [(string) base64_decode(self::PNG, true), 'face.png', 'image/png'];

        yield 'a GIF with the name of a document' => [(string) base64_decode(self::GIF, true), 'report.pdf', 'image/gif'];

        yield 'a photo whose size comes later in the file' => ["\xff\xd8\xff\xe1\xff\xfeExif", 'photo.jpg', 'image/jpeg'];

        yield 'a WebP' => ["RIFF\n\x00\x00\x00WEBPVP8 ", 'face.webp', 'image/webp'];

        yield 'a sound' => ["RIFF\n\x00\x00\x00WAVEfmt ", 'voice.wav', null];

        yield 'a page dressed as a picture' => ['<html><script>steal()</script></html>', 'face.gif', null];

        yield 'a drawing that may hold a script' => ['<svg xmlns="http://www.w3.org/2000/svg" width="1" height="1"><script>steal()</script></svg>', 'face.svg', null];

        yield 'a document' => ["%PDF-1.7\n", 'invoice.pdf', null];

        yield 'nothing' => ['', 'face.png', null];
    }

    #[Test]
    public function aPdfOpensOnlyWhereTheRouteDeclaresIt(): void
    {
        $response = FileResponse::pdf($this->file(["%PDF-1.7\n", 'page']), 'invoice.pdf');

        self::assertSame('application/pdf', $response->headers->get('Content-Type'));
        self::assertSame('inline; filename=invoice.pdf', $response->headers->get('Content-Disposition'));
        self::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        self::assertSame("%PDF-1.7\npage", $this->sent($response));

        foreach (['<html>%PDF-1.7', (string) base64_decode(self::PNG, true), '<svg onload="steal()">', ''] as $content) {
            $other = FileResponse::pdf($this->file([$content]), 'invoice.pdf');

            self::assertSame('application/octet-stream', $other->headers->get('Content-Type'));
            self::assertStringStartsWith('attachment;', (string) $other->headers->get('Content-Disposition'));
        }
    }

    #[Test]
    #[DataProvider('names')]
    public function theNameCannotChangeTheAnswer(string $name, string $expected): void
    {
        $header = (string) FileResponse::download($this->file(['x']), $name)->headers->get('Content-Disposition');

        self::assertSame('attachment; ' . $expected, $header);
        self::assertDoesNotMatchRegularExpression('/[\x00-\x1f\x7f]/', $header);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function names(): iterable
    {
        yield 'another header' => ["a\r\nSet-Cookie: x=1.pdf", 'filename="aSet-Cookie: x=1.pdf"'];

        yield 'accents' => ['maçã.pdf', "filename=ma__.pdf; filename*=utf-8''ma%C3%A7%C3%A3.pdf"];

        yield 'a folder' => ['../../etc/passwd', 'filename=..-..-etc-passwd'];

        yield 'a quote' => ['a".pdf', 'filename=a-.pdf'];

        yield 'a percentage' => ['50%.pdf', "filename=50_.pdf; filename*=utf-8''50%25.pdf"];

        yield 'a mark that turns the text around' => ["cod\u{202E}fdp.exe", 'filename=codfdp.exe'];

        yield 'not a text' => ["a\xff.pdf", 'filename="a?.pdf"'];

        yield 'nothing' => [' .. ', 'filename=file'];
    }

    #[Test]
    public function aLargeFileLeavesInPiecesFromTheStore(): void
    {
        $folder = sys_get_temp_dir() . '/mfw-answer-' . bin2hex(random_bytes(6));
        $files = new LocalFilesystem($folder);
        $content = str_repeat('0123456789abcdef', 163_840);
        $files->write('export.csv', $content);

        try {
            $response = FileResponse::download($files->open('export.csv'), 'export.csv');
            $pieces = 0;
            $hash = hash_init('sha256');
            ob_start(static function (string $piece) use (&$pieces, $hash): string {
                $pieces += '' === $piece ? 0 : 1;
                hash_update($hash, $piece);

                return '';
            });
            $response->sendContent();
            ob_end_clean();

            self::assertSame(hash('sha256', $content), hash_final($hash));
            self::assertGreaterThan(2, $pieces);
        } finally {
            $files->delete('export.csv');
            @rmdir($folder);
        }
    }

    #[Test]
    public function aFileThatFailsHalfwayIsClosedAndTheFailureIsTold(): void
    {
        $file = $this->file(['abc'], new MiddagInfrastructureException('The file could not be read to its end.'));
        $response = FileResponse::download($file, 'a.pdf');

        try {
            $this->sent($response);
            self::fail('Half of a file is not the file.');
        } catch (MiddagInfrastructureException) {
            self::assertTrue($file->closed);
        }
    }

    #[Test]
    public function aPictureThatCannotBeReadIsClosed(): void
    {
        $file = $this->file([], new MiddagInfrastructureException('The file could not be read.'));

        try {
            FileResponse::picture($file, 'face.png');
            self::fail('The failure is told.');
        } catch (MiddagInfrastructureException) {
            self::assertTrue($file->closed);
        }
    }

    #[Test]
    public function aQuestionThatAsksOnlyTheHeadersHasThem(): void
    {
        $response = FileResponse::download($this->file(['abc']), 'a.pdf')->prepare(Request::create('/', 'HEAD'));

        self::assertSame('3', $response->headers->get('Content-Length'));
        self::assertSame('', $this->sent($response));
    }

    private function sent(FileResponse $response): string
    {
        $sent = '';
        ob_start(static function (string $piece) use (&$sent): string {
            $sent .= $piece;

            return '';
        });

        try {
            $response->sendContent();
        } finally {
            ob_end_clean();
        }

        return $sent;
    }

    /**
     * A store that allows one reading.
     *
     * @param list<string> $pieces
     */
    private function file(array $pieces, ?MiddagInfrastructureException $failure = null): OpenFileInterface
    {
        return new class($pieces, $failure) implements OpenFileInterface {
            public bool $closed = false;

            private bool $read = false;

            /**
             * @param list<string> $content
             */
            public function __construct(private readonly array $content, private readonly ?MiddagInfrastructureException $failure) {}

            public function size(): int
            {
                return \strlen(implode('', $this->content));
            }

            public function pieces(int $offset = 0, ?int $length = null): iterable
            {
                if ($this->read) {
                    throw new MiddagInfrastructureException('One reading only.');
                }

                $this->read = true;

                return $this->give();
            }

            public function close(): void
            {
                $this->closed = true;
            }

            /**
             * @return iterable<string>
             */
            private function give(): iterable
            {
                yield from array_filter($this->content, static fn (string $piece): bool => '' !== $piece);

                if ($this->failure instanceof MiddagInfrastructureException) {
                    throw $this->failure;
                }
            }
        };
    }
}
