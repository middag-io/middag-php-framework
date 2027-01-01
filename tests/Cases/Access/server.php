<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

// One request to the application of the cases, behind a server that ends the https.
use Composer\Autoload\ClassLoader;
use Middag\Framework\Http\Auth\SessionAuthenticator;
use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Runtime\StandaloneApp;
use Symfony\Component\HttpFoundation\Request;

/** @var ClassLoader $loader */
$loader = require __DIR__ . '/../autoload.php';
$folder = (string) getenv('CASE_FOLDER');
$loader->addPsr4('Middag\Framework\Tests\Cases\Access\App\src\\', "{$folder}/src");

StandaloneApp::create(
    projectDir: $folder,
    authenticator: SessionAuthenticator::class,
    debug: false,
    accessDefault: AccessDefault::RequireLogin,
    environment: 'prod',
    trustedProxies: ['127.0.0.1'],
    trustedHosts: ['^app\.example\.org$'],
    databaseUrl: (string) getenv('CASE_DATABASE'),
)->run(Request::createFromGlobals());
