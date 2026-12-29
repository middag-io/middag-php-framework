<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

$logging = 'src/Logging';

return [
    'a name is compared only as it was written' => [
        ["{$logging}/Redactor/DefaultSecretRedactor.php", "return str_replace(['_', '-', ' ', '.'], '', \$key);", 'return $key;'],
    ],
    'the text of a field is not read' => [
        ["{$logging}/Redactor/ThrowableTextRedactor.php", '$context[$key] = $this->text->redact($value);', '$context[$key] = $value;'],
    ],
    // Three barriers, one after the other.
    'an object that breaks when it is read is not replaced' => [
        ["{$logging}/Redactor/ThrowableTextRedactor.php", 'return UnreadableValue::MARKER;', 'return $value;'],
        ["{$logging}/Formatter/MiddagLineFormatter.php", 'UnreadableValue::replaceIn($record->context)', '$record->context'],
        ["{$logging}/RedactingLogger.php", 'UnreadableValue::replaceIn($context)', '$context'],
    ],
    'the patterns of the product are ignored' => [
        ["{$logging}/Redactor/DefaultSecretRedactor.php", 'return $this->additionalPatterns;', 'return [];'],
    ],
    'the line has no id' => [
        ["{$logging}/LogTrace.php", "['requestId' => \$this->requestId->current()]", "['requestId' => null]"],
    ],
];
