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

use Middag\Framework\Bus\Contract\UserContextResolverInterface;
use Middag\Framework\Bus\Schedule\RecurringCommandCatalog;
use Middag\Framework\Filesystem\Contract\FilesystemInterface;
use Middag\Framework\Http\Attribute\Auth;
use Middag\Framework\Kernel\Contract\ConfigResolverInterface;
use Middag\Framework\Kernel\Contract\MaintenanceGateInterface;
use Middag\Framework\Logging\Contract\ActorResolverInterface;
use Middag\Framework\Logging\Contract\OriginResolverInterface;
use Middag\Framework\Logging\Contract\SecretRedactorInterface;
use Middag\Framework\Observability\Contract\ErrorReporterInterface;
use Middag\Framework\Security\Contract\SignatureVerifierInterface;
use Symfony\Component\Cache\Adapter\AdapterInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\PasswordHasher\PasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Reports the class the composition binds to each class A and class C port
 * that has an OSS default. The profile collector is left out: its binding
 * is what turns profiling on.
 *
 * @internal
 */
final class PortDefaultsController
{
    #[Route('/port-defaults', name: 'port_defaults', methods: ['GET'])]
    #[Auth(login: false)]
    public function defaults(
        UserContextResolverInterface $userContext,
        FilesystemInterface $filesystem,
        ConfigResolverInterface $config,
        MaintenanceGateInterface $maintenance,
        AdapterInterface $cache,
        TransportInterface $mailTransport,
        HttpClientInterface $httpClient,
        TranslatorInterface $translator,
        RecurringCommandCatalog $recurring,
        ActorResolverInterface $actor,
        OriginResolverInterface $origin,
        SecretRedactorInterface $redactor,
        ErrorReporterInterface $errorReporter,
        SignatureVerifierInterface $signature,
        PasswordHasherInterface $hasher,
    ): JsonResponse {
        return new JsonResponse(array_map(static fn (object $port): string => $port::class, [
            UserContextResolverInterface::class => $userContext,
            FilesystemInterface::class => $filesystem,
            ConfigResolverInterface::class => $config,
            MaintenanceGateInterface::class => $maintenance,
            AdapterInterface::class => $cache,
            TransportInterface::class => $mailTransport,
            HttpClientInterface::class => $httpClient,
            TranslatorInterface::class => $translator,
            RecurringCommandCatalog::class => $recurring,
            ActorResolverInterface::class => $actor,
            OriginResolverInterface::class => $origin,
            SecretRedactorInterface::class => $redactor,
            ErrorReporterInterface::class => $errorReporter,
            SignatureVerifierInterface::class => $signature,
            PasswordHasherInterface::class => $hasher,
        ]));
    }
}
