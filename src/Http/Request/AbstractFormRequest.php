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
use Middag\Framework\Http\Validation\InputLimits;
use Middag\Framework\Http\Validation\ValidationErrorBag;
use Middag\Framework\Translation\Resolver\ViolationKeyMap;
use ReflectionMethod;
use Symfony\Component\HttpFoundation\Exception\JsonException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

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

    private ?TranslatorInterface $translator = null;

    private ?ViolationKeyMap $keyMap = null;

    /** @var array<string, mixed> */
    private array $validatedData = [];

    /** The branches that ran in the validation being narrowed; set only inside {@see self::validate()}. */
    private ?BranchTracker $branches = null;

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

        $tracker = new BranchTracker();

        // Assert\Collection reads each field's constraints as a list; a rule
        // set written with explicit keys is the same set, re-indexed.
        $fields = array_map(
            static fn (array|Constraint $rule): array|Constraint => is_array($rule) ? array_values($rule) : $rule,
            $rules,
        );

        $declared = static fn (array $fields): Assert\Collection => new Assert\Collection(fields: $fields, allowExtraFields: true, allowMissingFields: false);
        $over = InputLimits::over($this->validator(), $data, [$declared($fields)], dropsUndeclared: true);

        // The rules of a field do not read what is over the limit.
        $violations = $this->validator()->validate($data, $tracker->instrument($declared(array_diff_key($fields, InputLimits::under($over) ?? $fields))));
        $violations->addAll($over);

        if (count($violations) > 0) {
            throw new MiddagValidationException('Validation failed', (new ValidationErrorBag($this->keyMap ?? throw new LogicException(sprintf('Form request "%s" has no key map: call useValidator() first.', static::class)), $this->translator))->fromViolations($violations));
        }

        $this->branches = $tracker;

        try {
            $this->validatedData = $this->declared($data, $rules, '');
        } finally {
            $this->branches = null;
        }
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
     * before `validate()`; `validate()` refuses to run without it. The
     * key map is the container's ({@see ViolationKeyMap}, a host may bind its
     * own). The translator, when given, renders an error message whose private
     * values were taken out in the request's locale.
     */
    public function useValidator(ValidatorInterface $validator, ViolationKeyMap $keyMap, ?TranslatorInterface $translator = null): void
    {
        $this->validator = $validator;
        $this->keyMap = $keyMap;
        $this->translator = $translator;
    }

    /**
     * @param array<string, mixed>                                                $data
     * @param array<array-key, mixed>|array<string, array<Constraint>|Constraint> $rules
     *
     * @return array<string, mixed>
     */
    private function declared(array $data, array $rules, string $path): array
    {
        $declared = array_intersect_key($data, $rules);

        foreach ($declared as $field => $value) {
            $declared[$field] = $this->declaredValue($value, $rules[$field], $path . '[' . $field . ']');
        }

        return $declared;
    }

    /**
     * A field's value with every undeclared key removed from the collections
     * its constraints declare. Every Symfony composite is followed: `Optional`
     * and `Required`, each element of `All`, `Sequentially`, compound
     * constraints, the branch of a `When` that ran and the `AtLeastOneOf`
     * alternative that passed. `$path` is the property path the validator gave
     * the value (`[field][0][key]`), under which the branches were recorded.
     *
     * @param array<Constraint>|Constraint $constraints
     */
    private function declaredValue(mixed $value, array|Constraint $constraints, string $path): mixed
    {
        if (!is_array($value)) {
            return $value;
        }

        return $this->narrowedBy($value, is_array($constraints) ? $constraints : [$constraints], $path) ?? $value;
    }

    /**
     * The value narrowed by constraints that apply one after the other, or null
     * when none of them declares a collection or an element rule.
     *
     * @param array<array-key, mixed> $value
     * @param array<Constraint>       $constraints
     *
     * @return null|array<array-key, mixed>
     */
    private function narrowedBy(array $value, array $constraints, string $path): ?array
    {
        $narrowed = false;

        foreach ($constraints as $constraint) {
            $result = $this->narrowedByConstraint($value, $constraint, $path);

            if (null !== $result) {
                $value = $result;
                $narrowed = true;
            }
        }

        return $narrowed ? $value : null;
    }

    /**
     * @param array<array-key, mixed> $value
     *
     * @return null|array<array-key, mixed>
     */
    private function narrowedByConstraint(array $value, Constraint $constraint, string $path): ?array
    {
        if ($constraint instanceof Assert\Collection) {
            return $this->declared($value, $constraint->fields, $path);
        }

        if (!$constraint instanceof Assert\Composite) {
            return null;
        }

        if ($constraint instanceof Assert\All) {
            $narrowed = [];

            foreach ($value as $key => $element) {
                $narrowed[$key] = $this->declaredValue($element, $constraint->constraints, $path . '[' . $key . ']');
            }

            return $narrowed;
        }

        if ($constraint instanceof Assert\AtLeastOneOf) {
            $alternatives = [];

            foreach ($this->nested($constraint, 'constraints', preserveKeys: true) as $key => $alternative) {
                $alternatives[$key] = [$alternative];
            }

            return $this->takenBranch($value, $constraint, $alternatives, $path);
        }

        if ($constraint instanceof Assert\When) {
            return $this->takenBranch($value, $constraint, [$this->nested($constraint, 'constraints'), $this->nested($constraint, 'otherwise')], $path);
        }

        return $this->narrowedBy($value, $this->nestedConstraints($constraint), $path);
    }

    /**
     * Only the branch that ran contributes keys: the `When` branch its
     * condition chose, the `AtLeastOneOf` alternative that passed. A branch
     * that did not run validated nothing, so a key only it declares never
     * comes back. When the branch that ran declares no collection but another
     * branch does, the value keeps no key: the declared shape did not run on
     * it. When more than one branch was recorded at the path (two values
     * sharing an ambiguous property path), the branch is unknown and the
     * value keeps no key either. When no branch declares a collection, the
     * constraint does not narrow.
     *
     * @param array<array-key, mixed>             $value
     * @param array<array-key, array<Constraint>> $branches
     *
     * @return null|array<array-key, mixed>
     */
    private function takenBranch(array $value, Assert\AtLeastOneOf|Assert\When $owner, array $branches, string $path): ?array
    {
        $tracker = $this->branches ?? throw new LogicException('The branches are read only while validate() narrows the input.');

        // Exactly one recorded branch, or none is trusted: two branches under
        // one key mean two values share the property path (a posted key that
        // holds "][" collides with nested keys), so the branch is unknown.
        $taken = $tracker->taken($owner, $path);
        $only = count($taken) === 1 ? (string) $taken[0] : null;
        $declares = false;

        foreach ($branches as $key => $branch) {
            $result = $this->narrowedBy($value, $branch, $path);

            if (null === $result) {
                continue;
            }

            if ($only === (string) $key) {
                return $result;
            }

            $declares = true;
        }

        return $declares ? [] : null;
    }

    /**
     * @return array<Constraint>
     */
    private function nested(Assert\Composite $composite, string $property, bool $preserveKeys = false): array
    {
        $nested = $composite->{$property};

        if (!is_array($nested)) {
            return [$nested];
        }

        return $preserveKeys ? $nested : array_values($nested);
    }

    /**
     * The nested constraints of any composite, read from the properties its
     * `getCompositeOption()` names (the method is protected, and the same on
     * Symfony 7.4 and 8.x).
     *
     * @return array<Constraint>
     */
    private function nestedConstraints(Assert\Composite $composite): array
    {
        $options = (new ReflectionMethod($composite, 'getCompositeOption'))->invoke($composite);
        $nested = [];

        foreach ((array) $options as $option) {
            $nested = [...$nested, ...$this->nested($composite, $option)];
        }

        return $nested;
    }

    private function validator(): ValidatorInterface
    {
        return $this->validator ?? throw new LogicException(sprintf(
            'Form request "%s" has no validator: a form request is validated by the container validator; resolve it through the argument resolver or call useValidator().',
            static::class,
        ));
    }
}
