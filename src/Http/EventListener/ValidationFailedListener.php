<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\EventListener;

use Middag\Framework\Exception\MiddagValidationException;
use Middag\Framework\Http\Serializer\SerializerFactory;
use Middag\Framework\Http\Validation\ValidationErrorBag;
use Middag\Framework\Translation\MessageWithDefault;
use ReflectionClass;
use ReflectionProperty;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Serializer\NameConverter\CamelCaseToSnakeCaseNameConverter;
use Symfony\Component\Serializer\NameConverter\MetadataAwareNameConverter;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintViolationInterface;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Turns the 422 that `#[MapRequestPayload]`, `#[MapQueryString]` and
 * `#[MapUploadedFile]` raise into a {@see MiddagValidationException}, so a
 * mapped DTO fails the way every other validation failure does.
 *
 * It listens on `kernel.exception` above the error and rendering listeners
 * and right after the one that unwraps a wrapped exception. Only an
 * `HttpExceptionInterface` with status 422 whose previous exception is a
 * `ValidationFailedException` is converted. The same failure with another
 * status (a 404 from `#[MapQueryString]`, a 400 from
 * `validationFailedStatusCode`) keeps its status, headers and code, but is
 * replaced by an `HttpException` with the status text as message and no
 * previous, so the posted value never reaches a logger. Any other throwable
 * passes through untouched.
 *
 * Field names follow the wire: for an object value they come from the
 * request serializer's name converter (a `#[SerializedName]` wins, then
 * snake_case); when the value is not an object (the serializer failed before
 * it built one) the violation path is kept as it is.
 *
 * @internal
 */
final readonly class ValidationFailedListener implements EventSubscriberInterface
{
    /** The listener priority on `kernel.exception`. */
    public const int PRIORITY = 62;

    private MetadataAwareNameConverter $nameConverter;

    /**
     * Container-only: the bag is `@internal`, built by the container with
     * its key map. Get the listener from the container that
     * `HttpKernelFactory::register()` builds.
     */
    public function __construct(
        private ValidationErrorBag $errorBag,
        private ?ValidatorInterface $validator = null,
    ) {
        $this->nameConverter = SerializerFactory::nameConverter(new CamelCaseToSnakeCaseNameConverter());
    }

    /**
     * @return array<string, array{string, int}>
     */
    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::EXCEPTION => ['onKernelException', self::PRIORITY]];
    }

    public function onKernelException(ExceptionEvent $event): void
    {
        $throwable = $event->getThrowable();

        if (!$throwable instanceof HttpExceptionInterface || !$throwable->getPrevious() instanceof ValidationFailedException) {
            return;
        }

        $failed = $throwable->getPrevious();
        $status = $throwable->getStatusCode();

        if ($status !== 422) {
            // Another status (`validationFailedStatusCode: 400`, the 404 of
            // `#[MapQueryString]`) keeps its answer, but Symfony built its
            // message and the previous one from the raw params: both go, so
            // the posted value never reaches a logger.
            $event->setThrowable(new HttpException(
                $status,
                Response::$statusTexts[$status] ?? 'Validation failed',
                null,
                $throwable->getHeaders(),
                $throwable->getCode(),
            ));

            return;
        }

        // No previous: Symfony built the messages of the HTTP exception and of
        // ValidationFailedException from the raw params, so the posted value
        // would reach any logger that prints the previous chain (the default
        // file logger does). The errors above are the masked ones.
        $event->setThrowable(new MiddagValidationException('Validation failed', $this->errors($failed)));
    }

    /**
     * @return array<string, list<MessageWithDefault>|MessageWithDefault>
     */
    private function errors(ValidationFailedException $failed): array
    {
        $value = $failed->getValue();

        $class = is_object($value) ? $value::class : null;

        /** @var array<string, list<MessageWithDefault>|MessageWithDefault> $errors */
        $errors = [];

        foreach ($this->violations($failed, $class) as $violation) {
            $path = $violation->getPropertyPath();
            $field = $class === null
                ? ($path === '' ? '_' : $path)
                : $this->errorBag->fieldName($path, $this->nameConverter, $class);

            $wireName = $class === null ? null : fn (string $other): string => $this->errorBag->siblingFieldName($path, $other, $this->nameConverter, $class);

            $this->errorBag->add($errors, $field, $this->errorBag->messageFor($violation, $wireName));
        }

        return $errors;
    }

    /**
     * The violations to report. Symfony's payload resolver skips validation
     * once a field failed to denormalize, so a client would fix the type errors
     * and only then learn about the constraint errors. When the partially built
     * object is at hand it is validated here too, and the merged list follows
     * the declaration order of the class's properties.
     *
     * @param null|class-string $class
     *
     * @return list<ConstraintViolationInterface>
     */
    private function violations(ValidationFailedException $failed, ?string $class): array
    {
        $violations = iterator_to_array($failed->getViolations(), false);
        $value = $failed->getValue();

        if (null === $class || !$this->validator instanceof ValidatorInterface || !is_object($value)) {
            return $violations;
        }

        $denormalization = array_filter(
            $violations,
            static fn (ConstraintViolationInterface $violation): bool => !$violation->getConstraint() instanceof Constraint && null === $violation->getCode(),
        );

        if ([] === $denormalization) {
            return $violations;
        }

        $reported = array_map(static fn (ConstraintViolationInterface $violation): string => $violation->getPropertyPath(), $violations);

        foreach ($this->validator->validate($value) as $violation) {
            if (!in_array($violation->getPropertyPath(), $reported, true)) {
                $violations[] = $violation;
            }
        }

        $order = array_flip(array_map(static fn (ReflectionProperty $property): string => $property->getName(), (new ReflectionClass($class))->getProperties()));

        // A stable sort: violations of the same property keep their order.
        $indexed = [];

        foreach ($violations as $position => $violation) {
            $indexed[] = [$position, $violation];
        }

        usort($indexed, static function (array $a, array $b) use ($order): int {
            $rank = static fn (ConstraintViolationInterface $violation): int => $order[strtok($violation->getPropertyPath(), '.[')] ?? PHP_INT_MAX;

            return [$rank($a[1]), $a[0]] <=> [$rank($b[1]), $b[0]];
        });

        return array_map(static fn (array $pair): ConstraintViolationInterface => $pair[1], $indexed);
    }
}
