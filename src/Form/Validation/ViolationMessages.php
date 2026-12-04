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
use Symfony\Component\Validator\Constraints\AbstractComparison;
use Symfony\Component\Validator\Constraints\File;
use Symfony\Component\Validator\ConstraintViolationInterface;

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

    /**
     * Keys for the codes the form validator raises itself.
     *
     * @var array<string, string>
     */
    private const array CODE_KEYS = [
        File::TOO_LARGE_ERROR => 'validation.file.too_large',
        File::INVALID_MIME_TYPE_ERROR => 'validation.file.invalid_type',
        File::NOT_READABLE_ERROR => 'validation.file.not_readable',
        self::STEP_ERROR => 'validation.step',
    ];

    /**
     * Placeholders that carry a number. Symfony hands every parameter over as
     * a string; these go on the wire as numbers.
     */
    private const array NUMERIC = ['limit', 'min', 'max', 'step', 'count', 'value_length'];

    public function __construct(
        private ViolationKeyMap $keyMap = new ViolationKeyMap(),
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
     * The `value` placeholder (the posted input) is never carried, for any
     * field: a password, a one-time code or a hidden field would otherwise
     * travel back in a 422 body or a flash message. The message text is
     * already resolved on the server and the ui does not translate, so the
     * client has no use for the input. `file` (a server temp path) is never
     * carried either, and neither is `compared_value` of a comparison against
     * another property, which is another posted input (a password
     * confirmation); the comparison against a constant keeps it.
     *
     * @return array<string, mixed>
     */
    private function params(ConstraintViolationInterface $violation): array
    {
        $params = [];

        foreach ($violation->getParameters() as $name => $value) {
            $name = trim((string) $name, '{}% ');

            if (in_array($name, $this->privateNames($violation), true)) {
                continue;
            }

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
     * The message text with the private values taken out of it.
     */
    private function message(ConstraintViolationInterface $violation): string
    {
        $message = (string) $violation->getMessage();

        foreach ($violation->getParameters() as $name => $value) {
            if (in_array(trim((string) $name, '{}% '), $this->privateNames($violation), true) && is_scalar($value) && (string) $value !== '') {
                $message = str_replace((string) $value, '…', $message);
            }
        }

        return $message;
    }

    /**
     * Placeholder names that never leave the server.
     *
     * @return list<string>
     */
    private function privateNames(ConstraintViolationInterface $violation): array
    {
        $names = ['value', 'file'];
        $constraint = $violation->getConstraint();

        if ($constraint instanceof AbstractComparison && $constraint->propertyPath !== null) {
            $names[] = 'compared_value';
            $names[] = 'compared_value_type';
        }

        return $names;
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
