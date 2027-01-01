<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Form;

use Middag\Framework\Form\Contract\FormValidatorInterface;
use Middag\Framework\Form\Field\GenericField;
use Middag\Framework\Form\Input\InputNormalizer;
use Middag\Framework\Form\Schema\SchemaFields;
use Middag\Framework\Form\Validation\ViolationMessages;
use Middag\Framework\Http\Controller\AbstractController;
use Middag\Ui\Block\Contract\LayoutElementInterface;
use Middag\Ui\Form\Contract\FieldInterface;
use Middag\Ui\Form\Contract\FormInterface;
use Middag\Ui\Form\FieldMessage;
use Middag\Ui\Form\FormState;
use Middag\Ui\Shared\Enum\FieldType;
use Symfony\Component\Validator\Constraints\Callback;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Base form class — implements the full lifecycle defined by FormInterface.
 *
 * Subclasses must implement schema() to declare fields.
 * The resolver chain hydrates and validates before the controller executes.
 *
 * Public override point: hosts (Moodle/WP adapters and standalone apps alike)
 * subclass this to declare a form — same role as the other Abstract* bases
 * ({@see AbstractController}, etc.). The {@see FormValidatorInterface}
 * collaborator is injected by the container, which binds it to the default
 * validator; a subclass that declares its own constructor takes the contract
 * and passes it on.
 *
 * @api
 */
abstract class AbstractForm implements FormInterface
{
    private FormState $state;

    /** @var array<string, mixed> what was sent, normalized against the schema */
    private array $normalized = [];

    /** @var array<string, mixed> what was sent, which the conditions of the fields read */
    private array $received = [];

    public function __construct(protected readonly FormValidatorInterface $validator)
    {
        $this->state = new FormState();
    }

    /**
     * {@inheritdoc}
     *
     * @return array<int, FieldInterface|LayoutElementInterface>
     */
    abstract public function schema(): array;

    /**
     * {@inheritdoc}
     *
     * The input is normalized against the schema first
     * ({@see InputNormalizer}): strings trimmed, `''` as `null`, values
     * typed, a checkbox or switch a `bool` (absent is `false`), and the value
     * posted for a read-only field discarded.
     */
    public function hydrate(array $input): void
    {
        $this->received = $input;
        $this->normalized = (new InputNormalizer())->normalize($this->schema(), $input);
        $this->state = $this->state->withValues($this->normalized);
    }

    /**
     * {@inheritdoc}
     *
     * A form that overrides {@see self::refusesUnknownFields()} also gets an error
     * under the name of each field that it does not have.
     *
     * With an error, {@see self::state()} has each text as the person typed it,
     * with the spaces around it, for the page to show it again.
     * {@see self::validated()} has it normalized, as before.
     */
    public function validate(): void
    {
        $schema = $this->schema();
        $values = $this->normalized;
        // The default validator types the values by itself, and its conditions read
        // what was sent. Another one receives the values typed.
        $errors = $this->validator->validate($schema, $this->validator instanceof FormValidator ? $this->received : $values);

        if ($this->refusesUnknownFields()) {
            $unknown = SchemaFields::unknownNames($schema, $values);
            $errors += $unknown === [] ? [] : array_fill_keys($unknown, $this->unknownFieldError());
        }

        $this->state = $this->state->withValues($errors === [] ? $values : $this->asTyped($schema, $values))->withErrors($errors);
    }

    /** {@inheritdoc} */
    public function isSubmittedAndValid(): bool
    {
        return $this->state->isSubmitted() && $this->state->errors() === [];
    }

    /**
     * {@inheritdoc}
     *
     * Only the values of the fields that schema() declares (layout elements
     * flattened, display-only static and header fields left out): a key the
     * form does not declare is dropped, so forwarding validated() to a
     * service never mass-assigns undeclared input. {@see self::state()} still
     * holds the whole submission, to repopulate the form.
     *
     * A field that its conditions hide for the values received has no key here,
     * whatever was sent for it: the absence of the key says "leave it as it is",
     * so read it with `array_key_exists()` before writing to a record. A form
     * that also wants to erase it asks with {@see self::clearsHiddenFields()}.
     *
     * @return array<string, mixed>
     */
    public function validated(): array
    {
        $schema = $this->schema();
        $values = $this->normalized;

        return array_diff_key(
            array_intersect_key($values, array_flip($this->fieldNames($schema))),
            array_flip((new FieldVisibility())->hidden($schema, $this->received)),
        );
    }

    /**
     * The names of the fields that whoever saves should empty in the record,
     * because their conditions hide them for the values received.
     *
     * Always empty unless the form asks for it with
     * {@see self::clearsHiddenFields()}. A field that the person cannot change is
     * never here.
     *
     * @return list<string>
     */
    public function clearedFields(): array
    {
        if (!$this->clearsHiddenFields() || !$this->isSubmittedAndValid()) {
            return [];
        }

        $schema = $this->schema();
        $fixed = [];

        foreach (SchemaFields::flatten($schema) as $field) {
            $definition = $field->toDefinition();

            if (FieldVisibility::isFixed($definition)) {
                $fixed[] = $definition->name;
            }
        }

        return array_values(array_diff((new FieldVisibility())->hidden($schema, $this->received), $fixed));
    }

    /**
     * What {@see self::clearsHiddenFields()} answers, for the renderer: the page tells
     * the person that saving erases what a hidden field holds.
     *
     * @internal
     */
    public function erasesHiddenFields(): bool
    {
        return $this->clearsHiddenFields();
    }

    /**
     * {@inheritdoc}
     *
     * Each field maps to one message or a list; a message is a string or a
     * structured {@see FieldMessage} (or its serialized array).
     *
     * @return array<string, array{message: string, key: string, domain: string, params?: array<string, mixed>}|FieldMessage|list<array{message: string, key: string, domain: string, params?: array<string, mixed>}|FieldMessage|string>|string>
     */
    public function errors(): array
    {
        return $this->state->errors();
    }

    /** {@inheritdoc} */
    public function state(): FormState
    {
        return $this->state;
    }

    /**
     * Whether a submission with a field that schema() does not have is refused.
     * No, unless a form overrides it: the field is left out in silence.
     *
     * What the page sends for itself is not counted: the names `id`, `submit`,
     * `cancel` and `save`, and every name that begins with an underscore, such as
     * `_token`.
     */
    protected function refusesUnknownFields(): bool
    {
        return false;
    }

    /**
     * Whether saving this form also erases what the record holds in the fields
     * that are hidden, which the page then says. No, unless a form overrides it: somebody who changes an
     * option by mistake, saves and goes back would lose what was there.
     *
     * With true, {@see self::clearedFields()} names the fields, and the code that
     * saves empties them. A submission that leaves out the field that decides
     * also hides the ones that depend on it, so use it in a form that a page
     * always sends whole.
     */
    protected function clearsHiddenFields(): bool
    {
        return false;
    }

    /**
     * The values with each text as it was typed. A password stays out: the page
     * never receives it.
     *
     * @param array<int, FieldInterface|LayoutElementInterface> $schema
     * @param array<string, mixed>                              $values
     *
     * @return array<string, mixed>
     */
    private function asTyped(array $schema, array $values): array
    {
        foreach (SchemaFields::flatten($schema) as $field) {
            $definition = $field->toDefinition();
            $typed = $this->received[$definition->name] ?? null;

            if (is_string($typed) && $typed !== '' && array_key_exists($definition->name, $values)
                && in_array($definition->type, [FieldType::Text, FieldType::Textarea, FieldType::Richtext, FieldType::Email, FieldType::Url], true)) {
                $values[$definition->name] = $typed;
            }
        }

        return $values;
    }

    /**
     * The error of a field that the form does not have. The validator writes it,
     * so that it has the language and the keys of the others.
     *
     * @return array{message: string, key: string, domain: string, params?: array<string, mixed>}|FieldMessage|list<array{message: string, key: string, domain: string, params?: array<string, mixed>}|FieldMessage|string>|string
     */
    private function unknownFieldError(): array|FieldMessage|string
    {
        $refusal = new Callback(static function (mixed $value, ExecutionContextInterface $context): void {
            $context->buildViolation('This field was not expected.')
                ->setCode(ViolationMessages::UNKNOWN_FIELD_ERROR)
                ->addViolation();
        });

        $errors = $this->validator->validate([(new GenericField('unknown', FieldType::Hidden))->rule($refusal)], ['unknown' => '1']);

        return $errors['unknown'] ?? new FieldMessage('This field was not expected.', 'validation.unknown_field', 'validators');
    }

    /**
     * The names of the input fields in a schema, layout elements flattened.
     *
     * @param array<int, FieldInterface|LayoutElementInterface> $items
     *
     * @return list<string>
     */
    private function fieldNames(array $items): array
    {
        $names = [];

        foreach ($items as $item) {
            if ($item instanceof LayoutElementInterface) {
                array_push($names, ...$this->fieldNames($item->children()));

                continue;
            }

            $definition = $item->toDefinition();

            if (!in_array($definition->type, [FieldType::Static, FieldType::Header], true)) {
                $names[] = $definition->name;
            }
        }

        return $names;
    }
}
