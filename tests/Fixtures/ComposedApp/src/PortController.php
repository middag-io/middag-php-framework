<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Fixtures\ComposedApp\src;

use Middag\Framework\Filesystem\Contract\FilesystemInterface;
use Middag\Framework\Http\Attribute\Auth;
use Middag\Framework\Kernel\Contract\ConfigResolverInterface;
use Middag\Framework\Kernel\Contract\HookManagerInterface;
use Middag\Framework\Kernel\Contract\MaintenanceGateInterface;
use Middag\Framework\Security\Contract\SignatureVerifierInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Reports the class the composition binds to each port with a default.
 *
 * @internal
 */
final class PortController
{
    #[Route('/ports', name: 'ports', methods: ['GET'])]
    #[Auth(login: false)]
    public function ports(
        ConfigResolverInterface $config,
        MaintenanceGateInterface $maintenance,
        FilesystemInterface $filesystem,
        SignatureVerifierInterface $signature,
        HookManagerInterface $hooks,
    ): JsonResponse {
        $filesystem->write('probe.txt', 'stored');

        return new JsonResponse([
            ConfigResolverInterface::class => $config::class,
            MaintenanceGateInterface::class => $maintenance::class,
            FilesystemInterface::class => $filesystem::class,
            SignatureVerifierInterface::class => $signature::class,
            HookManagerInterface::class => $hooks::class,
            'stored' => $filesystem->read('probe.txt'),
        ]);
    }
}
