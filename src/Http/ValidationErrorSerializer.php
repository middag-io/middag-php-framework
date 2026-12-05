<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http;

use Middag\Framework\Exception\MiddagValidationException;
use Middag\Framework\Form\Validation\ViolationPrivacy;
use Middag\Framework\Translation\MessageWithDefault;
use Middag\Framework\Translation\StandaloneTranslator;
use Middag\Framework\Translation\TranslationProbeInterface;
use Middag\Ui\Form\FieldError;
use Middag\Ui\Form\FieldMessage;
use Middag\Ui\Form\FormErrors;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Resolves a {@see MiddagValidationException} error
 * map to its wire form: each {@see MessageWithDefault} becomes a ui
 * {@see FieldMessage} `{message, key, domain, params?}` (the `middag-io/ui`
 * shape, keyed by field; not RFC 9457 problem details nor Symfony's
 * `violations` list), with `message` resolved through the bound
 * translator and falling back to the message's English `defaultMessage`.
 * `params` is omitted when empty. Raw strings pass through unchanged.
 *
 * {@see self::serialize()} gives the array form for the 422 body;
 * {@see self::formErrors()} gives the same messages as a ui `FormErrors` for
 * the session-flashed errors.
 *
 * @internal
 */
final readonly class ValidationErrorSerializer
{
    public function __construct(
        private TranslatorInterface $translator,
        private ?TranslationProbeInterface $probe = null,
    ) {}

    /**
     * The serializer over the standalone translator and its catalogue probe.
     */
    public static function standalone(): self
    {
        $translator = StandaloneTranslator::create();

        return new self($translator, StandaloneTranslator::probe($translator));
    }

    /**
     * @param array<string, list<string|TranslatableInterface>|string|TranslatableInterface> $errors
     *
     * @return array<string, array<string, mixed>|list<array<string, mixed>|string>|string>
     */
    public function serialize(array $errors): array
    {
        $out = [];

        foreach ($errors as $field => $value) {
            $out[$field] = is_array($value)
                ? array_map(fn (string|TranslatableInterface $entry): array|string => $this->entry($entry), $value)
                : $this->entry($value);
        }

        return $out;
    }

    /**
     * Resolve the error map to the ui `FormErrors` value object: each field
     * maps to one message or a list of messages ({@see FieldError}), where a
     * {@see MessageWithDefault} becomes a {@see FieldMessage} and a string
     * stays a string. Used for the errors flashed to the session, which the
     * client reads as `useForm().errors`.
     *
     * @param array<string, list<string|TranslatableInterface>|string|TranslatableInterface> $errors
     */
    public function formErrors(array $errors): FormErrors
    {
        $out = [];

        foreach ($errors as $field => $value) {
            $out[$field] = is_array($value)
                ? array_map($this->fieldMessage(...), $value)
                : $this->fieldMessage($value);
        }

        return new FormErrors($out);
    }

    /**
     * @return array<string, mixed>|string
     */
    private function entry(string|TranslatableInterface $error): array|string
    {
        $message = $this->fieldMessage($error);

        return is_string($message) ? $message : $message->jsonSerialize();
    }

    private function fieldMessage(string|TranslatableInterface $error): FieldMessage|string
    {
        if (is_string($error)) {
            return $error;
        }

        if ($error instanceof MessageWithDefault) {
            return new FieldMessage($this->message($error->key, $error->domain, $error->params, $error->defaultMessage, false), $error->key, $error->domain, $this->wireParams($error->params, $error->key, false));
        }

        if ($error instanceof TranslatableMessage) {
            $domain = $error->getDomain() ?? 'messages';

            return new FieldMessage($this->message($error->getMessage(), $domain, $error->getParameters(), null), $error->getMessage(), $domain, $this->wireParams($error->getParameters(), $error->getMessage()));
        }

        return $error->trans($this->translator);
    }

    /**
     * The params that go on the wire: the private placeholders
     * ({@see ViolationPrivacy}: the posted `value`, an upload's temp `file`,
     * a comparison against another field and a Range limit read from another
     * field) are dropped for every field, under any delimiter form, as the
     * form engine does, because a password, a one-time code, a hidden field or
     * a temp path would leak through a 422 body or a flashed error. A constant
     * (`compared_value` of 18, Range min 1) stays. The message text is
     * resolved above, on the server, with those values masked, and the ui does
     * not translate, so the client needs no input echo.
     *
     * The placeholders private to one constraint (`name` and `extension` of a
     * File, `error` of a Yaml, `syntax_error` of an ExpressionSyntax) depend
     * on the constraint, which the serializer does not see. A
     * {@see MessageWithDefault} comes from the validation error bag, which
     * already masked them with the constraint in hand, so only the
     * constraint-independent masks apply to it and another constraint keeps its
     * own `name`, `extension`, `error` and `syntax_error`. A
     * `TranslatableMessage` has no such history and gets every mask.
     *
     * @param array<string, mixed> $params
     * @param bool                 $constraintMasks false for a message the bag
     *                                              already masked
     *
     * @return array<string, mixed>
     */
    private function wireParams(array $params, ?string $key = null, bool $constraintMasks = true): array
    {
        return ViolationPrivacy::withoutPrivate($params, ViolationPrivacy::masks($params, $this->limitSide($key), null, $constraintMasks));
    }

    /**
     * Which Range bound `limit` carries, read from the short key of the
     * violation (the serializer sees no violation code).
     */
    private function limitSide(?string $key): ?string
    {
        return match (true) {
            $key !== null && str_ends_with($key, 'range.too_high') => 'max',
            $key !== null && str_ends_with($key, 'range.too_low') => 'min',
            default => null,
        };
    }

    /**
     * Resolve through the translator when the probe says the catalogue holds the
     * id; otherwise (or when the translation echoes the id) use the default text.
     *
     * @param array<string, mixed> $params
     */
    private function message(string $id, string $domain, array $params, ?string $default, bool $constraintMasks = true): string
    {
        $fallback = $default ?? $id;
        $probe = $this->probe ?? ($this->translator instanceof TranslationProbeInterface ? $this->translator : null);

        if (!$probe instanceof TranslationProbeInterface || !$probe->has($id, $domain)) {
            return $fallback;
        }

        // A translator that answers has() wrongly echoes the id back from
        // trans(); that is a missing translation too.
        $masks = ViolationPrivacy::masks($params, $this->limitSide($id), null, $constraintMasks);
        $message = $this->translator->trans($id, ViolationPrivacy::masked($params, $masks), $domain);

        return $message === $id ? $fallback : $message;
    }
}
