<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Request;

use LogicException;
use Middag\Framework\Exception\MiddagValidationException;
use Middag\Framework\Http\Contract\FormRequestInterface;
use Middag\Framework\Http\Validation\ValidationErrorBag;
use Symfony\Component\HttpFoundation\Exception\JsonException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Base form request validated with the Symfony Validator, shaped after
 * Laravel's `Illuminate\Foundation\Http\FormRequest` (FW-019, FW-003).
 *
 * Subclasses declare `rules()` returning a map of field => Symfony constraint(s).
 * `FormRequestValueResolver` fetches the subclass service, calls `initialize()` with
 * the dispatched request and then `validate()` before the controller action runs; failure throws `MiddagValidationException`
 * (HTTP 422) carrying a `field => message(s)` error map.
 *
 * Input ({@see self::input()}) is the query string and the body merged with the
 * body winning, then normalized like Laravel's global middleware does, but for
 * this input only: `Illuminate\Foundation\Http\Middleware\TrimStrings` (the
 * keys `password`, `current_password` and `password_confirmation` are never
 * trimmed; a subclass extends the list with `$trimExcept`) and then
 * `Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull`, on nested
 * arrays too. The URL query is part of the input, as in Laravel: declare every
 * field the action reads, because only declared fields reach `validated()`.
 *
 * Input is validated as an `Assert\Collection`: each declared field must be
 * present unless wrapped in `Assert\Optional`, and extra input keys are ignored.
 *
 * Differences from Laravel, all deliberate:
 *
 * 1. Rules are Symfony constraints, not Laravel rule strings.
 * 2. Authorization is `#[Auth]` on the action (FW-020); there is no `authorize()`.
 * 3. A failure is the 422 body or the Inertia flash and a 303 back; there are no
 *    `$redirect`, `$redirectRoute` or `$errorBag` properties and no redirect-back
 *    configuration (the error bag comes from `X-Inertia-Error-Bag`).
 * 4. Uploaded files are not part of the input or of the validated data; use
 *    `#[MapUploadedFile]` or `$request->files`.
 *
 * Scalar types are not coerced: a urlencoded or multipart body carries only
 * strings, so `Type('integer')` fails on a posted `age=30`. Use a rule that
 * accepts both the form string and the typed JSON value, such as
 * `Type('numeric')`; a JSON body keeps its types.
 *
 * ```php
 * use Symfony\Component\Validator\Constraints as Assert;
 *
 * public function rules(): array
 * {
 *     return [
 *         'title' => [new Assert\NotBlank(), new Assert\Length(max: 255)],
 *         'email' => new Assert\Email(),
 *         'age'   => new Assert\Optional([new Assert\Type('numeric'), new Assert\Positive()]),
 *     ];
 * }
 * ```
 *
 * @api Public override point — subclass to declare per-request validation.
 */
abstract class AbstractFormRequest implements FormRequestInterface
{
    /**
     * Keys that are never trimmed, in addition to Laravel's default
     * (`password`, `current_password`, `password_confirmation`). A key is matched
     * by its full dotted path (`user.pin`); `*` stands for any characters.
     *
     * @var list<string>
     */
    protected array $trimExcept = [];

    protected ?Request $request = null;

    private ?ValidatorInterface $validator = null;

    /** @var array<string, mixed> */
    private array $validatedData = [];

    public function initialize(Request $request): void
    {
        $this->request = $request;
        $this->validatedData = [];
    }

    /**
     * Define validation constraints for this request.
     *
     * @return array<string, array<Constraint>|Constraint> field => constraint(s)
     */
    abstract public function rules(): array;

    /**
     * Run validation. Throws on failure.
     *
     * @throws MiddagValidationException
     */
    public function validate(): void
    {
        $rules = $this->rules();
        $data = $this->input();

        $violations = $this->validator()->validate($data, new Assert\Collection(
            fields: $rules,
            allowExtraFields: true,
            allowMissingFields: false,
        ));

        if (count($violations) > 0) {
            throw new MiddagValidationException('Validation failed', (new ValidationErrorBag())->fromViolations($violations));
        }

        $this->validatedData = $this->declared($data, $rules);
    }

    /**
     * Get only the validated data: the declared fields present in the input.
     * A field that `rules()` does not declare never comes back, however it was
     * sent (no mass assignment); a field declared with a nested
     * `Assert\Collection` is filtered to the keys of that collection too.
     *
     * @return array<string, mixed>
     */
    public function validated(): array
    {
        return $this->validatedData;
    }

    /**
     * Get the input of the request: the query string and the body merged (the
     * body wins), trimmed, with `''` turned into `null`, nested arrays included.
     * Uploaded files are not input.
     *
     * A malformed JSON body (or one that decodes to a scalar) is Symfony's
     * {@see JsonException}, which the kernel answers with a 400. An empty body
     * falls back to the query string.
     *
     * @return array<string, mixed>
     *
     * @throws JsonException  when the body is not a JSON object or array
     * @throws LogicException when `initialize()` has not run
     */
    public function input(): array
    {
        if (!$this->request instanceof Request) {
            throw new LogicException(sprintf('Form request "%s" has no request: initialize() runs before validate().', static::class));
        }

        return RequestPayload::extract($this->request, [...RequestPayload::DEFAULT_TRIM_EXCEPT, ...$this->trimExcept]);
    }

    /**
     * Use the container's validator (attribute mapping, service constraint
     * validators, the bound translator). `FormRequestValueResolver` calls it
     * before `validate()`; `validate()` refuses to run without it.
     */
    public function useValidator(ValidatorInterface $validator): void
    {
        $this->validator = $validator;
    }

    /**
     * @param array<string, mixed>                                                $data
     * @param array<array-key, mixed>|array<string, array<Constraint>|Constraint> $rules
     *
     * @return array<string, mixed>
     */
    private function declared(array $data, array $rules): array
    {
        $declared = array_intersect_key($data, $rules);

        foreach ($declared as $field => $value) {
            $declared[$field] = $this->declaredValue($value, $rules[$field]);
        }

        return $declared;
    }

    /**
     * A field's value with every undeclared key removed from the collections
     * its constraints declare, looking inside `Optional` and `Required`, each
     * element of `All`, `Sequentially`, compound constraints and
     * `AtLeastOneOf` (the keys of any of its alternatives stay).
     *
     * @param array<Constraint>|Constraint $constraints
     */
    private function declaredValue(mixed $value, array|Constraint $constraints): mixed
    {
        if (!is_array($value)) {
            return $value;
        }

        foreach (is_array($constraints) ? $constraints : [$constraints] as $constraint) {
            $value = $this->declaredByConstraint($value, $constraint);
        }

        return $value;
    }

    /**
     * @param array<array-key, mixed> $value
     *
     * @return array<array-key, mixed>
     */
    private function declaredByConstraint(array $value, Constraint $constraint): array
    {
        if ($constraint instanceof Assert\Collection) {
            return $this->declared($value, $constraint->fields);
        }

        if ($constraint instanceof Assert\All) {
            return array_map(fn (mixed $element): mixed => $this->declaredValue($element, $constraint->constraints), $value);
        }

        if ($constraint instanceof Assert\AtLeastOneOf) {
            $union = [];

            foreach ($constraint->constraints as $alternative) {
                $union += $this->declaredByConstraint($value, $alternative);
            }

            return $constraint->constraints === [] ? $value : $union;
        }

        if ($constraint instanceof Assert\Existence || $constraint instanceof Assert\Sequentially || $constraint instanceof Assert\Compound) {
            $inner = $this->declaredValue($value, $constraint->constraints);

            return is_array($inner) ? $inner : $value;
        }

        return $value;
    }

    private function validator(): ValidatorInterface
    {
        return $this->validator ?? throw new LogicException(sprintf(
            'Form request "%s" has no validator: a form request is validated by the container validator; resolve it through the argument resolver or call useValidator().',
            static::class,
        ));
    }
}
