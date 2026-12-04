<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Contract;

use Middag\Framework\Exception\MiddagValidationException;
use Middag\Framework\Http\ArgumentResolver\FormRequestValueResolver;
use Symfony\Component\HttpFoundation\Request;

/**
 * Contract for self-validating request objects.
 *
 * Implementers run their validation in `validate()` and throw
 * `MiddagValidationException` when the incoming request is invalid.
 * `FormRequestValueResolver` invokes `validate()` at resolution time — before the
 * controller action runs — so the action only ever sees a valid request.
 *
 * The canonical implementation is {@see AbstractFormRequest}, which adds
 * declarative `rules()` and exposes `validated()` for the passing data;
 * `validated()` is not part of this contract.
 *
 * @api
 *
 * @see AbstractFormRequest
 * @see FormRequestValueResolver
 */
interface FormRequestInterface
{
    /**
     * Binds the dispatched request. The value resolver calls it on the form
     * request service before `validate()`; a form request has no constructor
     * argument for the request, so the service is built by the container.
     */
    public function initialize(Request $request): void;

    /**
     * Validate the incoming request, throwing on failure.
     *
     * @throws MiddagValidationException when validation fails
     */
    public function validate(): void;
}
