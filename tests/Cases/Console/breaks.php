<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

$console = 'src/Runtime/Internal/StandaloneConsole.php';

return [
    'a wrong call ends as any failure' => [
        [$console, '$event->setExitCode(Command::INVALID);', ''],
    ],
    'a failure while it works is told as a wrong call' => [
        'by' => ['c02'],
        [$console, 'if (0 === $error->getCode() && self::isWrongCall($error)) {', 'if (true) {'],
    ],
    'a person at a terminal is not heard' => [
        'by' => ['c06'],
        [$console, 'if (!$input instanceof UnattendedInput && !self::isAttended($input)) {', 'if (!$input instanceof UnattendedInput) {'],
    ],
    'with no terminal the default of the question is taken' => [
        [$console, '$input = new UnattendedInput($input);', ''],
    ],
    'a command that asked with nobody to answer ends well' => [
        'by' => ['c04'],
        ['src/Runtime/Internal/StandaloneConsole.php', 'return self::NOT_CONFIRMED;', 'return $code;'],
    ],
    'the error of a wrong call tells the whole call' => [
        'by' => ['c11'],
        [$console, 'parent::renderThrowable($this->errors->redact($e), $output);', 'parent::renderThrowable($this->errors->redact($e), $output);' . "\n        \$output->writeln(implode(' ', \$_SERVER['argv']));"],
    ],
];
