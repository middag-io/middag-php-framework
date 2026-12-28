<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Fixtures\App\SentryReports;

use Middag\Framework\Kernel\Module\AbstractModule;
use Middag\Framework\Observability\Contract\ErrorReporterInterface;
use Middag\Framework\Observability\SentryErrorReporter;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * @internal
 */
final class SentryModule extends AbstractModule
{
    protected const MODULE_IDNUMBER = 'sentry_reports';

    public function build(ContainerBuilder $container): void
    {
        $container->register(ErrorReporterInterface::class, SentryErrorReporter::class);
    }
}
