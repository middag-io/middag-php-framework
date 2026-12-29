<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Form;

use Middag\Framework\Form\AbstractForm;
use Middag\Framework\Form\Contract\FormValidatorInterface;
use Middag\Framework\Form\EntitySourceRegistry;
use Middag\Framework\Form\Field\AbstractField;
use Middag\Framework\Form\Field\EntityPickerField;
use Middag\Framework\Form\Field\SelectField;
use Middag\Framework\Form\FieldFactory;
use Middag\Framework\Form\Renderer\InertiaFieldMapper;
use Middag\Framework\Form\Renderer\InertiaRenderer;
use Middag\Framework\Form\Schema\ChoiceDeclaration;
use Middag\Framework\Kernel\FrameworkDefaults;
use Middag\Framework\Tests\Form\Fixture\StudentSource;
use Middag\Ui\Block\BlockBuilder;
use Middag\Ui\Form\OptionFieldProps;
use Middag\Ui\Page\PageBuilder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

/**
 * What the record holds reaches the page with its name, and marked when it may
 * not be chosen any more: from the source, through the container, the form and
 * the page, to the JSON that the browser receives.
 *
 * @internal
 */
#[CoversClass(InertiaFieldMapper::class)]
#[CoversClass(InertiaRenderer::class)]
#[CoversClass(ChoiceDeclaration::class)]
#[CoversClass(EntityPickerField::class)]
#[CoversClass(SelectField::class)]
final class SavedChoiceOnThePageTest extends TestCase
{
    #[Test]
    public function aPickerShowsWhatTheRecordHoldsAndMarksWhatIsNoLongerAllowed(): void
    {
        $picker = static fn (int ...$saved): AbstractField => FieldFactory::entityPicker('choice')->label('Choice')->source('students')->scope(['school' => 1])->saved(...$saved);

        self::assertSame([['value' => '10', 'label' => 'Ana']], $this->optionsOnThePage($picker(10)));
        self::assertSame([['value' => '11', 'label' => 'Caio', 'allowed' => false]], $this->optionsOnThePage($picker(11)));
        self::assertSame([['value' => '10', 'label' => 'Ana'], ['value' => '11', 'label' => 'Caio', 'allowed' => false]], $this->optionsOnThePage($picker(10, 11)));
    }

    #[Test]
    public function whatThePersonMayNotReadHasNoNameOnThePage(): void
    {
        // Of another customer, and of another school.
        self::assertNull($this->optionsOnThePage(FieldFactory::entityPicker('choice')->label('Choice')->source('students')->scope(['school' => 1])->saved(30, 20)));
        self::assertNull($this->optionsOnThePage(FieldFactory::entityPicker('choice')->label('Choice')->source('unknown')->saved(10)));
    }

    #[Test]
    public function aListShowsTheValueThatLeftIt(): void
    {
        $list = ['open' => 'Open', 'closed' => 'Closed'];
        $sent = [['value' => 'open', 'label' => 'Open'], ['value' => 'closed', 'label' => 'Closed']];
        $gone = ['value' => 'paused', 'label' => 'paused', 'allowed' => false];

        self::assertSame($sent, $this->optionsOnThePage(FieldFactory::select('choice')->label('Choice')->options($list)->saved('open')));
        self::assertSame([...$sent, $gone], $this->optionsOnThePage(FieldFactory::select('choice')->label('Choice')->options($list)->saved('paused')));
        self::assertSame([...$sent, $gone], $this->optionsOnThePage(FieldFactory::radio('choice')->label('Choice')->options($list)->saved('paused')));
        self::assertNull($this->optionsOnThePage(FieldFactory::select('choice')->label('Choice')->saved('paused')));
    }

    /**
     * A form that knows the name of an old option gives it, marked.
     */
    #[Test]
    public function anOptionThatTheFormMarksIsShownAndNotAccepted(): void
    {
        $options = [['value' => 'open', 'label' => 'Open'], ['value' => 'paused', 'label' => 'Paused', 'allowed' => false]];
        $field = FieldFactory::select('choice')->label('Choice')->options($options);

        self::assertSame($options, $this->optionsOnThePage($field));
        self::assertSame([], $this->validator()->validate([$field], ['choice' => 'open']));
        self::assertArrayHasKey('choice', $this->validator()->validate([$field], ['choice' => 'paused']));
        self::assertSame([], $this->validator()->validate([FieldFactory::select('choice')->label('Choice')->options($options)->saved('paused')], ['choice' => 'paused']));
    }

    #[Test]
    public function theContractOfThePageHasTheMark(): void
    {
        $option = OptionFieldProps::jsonSchema()['allOf'][1]['properties']['options']['items']['properties'] ?? null;

        self::assertIsArray($option);
        self::assertSame('boolean', $option['allowed']['type'] ?? null);
    }

    /**
     * @return null|list<array<string, mixed>>
     */
    private function optionsOnThePage(AbstractField $field): ?array
    {
        $container = $this->container();
        $form = new class($this->validator(), $field) extends AbstractForm {
            public function __construct(FormValidatorInterface $validator, private readonly AbstractField $field)
            {
                parent::__construct($validator);
            }

            public function schema(): array
            {
                return [$this->field];
            }
        };
        $renderer = $container->get(InertiaRenderer::class);
        self::assertInstanceOf(InertiaRenderer::class, $renderer);

        $page = PageBuilder::page('people.edit')
            ->region('content', [BlockBuilder::formPanel('form', '/save', 'POST', $renderer->render($form)->props['schema'])])
            ->build();
        $received = json_decode(json_encode($page, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);

        return $received['layout']['regions']['content'][0]['data']['schema'][0]['props']['options'] ?? null;
    }

    private function validator(): FormValidatorInterface
    {
        $validator = $this->container()->get(FormValidatorInterface::class);
        self::assertInstanceOf(FormValidatorInterface::class, $validator);

        return $validator;
    }

    private function container(): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->register(StudentSource::class, StudentSource::class);
        $container->register(EntitySourceRegistry::class, EntitySourceRegistry::class)
            ->addMethodCall('register', ['students', new Reference(StudentSource::class)]);
        FrameworkDefaults::register($container);
        $container->getAlias(FormValidatorInterface::class)->setPublic(true);
        $container->getDefinition(InertiaRenderer::class)->setPublic(true);
        $container->compile();

        return $container;
    }
}
