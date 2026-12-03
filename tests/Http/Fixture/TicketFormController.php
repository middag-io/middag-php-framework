<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Fixture;

use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * Controller fixture that reports what the resolved form validated.
 *
 * @internal
 */
final class TicketFormController
{
    public function store(TicketForm $form): JsonResponse
    {
        return new JsonResponse([
            'valid' => $form->isSubmittedAndValid(),
            'errors' => array_keys($form->errors()),
            'validated' => $form->validated(),
        ]);
    }
}
