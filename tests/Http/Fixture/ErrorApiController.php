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

use Middag\Framework\Http\Controller\AbstractApiController;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * Answers with the API error helpers, to see their envelope through the kernel.
 *
 * @internal
 */
final class ErrorApiController extends AbstractApiController
{
    public function serverError(): JsonResponse
    {
        return $this->errorResponse('Import failed', 500, ['step' => 'parse']);
    }

    public function clientError(): JsonResponse
    {
        return $this->errorResponse('Bad input', 400, ['step' => 'parse']);
    }

    public function missing(): JsonResponse
    {
        return $this->notFound('Ticket 9 not found');
    }
}
