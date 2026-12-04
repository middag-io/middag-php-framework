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
use Middag\Framework\Http\Request\ValidationErrorBag;
use Middag\Framework\Http\Serializer\SerializerFactory;
use Middag\Framework\Translation\TranslatableMessage;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Serializer\NameConverter\CamelCaseToSnakeCaseNameConverter;
use Symfony\Component\Serializer\NameConverter\MetadataAwareNameConverter;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * Turns the 422 that `#[MapRequestPayload]`, `#[MapQueryString]` and
 * `#[MapUploadedFile]` raise into a {@see MiddagValidationException}, so a
 * mapped DTO fails the way every other validation failure does.
 *
 * It listens on `kernel.exception` above the error and rendering listeners
 * and right after the one that unwraps a wrapped exception. Only an
 * `HttpExceptionInterface` with status 422 whose previous exception is a
 * `ValidationFailedException` is converted; any other status (a 404 from
 * `#[MapQueryString]`, a 400, a 415) and any other throwable pass through
 * untouched.
 *
 * Field names follow the wire: for an object value they come from the
 * request serializer's name converter (a `#[SerializedName]` wins, then
 * snake_case); when the value is not an object (the serializer failed before
 * it built one) the violation path is kept as it is.
 *
 * @api
 */
final readonly class ValidationFailedListener implements EventSubscriberInterface
{
    /** The listener priority on `kernel.exception`. */
    public const int PRIORITY = 62;

    private MetadataAwareNameConverter $nameConverter;

    public function __construct(
        private ValidationErrorBag $errorBag = new ValidationErrorBag(),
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

        if (!$throwable instanceof HttpExceptionInterface || $throwable->getStatusCode() !== 422) {
            return;
        }

        $failed = $throwable->getPrevious();

        if (!$failed instanceof ValidationFailedException) {
            return;
        }

        $event->setThrowable(new MiddagValidationException('Validation failed', $this->errors($failed), $throwable));
    }

    /**
     * @return array<string, list<TranslatableMessage>|TranslatableMessage>
     */
    private function errors(ValidationFailedException $failed): array
    {
        $value = $failed->getValue();

        $class = is_object($value) ? $value::class : null;

        /** @var array<string, list<TranslatableMessage>|TranslatableMessage> $errors */
        $errors = [];

        foreach ($failed->getViolations() as $violation) {
            $path = $violation->getPropertyPath();
            $field = $class === null
                ? ($path === '' ? '_' : $path)
                : $this->errorBag->fieldName($path, $this->nameConverter, $class);

            $this->errorBag->add($errors, $field, $this->errorBag->messageFor($violation));
        }

        return $errors;
    }
}
