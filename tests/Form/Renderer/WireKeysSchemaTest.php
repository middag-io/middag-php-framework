<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Form\Renderer;

use Middag\Framework\Form\Renderer\InertiaFieldMapper;
use Middag\Framework\Http\Inertia\InertiaManager;
use Middag\Framework\Http\Security\AccessRequirementReader;
use Middag\Framework\Http\Security\CsrfTokenShareListener;
use Middag\Framework\Http\Session\FlashShareListener;
use Middag\Framework\Tests\Http\Support\CsrfHarness;
use Middag\Ui\Condition\Condition;
use Middag\Ui\Form\FieldConstraints;
use Middag\Ui\Form\FieldDefinition;
use Middag\Ui\Schema\SchemaRegistry;
use Middag\Ui\Shared\Enum\ConditionOperator;
use Middag\Ui\Shared\Enum\FieldType;
use Middag\Ui\Shared\ValueObject\FlashMessages;
use Middag\Ui\Shared\ValueObject\SharedProps;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * The wire keys the framework emits, checked against the schema `middag-io/ui`
 * publishes: the condition props of a field, the `csrfToken` shared prop and
 * the `flash` shared prop (a list of messages per level). No key is written in
 * snake_case.
 *
 * @internal
 */
#[CoversClass(InertiaFieldMapper::class)]
#[CoversClass(CsrfTokenShareListener::class)]
#[CoversClass(FlashShareListener::class)]
final class WireKeysSchemaTest extends TestCase
{
    protected function setUp(): void
    {
        InertiaManager::flush();
    }

    protected function tearDown(): void
    {
        InertiaManager::flush();
    }

    #[Test]
    public function everyConditionPropIsDeclaredOnTheFieldPropsSchema(): void
    {
        $declared = SchemaRegistry::defs()['FieldPropsBase']['properties'] ?? null;
        self::assertIsArray($declared);

        $kinds = [
            Condition::KIND_VISIBLE_WHEN,
            Condition::KIND_HIDDEN_WHEN,
            Condition::KIND_REQUIRED_WHEN,
            Condition::KIND_DISABLED_WHEN,
        ];
        $conditions = array_map(
            static fn (string $kind): Condition => new Condition('status', ConditionOperator::Eq, 'done', $kind),
            $kinds,
        );

        $props = (new InertiaFieldMapper())->map(new FieldDefinition(
            name: 'title',
            type: FieldType::Text,
            label: 'Title',
            help: null,
            default: null,
            constraints: new FieldConstraints(),
            attributes: [],
            conditions: $conditions,
            options: [],
        ))['props'];

        foreach ($kinds as $kind) {
            self::assertArrayHasKey($kind, $props);
            self::assertArrayHasKey($kind, $declared, $kind . ' is not a FieldPropsBase property');
        }

        self::assertSame([], $this->snakeCaseKeys($props));
    }

    #[Test]
    public function theCsrfTokenIsASharedPropOfTheSchema(): void
    {
        $csrf = new CsrfHarness();
        $request = $csrf->request('GET', CsrfHarness::ORIGIN . '/');
        $action = static fn (): Response => new Response();

        (new CsrfTokenShareListener($csrf->verifier, new AccessRequirementReader()))(
            new ControllerEvent($this->createStub(HttpKernelInterface::class), $action, $request, HttpKernelInterface::MAIN_REQUEST),
        );

        $declared = SharedProps::jsonSchema()['properties'] ?? null;
        self::assertIsArray($declared);

        $shared = InertiaManager::getShared();
        self::assertArrayHasKey('csrfToken', $shared);
        self::assertArrayHasKey('csrfToken', $declared);
        self::assertSame([], $this->snakeCaseKeys($shared));
    }

    #[Test]
    public function aFlashMessageIsSentAsAListOfOneMessage(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $session->getFlashBag()->add('success', 'Saved.');
        $session->getFlashBag()->add('warning', 'Check the dates.');

        $wire = $this->shareFlash($session);
        self::assertSame(['success' => ['Saved.'], 'warning' => ['Check the dates.']], $wire);

        $this->assertValidAgainstTheSchema($wire);
    }

    #[Test]
    public function anAccumulatedFlashIsSentAsAListAndValidatesAgainstTheSchema(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $session->getFlashBag()->add('success', 'a');
        $session->getFlashBag()->add('success', 'b');

        $wire = $this->shareFlash($session);
        self::assertSame(['success' => ['a', 'b']], $wire);

        $this->assertValidAgainstTheSchema($wire);
    }

    /**
     * @return array<array-key, mixed>
     */
    private function shareFlash(Session $session): array
    {
        $request = new Request();
        $request->setSession($session);
        $request->cookies->set($session->getName(), 'previous');

        (new FlashShareListener())(new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST));

        $wire = json_decode(
            json_encode(InertiaManager::getShared()['flash'](), JSON_THROW_ON_ERROR),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        self::assertIsArray($wire);

        return $wire;
    }

    /**
     * @param array<array-key, mixed> $wire
     */
    private function assertValidAgainstTheSchema(array $wire): void
    {
        $schema = FlashMessages::jsonSchema();
        self::assertFalse($schema['additionalProperties'] ?? null);

        foreach ($wire as $level => $messages) {
            $level = (string) $level;
            self::assertArrayHasKey($level, $schema['properties']);
            self::assertSame('array', $schema['properties'][$level]['type']);
            self::assertSame('string', $schema['properties'][$level]['items']['type']);
            self::assertIsList($messages);
            self::assertGreaterThanOrEqual($schema['properties'][$level]['minItems'], count($messages));
        }
    }

    /**
     * @param array<array-key, mixed> $props
     *
     * @return list<string>
     */
    private function snakeCaseKeys(array $props): array
    {
        return array_values(array_filter(
            array_map(strval(...), array_keys($props)),
            static fn (string $key): bool => str_contains($key, '_'),
        ));
    }
}
