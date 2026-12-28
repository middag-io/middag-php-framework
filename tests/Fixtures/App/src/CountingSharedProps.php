<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Fixtures\App\src;

use Middag\Framework\Http\Inertia\SharedPropsProviderInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Counts how many requests asked for the shared props.
 *
 * @internal
 */
final class CountingSharedProps implements SharedPropsProviderInterface
{
    public static int $calls = 0;

    public function provide(Request $request): array
    {
        ++self::$calls;

        return ['tenant' => 'example'];
    }
}
