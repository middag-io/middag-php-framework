<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

$source = 'src';

return [
    'the errors of the rules are left out when a type is wrong' => [
        ["{$source}/Http/EventListener/ValidationFailedListener.php", 'if ([] === $denormalization) {', 'if (true) {'],
    ],
    'the message of an error has the value received' => [
        ["{$source}/Http/Validation/ValidationErrorBag.php", '$default = ViolationPrivacy::message($violation, $params, $masks, $this->translator);', '$default = json_encode($violation->getInvalidValue());'],
    ],
    'a text with letters after the number is a number' => [
        ["{$source}/Form/Input/InputNormalizer.php", 'FieldType::Int, FieldType::Duration => $this->toInt($value) ?? $value,', 'FieldType::Int, FieldType::Duration => (int) $value,'],
    ],
    'a password loses its spaces' => [
        ["{$source}/Form/Input/InputNormalizer.php", '$definition->type !== FieldType::Password', 'true'],
    ],
    'a text has no limit when nobody wrote one' => [
        ["{$source}/Form/FormValidator.php", 'if ($overLimit !== []) {', 'if (false) {'],
    ],
];
