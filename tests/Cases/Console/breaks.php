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
    'with no terminal the default of the question is taken' => [
        [$console, '$input = new UnattendedInput($input);', ''],
    ],
];
