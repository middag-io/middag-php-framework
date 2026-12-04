<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Fixture\ControllerDiscovery\src;

use Middag\Framework\Http\Controller\AbstractController;

/**
 * @internal
 */
final class InterfaceController extends AbstractController
{
    public function __invoke(): string
    {
        return 'interface';
    }
}
