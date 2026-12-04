<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\EventListener;

use Exception;
use Middag\Framework\Exception\MiddagValidationException;
use Middag\Framework\Http\EventListener\ValidationFailedListener;
use Middag\Framework\Tests\Http\ArgumentResolver\Fixture\PayloadDto;
use Middag\Framework\Tests\Http\ArgumentResolver\Fixture\ProbeController;
use Middag\Framework\Tests\Http\ArgumentResolver\Fixture\SerializedNameDto;
use Middag\Framework\Tests\Http\ArgumentResolver\Support\ResolverHarness;
use Middag\Framework\Translation\TranslatableMessage;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\Exception\JsonException;
use Symfony\Component\HttpFoundation\Exception\SuspiciousOperationException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnsupportedMediaTypeHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Throwable;

/**
 * @internal
 */
#[CoversClass(ValidationFailedListener::class)]
final class ValidationFailedListenerTest extends TestCase
{
    #[Test]
    public function listensOnKernelExceptionAtPriority62(): void
    {
        self::assertSame(
            [KernelEvents::EXCEPTION => ['onKernelException', 62]],
            ValidationFailedListener::getSubscribedEvents(),
        );
    }

    #[Test]
    public function aValidationHttp422BecomesAMiddagValidationExceptionKeyedByTheWireNames(): void
    {
        $dto = new PayloadDto(-1, '');
        $failed = new ValidationFailedException($dto, new ConstraintViolationList([
            $this->violation('This value should be positive.', 'price'),
            $this->violation('This value should not be blank.', 'fullName'),
            $this->violation('Too short.', 'fullName'),
        ]));
        $original = HttpException::fromStatusCode(422, 'Unprocessable', $failed);

        $event = $this->dispatch($original);

        $converted = $event->getThrowable();
        self::assertInstanceOf(MiddagValidationException::class, $converted);
        self::assertSame($original, $converted->getPrevious());
        self::assertSame(422, $converted->getStatusCode());
        self::assertSame(['price', 'full_name'], array_keys($converted->errors()));
        self::assertInstanceOf(TranslatableMessage::class, $converted->errors()['price']);
        self::assertIsArray($converted->errors()['full_name']);
        self::assertCount(2, $converted->errors()['full_name']);
    }

    #[Test]
    public function aSerializedNameWinsInTheFieldName(): void
    {
        $failed = new ValidationFailedException(new SerializedNameDto(''), new ConstraintViolationList([
            $this->violation('Blank.', 'pageTitle'),
        ]));

        $converted = $this->dispatch(HttpException::fromStatusCode(422, 'x', $failed))->getThrowable();

        self::assertInstanceOf(MiddagValidationException::class, $converted);
        self::assertSame(['legacy_title'], array_keys($converted->errors()));
    }

    #[Test]
    public function aValueThatIsNotAnObjectKeepsTheViolationPath(): void
    {
        $failed = new ValidationFailedException(null, new ConstraintViolationList([
            $this->violation('Not an int.', 'pageNumber'),
            $this->violation('Class level.', ''),
        ]));

        $converted = $this->dispatch(HttpException::fromStatusCode(422, 'x', $failed))->getThrowable();

        self::assertInstanceOf(MiddagValidationException::class, $converted);
        self::assertSame(['pageNumber', '_'], array_keys($converted->errors()));
    }

    #[Test]
    #[DataProvider('untouched')]
    public function anyOtherThrowablePassesThroughUntouched(Throwable $throwable): void
    {
        self::assertSame($throwable, $this->dispatch($throwable)->getThrowable());
    }

    /**
     * @return iterable<string, array{Throwable}>
     */
    public static function untouched(): iterable
    {
        $failed = new ValidationFailedException(new PayloadDto(1, 'a'), new ConstraintViolationList([]));

        yield '404 from MapQueryString' => [HttpException::fromStatusCode(404, 'x', $failed)];

        yield '400 with a validation failure' => [HttpException::fromStatusCode(400, 'x', $failed)];

        yield 'malformed json 400' => [new BadRequestHttpException('Request body is not valid JSON.')];

        yield '415' => [new UnsupportedMediaTypeHttpException('Unsupported Media Type')];

        yield '422 without a validation failure' => [HttpException::fromStatusCode(422, 'x')];

        yield '422 with another previous' => [HttpException::fromStatusCode(422, 'x', new Exception('other'))];

        yield 'request exception interface (malformed body)' => [new JsonException('Could not decode request body.')];

        yield 'suspicious operation' => [new SuspiciousOperationException('Invalid host')];

        yield 'not found' => [new NotFoundHttpException('nope')];

        yield 'plain exception' => [new Exception('boom')];
    }

    #[Test]
    public function aMappedPayloadFailureReachesLaterListenersAsAMiddagValidationException(): void
    {
        $harness = ResolverHarness::build(static function (ContainerBuilder $container): void {
            $container->register(ProbeController::class, ProbeController::class)->addTag('controller.service_arguments');
        });
        $harness->dispatcher->addSubscriber(new ValidationFailedListener());

        $seen = null;
        $harness->dispatcher->addListener(KernelEvents::EXCEPTION, static function (ExceptionEvent $event) use (&$seen): void {
            $seen = $event->getThrowable();
            $event->setResponse(new Response('rendered', 422));
        });

        $request = Request::create('/', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{"price":-1,"full_name":"A"}');
        $response = $harness->handle($request, ProbeController::class . '::payload', [], true);

        self::assertSame(422, $response->getStatusCode());
        self::assertInstanceOf(MiddagValidationException::class, $seen);
        self::assertSame(['price'], array_keys($seen->errors()));
        self::assertInstanceOf(HttpException::class, $seen->getPrevious());
    }

    private function dispatch(Throwable $throwable): ExceptionEvent
    {
        $kernel = new class implements HttpKernelInterface {
            public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = true): Response
            {
                return new Response();
            }
        };
        $event = new ExceptionEvent($kernel, new Request(), HttpKernelInterface::MAIN_REQUEST, $throwable);

        (new ValidationFailedListener())->onKernelException($event);

        return $event;
    }

    private function violation(string $message, string $path): ConstraintViolation
    {
        return new ConstraintViolation($message, $message, [], null, $path, null);
    }
}
