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

use DateTimeImmutable;
use Middag\Framework\Exception\MiddagValidationException;
use Middag\Framework\Http\EventListener\ValidationFailedListener;
use Middag\Framework\Http\Validation\ValidationErrorBag;
use Middag\Framework\Tests\Http\ArgumentResolver\Fixture\DateDto;
use Middag\Framework\Tests\Http\ArgumentResolver\Fixture\FormDateDto;
use Middag\Framework\Tests\Http\ArgumentResolver\Fixture\ProbeController;
use Middag\Framework\Tests\Http\ArgumentResolver\Support\ResolverHarness;
use Middag\Framework\Translation\MessageWithDefault;
use Middag\Framework\Translation\Resolver\ViolationKeyMap;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * A date posted by an HTML form (`2026-12-24`) maps with `#[Context]` on the
 * property (FW-019). The format key keeps the serializer off the loose
 * `new DateTime()` parser, which emits a deprecation on Symfony 8.1 (this
 * suite fails on any deprecation) and throws on 9.0. A date outside the format
 * is a field error under its wire name.
 *
 * @internal
 */
#[CoversNothing]
final class DateFormatMappingTest extends TestCase
{
    #[Test]
    public function aFormDateMapsWithTheFormatOfTheContext(): void
    {
        $probe = $this->dispatch(Request::create('/', 'POST', ['due_on' => '2026-12-24']), 'formDate');

        $dto = $probe->received[0];
        self::assertInstanceOf(FormDateDto::class, $dto);
        self::assertInstanceOf(DateTimeImmutable::class, $dto->dueOn);
        self::assertSame('2026-12-24', $dto->dueOn->format('Y-m-d'));
    }

    #[Test]
    public function aBangInTheFormatGivesMidnight(): void
    {
        $probe = $this->dispatch(Request::create('/', 'POST', ['due_on' => '2026-12-24']), 'date');

        $dto = $probe->received[0];
        self::assertInstanceOf(DateDto::class, $dto);
        self::assertSame('2026-12-24 00:00:00', $dto->dueOn->format('Y-m-d H:i:s'));
    }

    #[Test]
    public function aJsonDateInTheSameFormatMapsToo(): void
    {
        $request = Request::create('/', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{"due_on":"2026-12-24"}');

        $probe = $this->dispatch($request, 'date');

        $dto = $probe->received[0];
        self::assertInstanceOf(DateDto::class, $dto);
        self::assertSame('2026-12-24', $dto->dueOn->format('Y-m-d'));
    }

    #[Test]
    public function aDateOutsideTheFormatIsAFieldErrorUnderTheWireName(): void
    {
        foreach (['24/12/2026', 'tomorrow', '2026-12-24T10:00:00+00:00'] as $value) {
            $errors = $this->fieldErrors(Request::create('/', 'POST', ['due_on' => $value]), 'date');

            self::assertSame(['due_on'], array_keys($errors), $value);
            self::assertInstanceOf(MessageWithDefault::class, $errors['due_on'], $value);
        }
    }

    #[Test]
    public function anImpossibleCalendarDateIsAFieldErrorInsteadOfRollingOver(): void
    {
        foreach (['date', 'formDate'] as $action) {
            foreach (['2026-13-45', '2026-02-30'] as $value) {
                $errors = $this->fieldErrors(Request::create('/', 'POST', ['due_on' => $value]), $action);

                self::assertSame(['due_on'], array_keys($errors), $action . ' ' . $value);
                self::assertInstanceOf(MessageWithDefault::class, $errors['due_on'], $action . ' ' . $value);
            }
        }
    }

    #[Test]
    public function aRealCalendarDateStillMaps(): void
    {
        $probe = $this->dispatch(Request::create('/', 'POST', ['due_on' => '2026-02-28']), 'date');

        $dto = $probe->received[0];
        self::assertInstanceOf(DateDto::class, $dto);
        self::assertSame('2026-02-28', $dto->dueOn->format('Y-m-d'));

        $leap = $this->dispatch(Request::create('/', 'POST', ['due_on' => '2028-02-29']), 'date')->received[0];
        self::assertInstanceOf(DateDto::class, $leap);
        self::assertSame('2028-02-29', $leap->dueOn->format('Y-m-d'));
    }

    #[Test]
    public function aMissingDateIsAFieldErrorToo(): void
    {
        $errors = $this->fieldErrors(Request::create('/', 'POST', ['other' => 'x']), 'date');

        self::assertSame(['due_on'], array_keys($errors));
    }

    /**
     * @return array<string, mixed>
     */
    private function fieldErrors(Request $request, string $action): array
    {
        try {
            $this->dispatch($request, $action);
            self::fail('The date must be refused.');
        } catch (HttpException $httpException) {
            self::assertSame(422, $httpException->getStatusCode());
            $event = new ExceptionEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST, $httpException);
            (new ValidationFailedListener(new ValidationErrorBag(new ViolationKeyMap())))->onKernelException($event);

            $converted = $event->getThrowable();
            self::assertInstanceOf(MiddagValidationException::class, $converted);

            return $converted->errors();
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
}
