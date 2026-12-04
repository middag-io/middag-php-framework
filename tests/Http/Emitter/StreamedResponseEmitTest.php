<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Emitter;

use LogicException;
use Middag\Framework\Http\Contract\ResponseEmitterInterface;
use Middag\Framework\Http\SapiResponseEmitter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The default emitter writes the body through `sendContent()`, so a streamed
 * response leaves in the chunks its callback produces and is never held as one
 * string.
 *
 * @internal
 */
#[CoversClass(SapiResponseEmitter::class)]
final class StreamedResponseEmitTest extends TestCase
{
    /** @var list<string> */
    private array $writes = [];

    #[Test]
    public function aStreamedResponseOfThreeChunksIsThreeWrites(): void
    {
        $response = new StreamedResponse(static function (): void {
            foreach (['alpha', 'beta', 'gamma'] as $chunk) {
                echo $chunk;
                ob_flush();
            }
        });

        $this->emitCollectingWrites(new SapiResponseEmitter(), $response);

        self::assertSame(['alpha', 'beta', 'gamma'], $this->writes);
    }

    #[Test]
    public function aBinaryFileResponseIsStreamedFromItsFile(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'emit');
        self::assertNotFalse($file);
        file_put_contents($file, 'file content');

        try {
            $this->emitCollectingWrites(new SapiResponseEmitter(), new BinaryFileResponse($file));
        } finally {
            unlink($file);
        }

        self::assertSame('file content', implode('', $this->writes));
    }

    #[Test]
    public function theBodyIsNeverCastToAString(): void
    {
        $response = new class('plain body') extends Response {
            public function __toString(): string
            {
                throw new LogicException('The emitter must not cast the response to a string.');
            }
        };

        $this->emitCollectingWrites(new SapiResponseEmitter(), $response);

        self::assertSame(['plain body'], $this->writes);
    }

    #[Test]
    public function theDefaultEmitterIsTheFrameworkContract(): void
    {
        self::assertInstanceOf(ResponseEmitterInterface::class, new SapiResponseEmitter());
    }

    private function emitCollectingWrites(ResponseEmitterInterface $emitter, Response $response): void
    {
        $this->writes = [];

        ob_start(function (string $buffer): string {
            if ('' !== $buffer) {
                $this->writes[] = $buffer;
            }

            return '';
        });

        try {
            $emitter->emit($response);
        } finally {
            ob_end_flush();
        }
    }
}
