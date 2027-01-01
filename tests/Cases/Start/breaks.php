<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

$library = 'src';
$application = "{$library}/Runtime/StandaloneApp.php";

return [
    'the start of another version is used' => [
        [$application, "LogTrace::VERSION_PARAMETER => str_replace('%', '%%', \$version ?? LogTrace::UNKNOWN),", 'LogTrace::VERSION_PARAMETER => LogTrace::UNKNOWN,'],
    ],
    'only the first error is told' => [
        ["{$library}/Kernel/StartErrors.php", 'throw \count($errors) === 1 ? $errors[0] :', 'throw true ? $errors[0] :'],
    ],
    'what one request kept stays' => [
        ["{$library}/Kernel/EventListener/HttpResetServicesListener.php", '$this->servicesResetter?->reset();', ''],
    ],
    'an environment that nobody knows is production' => [
        [$application, ': throw new InvalidArgumentException(sprintf(\'The "environment" option "%s" is not dev, test, prod or one of their aliases.\', $environment));', ": 'prod';"],
    ],
    'what serves to develop is left out in every environment' => [
        'by' => ['a22'],
        ["{$library}/Kernel/ServiceDiscovery.php", 'new PhpFileLoader($container, new FileLocator($projectRoot), Environment::getEnvironment());', "new PhpFileLoader(\$container, new FileLocator(\$projectRoot), 'prod');"],
    ],
    'with a sign-in, a route with no mark may be open' => [
        'by' => ['a28'],
        [$application, 'if ($authenticated && AccessDefault::Public === $accessDefault) {', 'if (false) {'],
    ],
    'who says nothing shows the details of an error' => [
        'by' => ['a05'],
        [$application, 'bool $debug = false,', 'bool $debug = true,'],
    ],
    'who says nothing opens every route' => [
        'by' => ['a28'],
        [$application, 'AccessDefault $accessDefault = AccessDefault::RequireLogin,', 'AccessDefault $accessDefault = AccessDefault::Public,'],
    ],
];
