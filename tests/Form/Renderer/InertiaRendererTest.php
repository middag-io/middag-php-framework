<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Form\Renderer;

use LogicException;
use Middag\Framework\Form\AbstractForm;
use Middag\Framework\Form\Contract\FormValidatorInterface;
use Middag\Framework\Form\Field\TextField;
use Middag\Framework\Form\FieldFactory;
use Middag\Framework\Form\Renderer\InertiaFieldMapper;
use Middag\Framework\Form\Renderer\InertiaRenderer;
use Middag\Ui\Block\BlockBuilder;
use Middag\Ui\Block\Contract\LayoutElementInterface;
use Middag\Ui\Block\Section;
use Middag\Ui\Form\FieldMessage;
use Middag\Ui\Form\FormState;
use Middag\Ui\Form\Group;
use Middag\Ui\Shared\Enum\RenderTarget;
use Middag\Ui\Shared\ValueObject\RendererOutput;
use Middag\Ui\Shared\ValueObject\Translatable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * Pins the renderer to the ui 0.5.0 PROPS output medium (INERTIA
 * case removed) and the section/group/field node shape.
 *
 * @internal
 */
#[CoversClass(InertiaRenderer::class)]
final class InertiaRendererTest extends TestCase
{
    #[Test]
    public function aFieldWithNoLabelIsRefusedWithItsNameAndTheForm(): void
    {
        $fields = [
            FieldFactory::text('named')->label('Named'),
            FieldFactory::text('title'),
            Group::of('row')->fields(FieldFactory::checkbox('blank')->label(' ')),
            FieldFactory::hidden('origin'),
            FieldFactory::display('note'),
        ];
        $renderer = new InertiaRenderer(new InertiaFieldMapper());

        try {
            $renderer->render(new RendererFakeForm($fields, new FormState()));
            self::fail('A field with no name was drawn.');
        } catch (LogicException $logicException) {
            self::assertStringContainsString(RendererFakeForm::class, $logicException->getMessage());
            self::assertStringContainsString('"title", "blank"', $logicException->getMessage());
            self::assertStringNotContainsString('note', $logicException->getMessage());
        }

        self::assertCount(2, $renderer->render(new RendererFakeForm(\array_slice($fields, 3), new FormState()))->props['schema']);
    }

    #[Test]
    public function targetIsPropsMedium(): void
    {
        self::assertSame(RenderTarget::Props, InertiaRenderer::target());
    }

    #[Test]
    public function renderProducesPropsPayloadWithTypedNodes(): void
    {
        $form = new RendererFakeForm(
            [
                Section::of('details')
                    ->label(Translatable::of('sec_details', 'core'))
                    ->fields((new TextField('title'))->label('Title')),
                Group::of('row')->fields((new TextField('a'))->label('A'), (new TextField('b'))->label('B')),
                (new TextField('loose'))->label('Loose'),
            ],
            new FormState(['title' => 'Hi'], ['title' => 'bad'], true),
        );

        $output = (new InertiaRenderer(new InertiaFieldMapper()))->render($form);

        self::assertInstanceOf(RendererOutput::class, $output);
        self::assertSame(RenderTarget::Props, $output->target);

        $schema = $this->wire($output->props['schema']);
        self::assertCount(3, $schema);

        self::assertSame('section', $schema[0]['kind']);
        self::assertSame('details', $schema[0]['id']);
        self::assertSame(['key' => 'sec_details', 'domain' => 'core'], $schema[0]['label']);
        self::assertCount(1, $schema[0]['children']);
        self::assertSame('field', $schema[0]['children'][0]['kind']);

        self::assertSame('group', $schema[1]['kind']);
        self::assertSame('row', $schema[1]['id']);
        self::assertCount(2, $schema[1]['children']);

        self::assertSame('field', $schema[2]['kind']);
        self::assertSame('loose', $schema[2]['key'], 'field nodes carry a node-level key (lib reads field.key)');
        self::assertArrayHasKey('component', $schema[2]);
        self::assertArrayHasKey('props', $schema[2]);

        self::assertSame(['title' => 'Hi'], $output->props['values']);
        self::assertSame(['title' => 'bad'], $output->props['errors']);
        self::assertSame('{}', json_encode($output->props['meta'], JSON_THROW_ON_ERROR));
    }

    /** The page warns that a hidden value will be erased only in a form that erases it. */
    #[Test]
    #[TestWith([true, '{"clearsHiddenFields":true}'])]
    #[TestWith([false, '{}'])]
    public function thePageKnowsWhetherSavingErasesTheHiddenFields(bool $clears, string $meta): void
    {
        $form = new class(self::createStub(FormValidatorInterface::class), $clears) extends AbstractForm {
            public function __construct(FormValidatorInterface $validator, private readonly bool $clears)
            {
                parent::__construct($validator);
            }

            public function schema(): array
            {
                return [(new TextField('title'))->label('Title')];
            }

            protected function clearsHiddenFields(): bool
            {
                return $this->clears;
            }
        };
        $props = (new InertiaRenderer(new InertiaFieldMapper()))->render($form)->props;
        $block = BlockBuilder::formPanel('form', '/save', 'POST', $props['schema'], $props['values'], data: ['errors' => $props['errors'], 'meta' => $props['meta']]);

        self::assertStringContainsString('"meta":' . $meta, json_encode($block, JSON_THROW_ON_ERROR));
    }

    #[Test]
    public function structuredErrorsReachThePropsInTheFieldMessageShape(): void
    {
        $form = new RendererFakeForm(
            [(new TextField('title'))->label('Title')],
            new FormState([], ['title' => new FieldMessage('Too short.', 'validation.length.too_short', 'validators', ['limit' => 3])], true),
        );

        $output = (new InertiaRenderer(new InertiaFieldMapper()))->render($form);

        self::assertSame(
            '{"title":{"message":"Too short.","key":"validation.length.too_short","domain":"validators","params":{"limit":3}}}',
            json_encode($output->props['errors'], JSON_THROW_ON_ERROR),
        );
    }

    #[Test]
    public function fieldDefaultsSeedInitialValuesUnderSubmittedState(): void
    {
        // The lib binds the form to `values`; a fresh form must carry its field
        // defaults there, while any submitted/hydrated value overrides its default.
        $form = new RendererFakeForm(
            [
                (new TextField('greeting'))->label('Greeting')->default('hello'),
                (new TextField('title'))->label('Title')->default('ignored'),
            ],
            new FormState(['title' => 'Hi'], [], false),
        );

        $output = (new InertiaRenderer(new InertiaFieldMapper()))->render($form);

        self::assertSame(['greeting' => 'hello', 'title' => 'Hi'], $output->props['values']);
    }

    #[Test]
    public function aPasswordFieldComesBackEmpty(): void
    {
        $form = new RendererFakeForm(
            [
                (new TextField('login'))->label('Login'),
                FieldFactory::password('password')->label('Password')->default('preset'),
                Section::of('more')->fields(FieldFactory::password('confirmation')->label('Confirmation')),
            ],
            new FormState(['login' => 'ana', 'password' => 'typed', 'confirmation' => 'typed'], ['login' => 'Required.'], true),
        );

        $output = (new InertiaRenderer(new InertiaFieldMapper()))->render($form);

        self::assertSame(['login' => 'ana'], $output->props['values']);
        self::assertSame(['login' => 'Required.'], $output->props['errors']);
    }

    #[Test]
    public function unknownLayoutElementSerializesAsAGenericGroupNode(): void
    {
        // A layout element that is neither Section nor Group falls through to the
        // generic LayoutElementInterface branch and is emitted as a group node.
        $custom = new class implements LayoutElementInterface {
            public function id(): string
            {
                return 'custom';
            }

            /** @return array<int, TextField> */
            public function children(): array
            {
                return [(new TextField('inner'))->label('Inner')];
            }
        };

        $form = new RendererFakeForm([$custom], new FormState([], [], false));

        $schema = $this->wire((new InertiaRenderer(new InertiaFieldMapper()))->render($form)->props['schema']);

        self::assertCount(1, $schema);
        self::assertSame('group', $schema[0]['kind']);
        self::assertSame('custom', $schema[0]['id']);
        self::assertCount(1, $schema[0]['children']);
        self::assertSame('field', $schema[0]['children'][0]['kind']);
    }

    /**
     * Schema nodes are value objects; assert against their serialized wire.
     *
     * @return array<int, array<string, mixed>>
     */
    private function wire(mixed $schema): array
    {
        return json_decode(json_encode($schema, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
    }
}
