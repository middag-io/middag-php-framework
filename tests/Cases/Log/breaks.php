<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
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
    'the id of the first request stays' => [
        'by' => ['l02 application', 'l02 channel'],
        ['src/Observability/RequestId.php', '$this->current = $id;', '$this->current ??= $id;'],
    ],
    'who writes receives the failure of the log' => [
        'by' => ['l24 application', 'l24 channel'],
        ["{$logging}/FailSafeLogger.php", 'self::tellOfLostLine($level, $throwable);', 'throw $throwable;'],
        ["{$logging}/Handler/RotatingStreamHandler.php", "error_log(sprintf('RotatingStreamHandler: %s; dropped log line: %s', \$reason, trim((string) \$record->formatted)));", 'throw new \RuntimeException($reason);'],
        ["{$logging}/LoggerFactory.php", 'FailSafeLogger::tellOfLostLine($record->level->toPsrLogLevel(), $failure)', 'throw $failure'],
    ],
    'the line has no id' => [
        ["{$logging}/LogTrace.php", "['requestId' => \$this->requestId->current()]", "['requestId' => null]"],
    ],
];
