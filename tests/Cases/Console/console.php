<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

// The console of the application of the cases, in a process of its own:
// php console.php <folder of the application> <command> [arguments]
//
// CASE_ANSWER is what a person types in a terminal, with the end of the line. Without it there is nobody.

use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Runtime\NoAuthenticator;
use Middag\Framework\Runtime\StandaloneApp;
use Symfony\Component\Console\Input\ArgvInput;

require __DIR__ . '/../autoload.php';

$folder = $argv[1];
$input = new ArgvInput(['console', ...array_slice($argv, 2)]);
$answer = getenv('CASE_ANSWER');

if ($answer !== false) {
    $stream = fopen('php://memory', 'r+');
    fwrite($stream, $answer);
    rewind($stream);
    $input->setStream($stream);
}

StandaloneApp::create(
    projectDir: $folder,
    authenticator: NoAuthenticator::None,
    debug: false,
    accessDefault: AccessDefault::Public,
    environment: 'prod',
    trustedHosts: ['^localhost$'],
)->console()->run($input);
