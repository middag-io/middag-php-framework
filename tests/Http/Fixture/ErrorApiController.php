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

use Middag\Framework\Exception\MiddagAuthenticationException;
use Middag\Framework\Exception\MiddagAuthorizationException;
use Middag\Framework\Exception\MiddagException;
use Middag\Framework\Exception\MiddagValidationException;
use Middag\Framework\Http\Controller\AbstractApiController;
use RuntimeException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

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

    public function unauthenticated(): never
    {
        throw new MiddagAuthenticationException('Sign in');
    }

    public function denied(): never
    {
        throw new MiddagAuthorizationException('Not yours');
    }

    public function invalid(): never
    {
        throw new MiddagValidationException('Check the form', ['title' => ['Required']]);
    }

    public function conflict(): never
    {
        throw new ConflictHttpException('Already taken');
    }

    public function middagServerError(): never
    {
        throw new class('Disk full') extends MiddagException {};
    }

    public function unavailable(): never
    {
        throw new ServiceUnavailableHttpException(null, 'Down');
    }

    public function untyped(): never
    {
        throw new RuntimeException('boom');
    }

    public function helperUnauthorized(): JsonResponse
    {
        return $this->unauthorized();
    }

    public function helperForbidden(): JsonResponse
    {
        return $this->forbidden();
    }

    public function helperUnprocessable(): JsonResponse
    {
        return $this->errorResponse('Bad data', 422);
    }
}
