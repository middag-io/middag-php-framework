<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\EventListener;

use Exception;
use FilesystemIterator;
use Middag\Framework\Exception\MiddagValidationException;
use Middag\Framework\Http\EventListener\ValidationFailedListener;
use Middag\Framework\Http\Validation\ValidationErrorBag;
use Middag\Framework\Logging\LoggerFactory;
use Middag\Framework\Logging\NullActorResolver;
use Middag\Framework\Logging\NullOriginResolver;
use Middag\Framework\Tests\Http\ArgumentResolver\Fixture\PayloadDto;
use Middag\Framework\Tests\Http\ArgumentResolver\Fixture\ProbeController;
use Middag\Framework\Tests\Http\ArgumentResolver\Fixture\SerializedNameDto;
use Middag\Framework\Tests\Http\ArgumentResolver\Support\ResolverHarness;
use Middag\Framework\Translation\MessageWithDefault;
use Middag\Framework\Translation\Resolver\ViolationKeyMap;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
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
use Symfony\Component\Serializer\Attribute\SerializedName;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Component\Validator\Validation;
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
        self::assertNull($converted->getPrevious(), 'the raw Symfony chain is not carried');
        self::assertSame(422, $converted->getStatusCode());
        self::assertSame(['price', 'full_name'], array_keys($converted->errors()));
        self::assertInstanceOf(MessageWithDefault::class, $converted->errors()['price']);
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

    /**
     * A comparison against another property names that field by its wire name,
     * in the message and in `compared_value_path`, as the field key does.
     */
    #[Test]
    public function aComparisonNamesTheOtherFieldByItsWireName(): void
    {
        $dto = new class {
            #[SerializedName('confirm_again')]
            public string $passwordConfirmation = 'a';

            public string $repeatedPassword = 'a';

            #[Assert\EqualTo(propertyPath: 'passwordConfirmation')]
            #[Assert\IdenticalTo(propertyPath: 'repeatedPassword')]
            public string $newPassword = 'b';
        };
        $violations = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator()->validate($dto);
        $converted = $this->dispatch(HttpException::fromStatusCode(422, 'Unprocessable', new ValidationFailedException($dto, $violations)))->getThrowable();

        self::assertInstanceOf(MiddagValidationException::class, $converted);
        $messages = $converted->errors()['new_password'];
        self::assertIsArray($messages);
        self::assertSame('confirm_again', $messages[0]->params['compared_value_path']);
        self::assertStringContainsString('confirm_again', (string) $messages[0]->defaultMessage);
        self::assertStringNotContainsString('passwordConfirmation', (string) $messages[0]->defaultMessage);
        self::assertSame('repeated_password', $messages[1]->params['compared_value_path']);
        self::assertStringContainsString('repeated_password', (string) $messages[1]->defaultMessage);
    }

    #[Test]
    public function aRangeLimitFromAnotherFieldNamesItByItsWireName(): void
    {
        $dto = new class {
            #[SerializedName('lower_bound')]
            public int $minimumValue = 10;

            #[SerializedName('upper_bound')]
            public int $maximumValue = 20;

            #[Assert\Range(minPropertyPath: 'minimumValue')]
            public int $belowMin = 5;

            #[Assert\Range(maxPropertyPath: 'maximumValue')]
            public int $aboveMax = 50;
        };
        $violations = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator()->validate($dto);
        $converted = $this->dispatch(HttpException::fromStatusCode(422, 'Unprocessable', new ValidationFailedException($dto, $violations)))->getThrowable();

        self::assertInstanceOf(MiddagValidationException::class, $converted);
        $below = $converted->errors()['below_min'];
        self::assertInstanceOf(MessageWithDefault::class, $below);
        self::assertSame('lower_bound', $below->params['min_limit_path']);
        self::assertStringContainsString('lower_bound', (string) $below->defaultMessage);
        self::assertStringNotContainsString('minimumValue', (string) $below->defaultMessage);

        $above = $converted->errors()['above_max'];
        self::assertInstanceOf(MessageWithDefault::class, $above);
        self::assertSame('upper_bound', $above->params['max_limit_path']);
        self::assertStringContainsString('upper_bound', (string) $above->defaultMessage);
        self::assertStringNotContainsString('maximumValue', (string) $above->defaultMessage);
    }

    /**
     * The exception the listener hands on carries no Symfony exception whose
     * message Symfony built from the raw params: the default file logger
     * prints the previous chain, and the posted password would land on disk.
     */
    #[Test]
    #[DataProvider('validationStatuses')]
    public function thePostedValueNeverReachesTheLogFile(int $status): void
    {
        $dto = new class {
            public string $password = 'Tr0ub4dor-SECRET';

            #[Assert\EqualTo(propertyPath: 'password')]
            public string $passwordConfirmation = 'other';
        };
        $violations = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator()->validate($dto);
        $failed = new ValidationFailedException($dto, $violations);
        // Symfony's resolver builds the HTTP message from the raw violation messages.
        $original = HttpException::fromStatusCode($status, $failed->getMessage(), $failed);
        self::assertStringContainsString('Tr0ub4dor-SECRET', (string) $original->getPrevious()?->getMessage(), 'the probe needs a raw Symfony message');

        $converted = $this->dispatch($original)->getThrowable();
        self::assertNull($converted->getPrevious());
        self::assertStringNotContainsString('Tr0ub4dor-SECRET', $converted->getMessage());

        $dir = sys_get_temp_dir() . '/middag-log-' . bin2hex(random_bytes(4));
        (new LoggerFactory($dir, new NullActorResolver(), new NullOriginResolver()))
            ->forChannel()
            ->error('request failed', ['exception' => $converted]);

        $written = '';

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $file) {
            $written .= (string) file_get_contents((string) $file);
        }

        self::assertStringContainsString('request failed', $written, 'the log line was written');
        self::assertStringNotContainsString('Tr0ub4dor-SECRET', $written);
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function validationStatuses(): iterable
    {
        yield '422' => [422];

        yield '400 (validationFailedStatusCode)' => [400];

        yield '404 from MapQueryString' => [404];
    }

    #[Test]
    public function aValidationFailureWithAnotherStatusKeepsTheStatusAndHeadersWithoutThePreviousChain(): void
    {
        $failed = new ValidationFailedException(new PayloadDto(1, 'a'), new ConstraintViolationList([$this->violation('The value "hunter2" is not valid.', 'title')]));
        $original = HttpException::fromStatusCode(400, 'The value "hunter2" is not valid.', $failed, ['X-Probe' => '1'], 7);

        $converted = $this->dispatch($original)->getThrowable();

        self::assertInstanceOf(HttpException::class, $converted);
        self::assertNotInstanceOf(MiddagValidationException::class, $converted);
        self::assertSame(400, $converted->getStatusCode());
        self::assertSame(['X-Probe' => '1'], $converted->getHeaders());
        self::assertSame(7, $converted->getCode());
        self::assertNull($converted->getPrevious());
        self::assertSame('Bad Request', $converted->getMessage());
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
        $harness->dispatcher->addSubscriber(new ValidationFailedListener(new ValidationErrorBag(new ViolationKeyMap())));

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
        self::assertNull($seen->getPrevious());
    }

    /**
     * @param array<string, string> $expected
     */
    #[Test]
    #[DataProvider('strictBodies')]
    public function aFieldThatTheObjectDoesNotHaveIsAnErrorUnderItsName(string $body, array $expected): void
    {
        $harness = ResolverHarness::build(static function (ContainerBuilder $container): void {
            $container->register(ProbeController::class, ProbeController::class)->addTag('controller.service_arguments');
        });
        $harness->dispatcher->addSubscriber(new ValidationFailedListener(new ValidationErrorBag(new ViolationKeyMap()), $harness->container->get('validator')));
        $seen = null;
        $harness->dispatcher->addListener(KernelEvents::EXCEPTION, static function (ExceptionEvent $event) use (&$seen): void {
            $seen = $event->getThrowable();
            $event->setResponse(new Response('refused', 422));
        });

        $request = Request::create('/', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], $body);
        $response = $harness->handle($request, ProbeController::class . '::payloadStrict', [], true);

        if ($expected === []) {
            self::assertNull($seen);
            self::assertSame(200, $response->getStatusCode());

            return;
        }

        self::assertInstanceOf(MiddagValidationException::class, $seen);
        $keys = array_map(static fn (mixed $error): string => $error instanceof MessageWithDefault ? $error->key : 'many', $seen->errors());
        ksort($keys);
        ksort($expected);
        self::assertSame($expected, $keys);
    }

    /**
     * @return iterable<string, array{string, array<string, string>}>
     */
    public static function strictBodies(): iterable
    {
        yield 'only what it has' => ['{"full_name":"Ana","address":{"city":"X"}}', []];

        yield 'one more' => ['{"full_name":"Ana","is_admin":true}', ['is_admin' => 'validation.unknown_field']];

        yield 'one more inside' => ['{"full_name":"Ana","address":{"city":"X","planet":"Y"}}', ['address.planet' => 'validation.unknown_field']];

        yield 'one more inside a list' => ['{"full_name":"Ana","past":[{"city":"X"},{"city":"Y","planet":"Z"}]}', ['past.1.planet' => 'validation.unknown_field']];

        yield 'everything that is wrong, at once' => [
            '{"full_name":"","age":"x","is_admin":true,"address":{"city":3,"planet":"Y"}}',
            ['address.city' => 'validation.invalid_type', 'address.planet' => 'validation.unknown_field', 'age' => 'validation.invalid_type', 'full_name' => 'validation.not_blank', 'is_admin' => 'validation.unknown_field'],
        ];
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

        (new ValidationFailedListener(new ValidationErrorBag(new ViolationKeyMap())))->onKernelException($event);

        return $event;
    }

    private function violation(string $message, string $path): ConstraintViolation
    {
        return new ConstraintViolation($message, $message, [], null, $path, null);
    }
}
