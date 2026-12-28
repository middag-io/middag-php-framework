<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Runtime\NoAuthenticator;
use Middag\Framework\Runtime\StandaloneApp;
use Middag\Framework\Tests\Fixtures\App\Module\ReportsModule;
use Symfony\Component\HttpFoundation\Request;

require dirname(__DIR__, 4) . '/vendor/autoload.php';

// The example application: no authenticator, every route public, one module.
StandaloneApp::create(
    projectDir: dirname(__DIR__),
    debug: true,
    authenticator: NoAuthenticator::None,
    accessDefault: AccessDefault::Public,
    environment: 'dev',
    modules: [ReportsModule::class],
)->run(Request::createFromGlobals());
