<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

$form = 'src/Form';

return [
    'a hidden field is asked for' => [
        ["{$form}/FormValidator.php", 'if (isset($hidden[$def->name])) {', 'if (false) {'],
    ],
    'the value of a hidden field arrives' => [
        ["{$form}/AbstractForm.php", 'array_flip((new FieldVisibility())->hidden($schema, $this->received)),', '[],'],
    ],
    'an option is not checked again' => [
        ["{$form}/FormValidator.php", 'if (!ChoiceDeclaration::isChoice($def->type)) {', 'if (true) {'],
    ],
    'nothing counts as zero in a comparison' => [
        ["{$form}/ConditionEvaluator.php", '$left = $this->number($actual);', '$left = $this->number($actual) ?? 0;'],
    ],
    'a box that nobody ticked is not said' => [
        ["{$form}/Input/InputNormalizer.php", 'if ($definition->type === FieldType::Checkbox || $definition->type === FieldType::Switch) {', 'if (isset($input[$name]) && $definition->type === FieldType::Checkbox) {'],
    ],
    'an unknown field is never refused' => [
        ["{$form}/AbstractForm.php", 'if ($this->refusesUnknownFields()) {', 'if (false) {'],
    ],
    'an emoji is more than one character' => [
        ["{$form}/ConditionEvaluator.php", "preg_match('/(*UTF)' . \$translated", "preg_match('/' . \$translated"],
    ],
    'an operation between sets is read as text' => [
        ["{$form}/Validation/EcmaScriptPattern.php", "if (substr(\$pattern, \$j, 1) === '-') {", 'if (false) {'],
        ["{$form}/Validation/EcmaScriptPattern.php", "if (str_contains('()[]{}/|-', \$char)) {", "if (str_contains('()[]{}/|', \$char)) {"],
        ["{$form}/Validation/EcmaScriptPattern.php", 'substr($pattern, $j + 1, 1) === $char) {', 'false) {'],
    ],
];
