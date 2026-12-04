<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\ArgumentResolver;

use Middag\Framework\Tests\Http\ArgumentResolver\Fixture\ProbeController;
use Middag\Framework\Tests\Http\ArgumentResolver\Support\ResolverHarness;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * `#[MapUploadedFile]` maps one named upload and a list of uploads (FW-019).
 * Uploads travel in a POST: the files are read from `$request->files`, never
 * from the body payload.
 *
 * @internal
 */
#[CoversNothing]
final class MapUploadedFileTest extends TestCase
{
    #[Test]
    public function theArgumentNameIsTheNameOfTheUpload(): void
    {
        $file = $this->file('avatar.txt');

        $probe = $this->dispatch(Request::create('/', 'POST', [], [], ['avatar' => $file]), 'upload');

        self::assertSame([$file], $probe->received);
    }

    #[Test]
    public function aNameInTheAttributeOverridesTheArgumentName(): void
    {
        $file = $this->file('photo.txt');

        $probe = $this->dispatch(Request::create('/', 'POST', [], [], ['photo' => $file]), 'uploadNamed');

        self::assertSame([$file], $probe->received);
    }

    #[Test]
    public function anArrayArgumentGetsTheListOfUploadsUnderOneName(): void
    {
        $first = $this->file('a.txt');
        $second = $this->file('b.txt');

        $probe = $this->dispatch(Request::create('/', 'POST', [], [], ['documents' => [$first, $second]]), 'uploadList');

        self::assertSame([[$first, $second]], $probe->received);
    }

    #[Test]
    public function aMissingRequiredUploadIsA422(): void
    {
        try {
            $this->dispatch(Request::create('/', 'POST'), 'upload');
            self::fail('A missing required upload must fail.');
        } catch (HttpException $httpException) {
            self::assertSame(422, $httpException->getStatusCode());
            // Symfony throws it with no ValidationFailedException, so no field map exists to convert.
            self::assertNull($httpException->getPrevious());
        }
    }

    #[Test]
    public function anOptionalUploadMayBeAbsent(): void
    {
        $probe = $this->dispatch(Request::create('/', 'POST'), 'uploadOptional');

        self::assertSame([null], $probe->received);
    }

    #[Test]
    public function aConstraintOnTheAttributeRefusesAnUploadWith422(): void
    {
        $big = $this->file('big.txt', str_repeat('x', 4096));

        try {
            $this->dispatch(Request::create('/', 'POST', [], [], ['avatar' => $big]), 'uploadLimited');
            self::fail('A file over the limit must fail.');
        } catch (HttpException $httpException) {
            self::assertSame(422, $httpException->getStatusCode());
        }
    }

    private function dispatch(Request $request, string $action): ProbeController
    {
        $harness = ResolverHarness::build(static function (ContainerBuilder $container): void {
            $container->register(ProbeController::class, ProbeController::class)->addTag('controller.service_arguments');
        });

        $harness->handle($request, ProbeController::class . '::' . $action);

        $probe = $harness->container->get(ProbeController::class);
        self::assertInstanceOf(ProbeController::class, $probe);

        return $probe;
    }

    private function file(string $name, string $content = 'content'): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'mfu');
        self::assertIsString($path);
        file_put_contents($path, $content);

        return new UploadedFile($path, $name, 'text/plain', null, true);
    }
}
