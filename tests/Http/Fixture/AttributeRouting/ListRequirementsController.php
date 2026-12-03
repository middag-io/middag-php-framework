<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Fixture\AttributeRouting;

use Symfony\Component\Routing\Attribute\Route;

/**
 * A requirement without a placeholder key, which Symfony refuses.
 *
 * @internal
 */
final class ListRequirementsController
{
    #[Route('/bad/{id}', name: 'bad', requirements: ['\d+'])]
    public function bad(): void {}
}
