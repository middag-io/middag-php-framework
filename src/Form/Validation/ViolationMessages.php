<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Form\Validation;

use Middag\Framework\Translation\Resolver\ViolationKeyMap;
use Middag\Ui\Form\FieldMessage;
use Symfony\Component\Validator\Constraints\File;
use Symfony\Component\Validator\ConstraintViolationInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Turns a Symfony constraint violation into the ui {@see FieldMessage}.
 *
 * The message is the violation message as the validator resolved it (already
 * translated when the validator has a translator), next to a short dotted key
 * in the `validators` domain and the placeholder values by name, never with the
 * delimiters Symfony uses: `{{ limit }}` is `limit` and `%count%` is `count`
 * (`FieldMessage::$params` is name-keyed, per the ui contract).
 *
 * @internal
 */
final readonly class ViolationMessages
{
    /** Violation code of a value that is not a multiple of the field step. */
    public const string STEP_ERROR = 'b5a5e0c9-6f6c-4f1a-9a52-2a3c8b4d7a10';

    /** Violation code of a field that the form does not have. */
    public const string UNKNOWN_FIELD_ERROR = '0f1f6c1e-3b0a-4c52-8f0c-6a4f0c9f7d21';

    /**
     * Keys for the codes the form validator raises itself.
     *
     * @var array<string, string>
     */
    private const array CODE_KEYS = [
        File::EMPTY_ERROR => 'validation.file.empty',
        File::TOO_LARGE_ERROR => 'validation.file.too_large',
        File::INVALID_MIME_TYPE_ERROR => 'validation.file.invalid_type',
        File::NOT_READABLE_ERROR => 'validation.file.not_readable',
        self::STEP_ERROR => 'validation.step',
        self::UNKNOWN_FIELD_ERROR => 'validation.unknown_field',
    ];

    /**
     * Placeholders that carry a number. Symfony hands every parameter over as
     * a string; these go on the wire as numbers.
     */
    private const array NUMERIC = ['limit', 'min', 'max', 'step', 'count', 'value_length'];

    /**
     * @param ViolationKeyMap          $keyMap     the key map of the container
     *                                             (a host may bind its own)
     * @param null|TranslatorInterface $translator the translator the validator
     *                                             uses (domain `validators`), so
     *                                             a message re-rendered without
     *                                             its private values keeps the
     *                                             locale
     */
    public function __construct(
        private ViolationKeyMap $keyMap,
        private ?TranslatorInterface $translator = null,
    ) {}

    public function fieldMessage(ConstraintViolationInterface $violation): FieldMessage
    {
        $code = $violation->getCode();
        $key = match (true) {
            $violation->getConstraint() instanceof WholeValuePattern => 'validation.regex',
            $code !== null && isset(self::CODE_KEYS[$code]) => self::CODE_KEYS[$code],
            default => $this->keyMap->keyFor($violation),
        };

        return new FieldMessage($this->message($violation), $key, 'validators', $this->params($violation));
    }

    /**
     * The placeholder values by name: delimiters stripped, plus `count` when
     * the message is pluralized.
     *
     * The private placeholders ({@see ViolationPrivacy}) are never carried, for
     * any field: the posted `value`, an upload's temp `file`, a comparison
     * against another property and a Range limit read from another property
     * would otherwise travel back in a 422 body or a flash message. The message
     * text is already resolved on the server and the ui does not translate, so
     * the client has no use for them.
     *
     * @return array<string, mixed>
     */
    private function params(ConstraintViolationInterface $violation): array
    {
        $params = [];

        foreach (ViolationPrivacy::withoutPrivate(ViolationPrivacy::parameters($violation), $this->masks($violation)) as $name => $value) {
            $name = ViolationPrivacy::name($name);
            $params[$name] = in_array($name, self::NUMERIC, true) ? $this->number($value) : $value;
        }

        $constraint = $violation->getConstraint();

        if ($constraint instanceof WholeValuePattern) {
            $params['pattern'] = $constraint->source;
        }

        if ($violation->getPlural() !== null) {
            $params['count'] = $violation->getPlural();
        }

        return $params;
    }

    /**
     * The message text with the private values taken out of it: rendered from
     * the template with the masked params, so no digit of a real value is hit
     * by accident.
     */
    private function message(ConstraintViolationInterface $violation): string
    {
        $masks = $this->masks($violation);
        $constraint = $violation->getConstraint();

        // The compiled pattern is not the one the author wrote.
        if ($constraint instanceof WholeValuePattern) {
            $masks['pattern'] = $constraint->source;
        }

        return ViolationPrivacy::message($violation, ViolationPrivacy::parameters($violation), $masks, $this->translator);
    }

    /**
     * @return array<string, string>
     */
    private function masks(ConstraintViolationInterface $violation): array
    {
        return ViolationPrivacy::masks(ViolationPrivacy::parameters($violation), ViolationPrivacy::limitSide($violation->getCode()), $violation->getConstraint());
    }

    private function number(mixed $value): mixed
    {
        if (!is_string($value) || !is_numeric($value)) {
            return $value;
        }

        $number = $value + 0;

        return (string) $number === $value ? $number : $value;
    }
}
