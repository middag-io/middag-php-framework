<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Fixtures\App\ErrorReports;

use Middag\Framework\Kernel\Module\AbstractModule;
use Middag\Framework\Observability\Contract\ErrorReporterInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * @internal
 */
final class ReportingModule extends AbstractModule
{
    protected const MODULE_IDNUMBER = 'error_reports';

    public function build(ContainerBuilder $container): void
    {
        $container->register(ErrorReporterInterface::class, RecordingReporter::class);
    }
}
