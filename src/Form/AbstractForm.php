<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Form;

use Middag\Framework\Form\Contract\FormValidatorInterface;
use Middag\Framework\Form\Input\InputNormalizer;
use Middag\Framework\Http\Controller\AbstractController;
use Middag\Ui\Block\Contract\LayoutElementInterface;
use Middag\Ui\Form\Contract\FieldInterface;
use Middag\Ui\Form\Contract\FormInterface;
use Middag\Ui\Form\FieldMessage;
use Middag\Ui\Form\FormState;
use Middag\Ui\Shared\Enum\FieldType;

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
        $this->state = $this->state->withValues((new InputNormalizer())->normalize($this->schema(), $input));
    }

    /** {@inheritdoc} */
    public function validate(): void
    {
        $errors = $this->validator->validate($this->schema(), $this->state->values());
        $this->state = $this->state->withErrors($errors);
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
     * so read it with `array_key_exists()` before writing to a record.
     *
     * @return array<string, mixed>
     */
    public function validated(): array
    {
        $schema = $this->schema();
        $values = $this->state->values();

        return array_diff_key(
            array_intersect_key($values, array_flip($this->fieldNames($schema))),
            array_flip((new FieldVisibility())->hidden($schema, $values)),
        );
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
