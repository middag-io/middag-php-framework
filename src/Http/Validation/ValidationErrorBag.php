<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Validation;

use Middag\Framework\Exception\MiddagValidationException;
use Middag\Framework\Form\Validation\ViolationPrivacy;
use Middag\Framework\Http\Request\AbstractFormRequest;
use Middag\Framework\Translation\MessageWithDefault;
use Middag\Framework\Translation\Resolver\ViolationKeyMap;
use ReflectionNamedType;
use ReflectionProperty;
use Symfony\Component\Serializer\NameConverter\MetadataAwareNameConverter;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintViolationInterface;
use Symfony\Component\Validator\ConstraintViolationListInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Builds the field-keyed validation-error map carried by
 * {@see MiddagValidationException}: each entry is a
 * {@see MessageWithDefault} (or a list when a field has several errors).
 *
 * Used by {@see AbstractFormRequest} and the payload validation answer so both produce an
 * identical shape; field names are normalised to the snake_case key the client
 * sent.
 *
 * @internal
 */
final readonly class ValidationErrorBag
{
    /** Templates Symfony gives the violation of a value that could not be denormalized. */
    private const array DENORMALIZATION_TEMPLATES = ['This value should be of type {{ type }}.', 'This value was of an unexpected type.'];

    /**
     * @param null|TranslatorInterface $translator the translator the validator
     *                                             uses (domain `validators`), so
     *                                             a masked message keeps the
     *                                             locale
     */
    public function __construct(
        private ViolationKeyMap $keyMap = new ViolationKeyMap(),
        private ?TranslatorInterface $translator = null,
    ) {}

    /**
     * @return array<string, list<MessageWithDefault>|MessageWithDefault>
     */
    public function fromViolations(ConstraintViolationListInterface $violations): array
    {
        /** @var array<string, list<MessageWithDefault>|MessageWithDefault> $errors */
        $errors = [];

        foreach ($violations as $violation) {
            $this->add($errors, $this->fieldName($violation->getPropertyPath()), $this->messageFor($violation));
        }

        return $errors;
    }

    /**
     * Build the i18n message for one violation: short key + cleaned params + the
     * interpolated English as the default fallback.
     */
    public function messageFor(ConstraintViolationInterface $violation): MessageWithDefault
    {
        // Symfony's payload resolver reports a type mismatch found while
        // denormalizing as a violation with no constraint and no code.
        if (!$violation->getConstraint() instanceof Constraint && null === $violation->getCode()
            && in_array($violation->getMessageTemplate(), self::DENORMALIZATION_TEMPLATES, true)) {
            return $this->denormalizationMessage();
        }

        $params = ViolationPrivacy::parameters($violation);
        $masks = ViolationPrivacy::masks($params, ViolationPrivacy::limitSide($violation->getCode()), $violation->getConstraint());

        // A private value (the input, a temp path, another field's input, a
        // limit read from another field) never reaches the text: the template
        // renders with the masked params, naming the other field instead.
        $default = ViolationPrivacy::message($violation, $params, $masks, $this->translator);

        return new MessageWithDefault(
            $this->keyMap->keyFor($violation),
            'validators',
            $this->cleanParams(ViolationPrivacy::masked($params, $masks)),
            $default,
        );
    }

    /**
     * The fallback message for a denormalization (type-coercion) error, which is
     * not a constraint violation and so has no template of its own.
     */
    public function denormalizationMessage(): MessageWithDefault
    {
        return new MessageWithDefault('validation.invalid_type', 'validators', [], 'This value is not valid.');
    }

    /**
     * Append a message to a field's entry: the first stays scalar, a second
     * promotes the entry to a list.
     *
     * @param array<string, list<MessageWithDefault>|MessageWithDefault> $errors
     */
    public function add(array &$errors, string $field, MessageWithDefault $message): void
    {
        if (!isset($errors[$field])) {
            $errors[$field] = $message;

            return;
        }

        $existing = $errors[$field];
        $errors[$field] = is_array($existing) ? [...$existing, $message] : [$existing, $message];
    }

    /**
     * Map a property path (camelCase, possibly bracketed) to the snake_case wire
     * field name the client sent.
     *
     * The path is read segment by segment, as Symfony's PropertyPath does: a
     * property (`items`, `streetName`) or an index/key in brackets (`[0]`,
     * `[agentId]`). Each name segment becomes snake_case and the segments are
     * joined with dots, so `[tags][0]`, `tags[0]` and `tags.0` all become
     * `tags.0`, and `items[0].streetName` becomes `items.0.street_name`.
     * An empty path (a class-level violation) maps to `_`.
     *
     * With `$nameConverter`, property segments go through it instead (so a
     * `#[SerializedName]` wins), starting at `$class` and following the
     * declared property types for nested objects; bracket keys are kept as
     * sent.
     *
     * @param null|class-string $class
     */
    public function fieldName(?string $path, ?MetadataAwareNameConverter $nameConverter = null, ?string $class = null): string
    {
        $segments = $this->pathSegments((string) $path);

        if ($segments === []) {
            return '_';
        }

        $names = [];

        foreach ($segments as [$segment, $isIndex]) {
            if ($nameConverter instanceof MetadataAwareNameConverter) {
                if ($isIndex) {
                    $names[] = $segment;

                    continue;
                }

                $names[] = $nameConverter->normalize($segment, $class);
                $class = $this->propertyClass($class, $segment);

                continue;
            }

            $names[] = ctype_digit($segment) ? $segment : $this->snakeCase($segment);
        }

        return implode('.', $names);
    }

    /**
     * Split a property path into its segments: each is the segment text and
     * whether it came in brackets (an index or array key).
     *
     * @return list<array{string, bool}>
     */
    private function pathSegments(string $path): array
    {
        preg_match_all('/\[([^\]]*)\]|([^.\[\]]+)/', $path, $matches, PREG_SET_ORDER);

        $segments = [];

        foreach ($matches as $match) {
            $isIndex = !isset($match[2]);
            $segment = $isIndex ? $match[1] : $match[2];

            if ($segment === '') {
                continue;
            }

            $segments[] = [$segment, $isIndex];
        }

        return $segments;
    }

    private function snakeCase(string $name): string
    {
        $snake = preg_replace('/[A-Z]/', '_$0', $name) ?? $name;

        return strtolower(ltrim($snake, '_'));
    }

    /**
     * The class declared for `$property` on `$class`, to convert the next
     * segment of a nested path; null when unknown or not a class.
     *
     * @param null|class-string $class
     *
     * @return null|class-string
     */
    private function propertyClass(?string $class, string $property): ?string
    {
        if ($class === null || !property_exists($class, $property)) {
            return null;
        }

        $type = (new ReflectionProperty($class, $property))->getType();

        if (!$type instanceof ReflectionNamedType || $type->isBuiltin()) {
            return null;
        }

        return $type->getName();
    }

    /**
     * Strip Symfony's `{{ … }}` / `%…%` placeholder delimiters from parameter
     * keys so the wire carries clean names (`{type:'numeric'}`).
     *
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    private function cleanParams(array $params): array
    {
        $clean = [];

        foreach ($params as $name => $value) {
            $clean[trim((string) $name, '{}% ')] = $value;
        }

        return $clean;
    }
}
