<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Request;

use Closure;
use Middag\Framework\Http\ArgumentResolver\FormValueResolver;
use Middag\Framework\Http\Controller\AbstractController;
use Middag\Framework\Http\EventListener\RefusedFormListener;
use Middag\Framework\Http\Request\RequestPayload;
use Middag\Framework\Tests\Http\ArgumentResolver\Fixture\TitleFormRequest;
use Middag\Ui\Form\Contract\FormInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\HttpFoundation\Exception\RequestExceptionInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Throwable;

/**
 * Each kind of body, by each way of reading it.
 *
 * @internal
 */
#[CoversClass(RequestPayload::class)]
#[CoversClass(RefusedFormListener::class)]
#[CoversClass(FormValueResolver::class)]
final class RefusedBodyTest extends TestCase
{
    /**
     * @param Closure(Request): mixed $read
     */
    #[Test]
    #[DataProvider('bodies')]
    public function everyWayOfReadingGivesTheSameStatus(Closure $read, ?string $type, string $body, int $status): void
    {
        $request = Request::create('/orders', 'POST', content: $body);
        $request->headers->remove('Content-Type');

        if ($type !== null) {
            $request->headers->set('Content-Type', $type);
        }

        self::assertSame($status, self::answer(static fn (): mixed => $read($request)));
    }

    /**
     * @return iterable<string, array{Closure(Request): mixed, null|string, string, int}>
     */
    public static function bodies(): iterable
    {
        $kinds = [
            'XML' => ['application/xml', '<order/>', 415],
            'broken JSON' => ['application/json', '{"a":', 400],
            'JSON of an API, broken' => ['application/vnd.api+json', '{"a":', 400],
            'a form with nothing in it' => ['application/x-www-form-urlencoded', '&', 400],
            'nothing said, and not JSON' => [null, '<order/>', 400],
            'JSON' => ['application/json', '{"a":1}', 200],
            'JSON sent as a text' => ['text/plain', '{"a":1}', 200],
            'no body' => ['application/xml', '', 200],
        ];

        foreach (self::readers() as $reader => $read) {
            foreach ($kinds as $kind => $case) {
                yield $reader . ', ' . $kind => [$read, ...$case];
            }
        }
    }

    /**
     * @param array<string, string> $fields
     */
    #[Test]
    #[DataProvider('sizes')]
    public function onlyAFormThatPhpRefusedIsTooLarge(string $type, array $fields, int $size, int $limit, int $status): void
    {
        $request = Request::create('/orders', 'POST', $fields, server: ['CONTENT_TYPE' => $type, 'CONTENT_LENGTH' => (string) $size]);
        $event = new RequestEvent(self::createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST);

        self::assertSame($status, self::answer(static fn () => (new RefusedFormListener($limit))->onRequest($event)));
    }

    /**
     * @return iterable<string, array{string, array<string, string>, int, int, int}>
     */
    public static function sizes(): iterable
    {
        $form = 'application/x-www-form-urlencoded';

        yield 'a form that PHP refused' => [$form, [], 1025, 1024, 413];

        yield 'a form with files that PHP refused' => ['multipart/form-data; boundary=x', [], 1025, 1024, 413];

        yield 'a form at the limit' => [$form, [], 1024, 1024, 200];

        yield 'a form that arrived' => [$form, ['a' => '1'], 1025, 1024, 200];

        yield 'JSON, which PHP does not refuse' => ['application/json', [], 1025, 1024, 200];

        yield 'no limit' => [$form, [], 1025, 0, 200];
    }

    /**
     * @param Closure(): mixed $read
     */
    public static function answer(?Closure $read = null): int
    {
        try {
            $read();

            return 200;
        } catch (Throwable $throwable) {
            return match (true) {
                $throwable instanceof HttpExceptionInterface => $throwable->getStatusCode(),
                $throwable instanceof RequestExceptionInterface => 400,
                default => throw $throwable,
            };
        }
    }

    /**
     * @return array<string, Closure(Request): mixed>
     */
    private static function readers(): array
    {
        return [
            'RequestPayload' => static fn (Request $request): array => RequestPayload::extract($request),
            'a form request' => static function (Request $request): array {
                $form = new TitleFormRequest();
                $form->initialize($request);

                return $form->input();
            },
            'a controller' => static function (Request $request): void {
                $controller = new class extends AbstractController {};
                $controller->setRequest($request);
            },
            'a form' => static fn (Request $request): array => (new FormValueResolver(new ServiceLocator([
                FormInterface::class => static fn (): FormInterface => self::createStub(FormInterface::class),
            ])))->resolve($request, new ArgumentMetadata('form', FormInterface::class, false, false, null)),
        ];
    }
}
