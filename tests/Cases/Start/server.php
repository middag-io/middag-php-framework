<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

// One request to the application of a case, with the options that the case says.
use Composer\Autoload\ClassLoader;
use Middag\Framework\Runtime\StandaloneApp;
use Middag\Framework\Tests\Cases\Start\StartAdapter;
use Symfony\Component\HttpFoundation\Request;

// Production answers over https only.
$_SERVER['HTTPS'] = 'on';

/** @var ClassLoader $loader */
$loader = require __DIR__ . '/../autoload.php';
$folder = (string) getenv('CASE_FOLDER');
$composer = json_decode((string) file_get_contents("{$folder}/composer.json"), true, 512, JSON_THROW_ON_ERROR);
$loader->addPsr4((string) array_key_first($composer['autoload']['psr-4']), "{$folder}/src");

StandaloneApp::create(...StartAdapter::options(json_decode((string) getenv('CASE_STEP'), true, 512, JSON_THROW_ON_ERROR), $folder))->run(Request::createFromGlobals());
