<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Request;

use LogicException;
use Middag\Framework\Exception\MiddagValidationException;
use Middag\Framework\Http\Request\AbstractFormRequest;
use Middag\Framework\Http\Request\BranchTracker;
use Middag\Framework\Http\Serializer\RequestSerializerDefinitions;
use Middag\Framework\Tests\Http\ArgumentResolver\Fixture\ProbeController;
use Middag\Framework\Tests\Http\ArgumentResolver\Fixture\TitleFormRequest;
use Middag\Framework\Tests\Http\ArgumentResolver\Support\ResolverHarness;
use Middag\Framework\Translation\Resolver\ViolationKeyMap;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\Exception\JsonException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * @internal
 */
#[CoversClass(AbstractFormRequest::class)]
#[CoversClass(BranchTracker::class)]
final class AbstractFormRequestTest extends TestCase
{
    #[Test]
    public function failsWhenRequiredFieldIsBlank(): void
    {
        $form = new FixtureFormRequest($this->request(['title' => '']), ['title' => new Assert\NotBlank()]);

        self::assertArrayHasKey('title', $this->validationErrors($form));
    }

    #[Test]
    public function rejectsAnEmptyArrayForNotBlank(): void
    {
        $form = new FixtureFormRequest($this->request(['tags' => []]), ['tags' => new Assert\NotBlank()]);

        self::assertArrayHasKey('tags', $this->validationErrors($form));
    }

    #[Test]
    public function passesAndExposesValidatedData(): void
    {
        $form = new FixtureFormRequest(
            $this->request(['title' => 'Hello', 'tags' => ['a']]),
            ['title' => [new Assert\NotBlank(), new Assert\Length(max: 255)], 'tags' => new Assert\Count(min: 1)],
        );

        $form->validate();

        self::assertSame(['title' => 'Hello', 'tags' => ['a']], $form->validated());
    }

    #[Test]
    public function acceptsStringZeroAsPresent(): void
    {
        // '0' is falsy but a valid present value: NotBlank must not reject it.
        $form = new FixtureFormRequest($this->request(['flag' => '0']), ['flag' => new Assert\NotBlank()]);

        $form->validate();

        self::assertSame('0', $form->validated()['flag']);
    }

    #[Test]
    public function reportsAMissingRequiredField(): void
    {
        // Not wrapped in Assert\Optional, so the field is required to be present.
        $form = new FixtureFormRequest($this->request([]), ['email' => new Assert\Email()]);

        self::assertArrayHasKey('email', $this->validationErrors($form));
    }

    #[Test]
    public function optionalFieldMayBeAbsent(): void
    {
        $form = new FixtureFormRequest($this->request([]), ['nickname' => new Assert\Optional(new Assert\Length(max: 10))]);

        $form->validate();

        self::assertSame([], $form->validated());
    }

    #[Test]
    public function blankOptionalFieldIsCoercedToNullAndPasses(): void
    {
        // HTML submits an untouched optional field as '' (present, not absent), so
        // Assert\Optional alone would not skip it and Type('numeric') would reject
        // the blank — the /tickets/new agent_id bug. Blank input is coerced to null,
        // which Symfony's Type/Choice/... treat as valid.
        $form = new FixtureFormRequest(
            $this->request(['agent_id' => '']),
            ['agent_id' => new Assert\Optional(new Assert\Type('numeric'))],
        );

        $form->validate();

        self::assertNull($form->validated()['agent_id']);
    }

    #[Test]
    public function onlyDeclaredFieldsReachValidatedData(): void
    {
        $form = new FixtureFormRequest(
            $this->request(['role' => 'admin', 'is_admin' => '1']),
            ['role' => new Assert\Choice(choices: ['admin', 'user'])],
        );

        $form->validate();

        // 'is_admin' was never declared, so mass assignment is impossible.
        self::assertSame(['role' => 'admin'], $form->validated());
    }

    #[Test]
    public function collectsViolationsFromMultipleFields(): void
    {
        $form = new FixtureFormRequest(
            $this->request(['title' => '', 'email' => 'nope']),
            ['title' => new Assert\NotBlank(), 'email' => new Assert\Email()],
        );

        $errors = $this->validationErrors($form);

        self::assertArrayHasKey('title', $errors);
        self::assertArrayHasKey('email', $errors);
    }

    /**
     * FW-019, security: malformed JSON is never read as "no input". It is
     * Symfony's `JsonException` (a `RequestExceptionInterface`), which the
     * kernel answers with a 400.
     */
    #[Test]
    public function malformedJsonBodyIsAJsonException(): void
    {
        $form = new FixtureFormRequest($this->jsonRequest('{"title": '), ['title' => new Assert\NotBlank()]);

        $this->expectException(JsonException::class);

        $form->validate();
    }

    #[Test]
    public function aMalformedJsonBodyIsA400ThroughTheKernel(): void
    {
        $harness = ResolverHarness::build(static function (ContainerBuilder $container): void {
            $container->register(TitleFormRequest::class, TitleFormRequest::class)->setAutoconfigured(true);
            $container->register(ProbeController::class, ProbeController::class)->addTag('controller.service_arguments');
        });

        $this->expectException(BadRequestHttpException::class);

        $harness->handle($this->jsonRequest('{"title": '), ProbeController::class . '::formRequest');
    }

    #[Test]
    public function aFormRequestWithoutARequestIsALogicException(): void
    {
        $form = new class extends AbstractFormRequest {
            public function rules(): array
            {
                return [];
            }
        };

        $this->expectException(LogicException::class);

        $form->input();
    }

    #[Test]
    public function validatingWithoutAValidatorIsALogicException(): void
    {
        $form = new class extends AbstractFormRequest {
            public function rules(): array
            {
                return ['title' => new Assert\NotBlank()];
            }
        };
        $form->initialize($this->request(['title' => 'x']));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('validated by the container validator');

        $form->validate();
    }

    #[Test]
    public function theDocblockExampleRulesAcceptAFormBodyAndAJsonBody(): void
    {
        $rules = [
            'title' => [new Assert\NotBlank(), new Assert\Length(max: 255)],
            'email' => new Assert\Email(),
            'age' => new Assert\Optional([new Assert\Type('numeric'), new Assert\Positive()]),
        ];

        $formBody = new FixtureFormRequest($this->request(['title' => 'Hi', 'email' => 'a@b.example.com', 'age' => '30']), $rules);
        $formBody->validate();
        self::assertSame('30', $formBody->validated()['age'], 'a form string is not coerced');

        $jsonBody = new FixtureFormRequest($this->jsonRequest('{"title":"Hi","email":"a@b.example.com","age":30}'), $rules);
        $jsonBody->validate();
        self::assertSame(30, $jsonBody->validated()['age'], 'JSON keeps its types');

        $negative = new FixtureFormRequest($this->request(['title' => 'Hi', 'email' => 'a@b.example.com', 'age' => '-1']), $rules);
        $this->expectException(MiddagValidationException::class);
        $negative->validate();
    }

    #[Test]
    public function aStrictIntegerRuleFailsOnAFormString(): void
    {
        $form = new FixtureFormRequest($this->request(['age' => '30']), ['age' => new Assert\Type('integer')]);

        self::assertArrayHasKey('age', $this->validationErrors($form));
    }

    /**
     * FW-019, security: no field that `rules()` leaves out comes back in
     * `validated()`, whatever the client sends, at the top level or inside a
     * declared nested collection.
     */
    #[Test]
    public function undeclaredFieldsNeverComeBackInValidated(): void
    {
        $form = new FixtureFormRequest(
            $this->request([
                'title' => 'Hello',
                'is_admin' => '1',
                'role' => 'root',
                'address' => ['city' => 'Rio', 'owner_id' => '7'],
                'tags' => ['a', 'b'],
            ]),
            [
                'title' => new Assert\NotBlank(),
                'address' => new Assert\Collection(['city' => new Assert\NotBlank()], allowExtraFields: true),
                'tags' => new Assert\Optional(new Assert\Count(min: 1)),
            ],
        );

        $form->validate();

        self::assertSame(['title' => 'Hello', 'address' => ['city' => 'Rio'], 'tags' => ['a', 'b']], $form->validated());
        self::assertArrayNotHasKey('is_admin', $form->validated());
        self::assertArrayNotHasKey('role', $form->validated());
    }

    /**
     * Like Laravel's `items.*`: a constraint that wraps a collection (`All`,
     * `Sequentially`, a compound, `AtLeastOneOf`) still declares its fields.
     */
    #[Test]
    public function undeclaredFieldsInsideWrappedCollectionsNeverComeBackInValidated(): void
    {
        $item = static fn (): Assert\Collection => new Assert\Collection(['sku' => new Assert\NotBlank()], allowExtraFields: true);
        $compound = new class extends Assert\Compound {
            /** @param array<string, mixed> $options */
            protected function getConstraints(array $options): array
            {
                return [new Assert\Collection(['sku' => new Assert\NotBlank()], allowExtraFields: true)];
            }
        };
        $form = new FixtureFormRequest(
            $this->request([
                'items' => [['sku' => 'a', 'price' => '0'], ['sku' => 'b', 'is_admin' => '1']],
                'steps' => ['sku' => 'c', 'role' => 'root'],
                'bundle' => ['sku' => 'd', 'owner_id' => '7'],
                'either' => ['sku' => 'e', 'owner_id' => '7'],
                'wrapped' => [['sku' => 'f', 'price' => '9']],
            ]),
            [
                'items' => new Assert\All([$item()]),
                'steps' => [new Assert\Type('array'), new Assert\Sequentially([$item()])],
                'bundle' => $compound,
                'either' => new Assert\AtLeastOneOf([$item()]),
                'wrapped' => new Assert\Optional([new Assert\All([$item()])]),
            ],
        );

        $form->validate();

        self::assertSame([
            'items' => [['sku' => 'a'], ['sku' => 'b']],
            'steps' => ['sku' => 'c'],
            'bundle' => ['sku' => 'd'],
            'either' => ['sku' => 'e'],
            'wrapped' => [['sku' => 'f']],
        ], $form->validated());
    }

    /**
     * `When` applies one of two branches (`constraints` or `otherwise`); the keys
     * of a collection in the branch that ran are declared, nothing else comes
     * back.
     */
    #[Test]
    public function undeclaredFieldsUnderAConditionalConstraintNeverComeBackInValidated(): void
    {
        $item = static fn (): Assert\Collection => new Assert\Collection(['sku' => new Assert\NotBlank()], allowExtraFields: true);
        $form = new FixtureFormRequest(
            $this->request([
                'then' => ['sku' => 'a', 'is_admin' => '1'],
                'else' => ['sku' => 'b', 'is_admin' => '1'],
            ]),
            [
                'then' => new Assert\When(expression: 'true', constraints: [$item()]),
                'else' => new Assert\When(expression: 'false', constraints: [new Assert\Type('array')], otherwise: [$item()]),
            ],
        );

        $form->validate();

        self::assertSame(['then' => ['sku' => 'a'], 'else' => ['sku' => 'b']], $form->validated());
    }

    /**
     * The inactive branch declaring other nested keys under the same parent
     * neither adds them nor hides the keys of the active one.
     */
    #[Test]
    public function aWhenBranchDeclaringOtherNestedKeysDoesNotShadowTheActiveOne(): void
    {
        $form = new FixtureFormRequest(
            $this->request(['f' => ['x' => ['q' => 2, 'evil' => 1], 'junk' => 1]]),
            ['f' => new Assert\When(
                expression: 'false',
                constraints: [new Assert\Collection(['x' => new Assert\Collection(['p' => new Assert\Optional()], allowExtraFields: true)], allowExtraFields: true)],
                otherwise: [new Assert\Collection(['x' => new Assert\Collection(['q' => new Assert\NotBlank()], allowExtraFields: true)], allowExtraFields: true)],
            )],
        );

        $form->validate();

        self::assertSame(['f' => ['x' => ['q' => 2]]], $form->validated());
    }

    #[Test]
    public function theActiveWhenBranchDecidesTheKeysAtEveryLevel(): void
    {
        $collection = static fn (array $fields): Assert\Collection => new Assert\Collection($fields, allowExtraFields: true);
        $form = new FixtureFormRequest(
            $this->request(['f' => ['a' => ['b' => ['q' => 2, 'bad' => 1], 'bad' => 1]]]),
            ['f' => new Assert\When(
                expression: 'false',
                constraints: [$collection(['a' => $collection(['b' => $collection(['p' => new Assert\Optional()])])])],
                otherwise: [$collection(['a' => $collection(['b' => $collection(['q' => new Assert\NotBlank()])])])],
            )],
        );

        $form->validate();

        self::assertSame(['f' => ['a' => ['b' => ['q' => 2]]]], $form->validated());
    }

    /**
     * `AtLeastOneOf` stops at the first alternative that passes: the later
     * ones never ran, so their nested keys do not come back.
     */
    #[Test]
    public function theFirstAlternativeThatPassesDecidesTheNestedKeys(): void
    {
        $collection = static fn (array $fields): Assert\Collection => new Assert\Collection($fields, allowExtraFields: true);
        $form = new FixtureFormRequest(
            $this->request(['f' => ['x' => ['q' => 2, 'bad' => 1], 'bad' => 1]]),
            ['f' => new Assert\AtLeastOneOf([
                $collection(['x' => $collection(['p' => new Assert\Optional()])]),
                $collection(['x' => $collection(['q' => new Assert\NotBlank()])]),
            ])],
        );

        $form->validate();

        self::assertSame(['f' => ['x' => []]], $form->validated());
    }

    #[Test]
    public function aKeyDeclaredAsAScalarInTheAlternativeThatPassedComesBackAsIs(): void
    {
        $collection = static fn (array $fields): Assert\Collection => new Assert\Collection($fields, allowExtraFields: true);
        $form = new FixtureFormRequest(
            $this->request(['f' => ['x' => ['p' => 1, 'q' => 2], 'bad' => 1]]),
            ['f' => new Assert\AtLeastOneOf([
                $collection(['x' => new Assert\Type('array')]),
                $collection(['x' => $collection(['p' => new Assert\Optional()])]),
            ])],
        );

        $form->validate();

        self::assertSame(['f' => ['x' => ['p' => 1, 'q' => 2]]], $form->validated());
    }

    /**
     * An alternative that is not a collection declares no keys, so it must not
     * hand the whole array back.
     */
    #[Test]
    public function aNonCollectionAlternativeDoesNotReopenUndeclaredKeys(): void
    {
        $form = new FixtureFormRequest(
            $this->request(['either' => ['a' => 'x', 'is_admin' => '1']]),
            ['either' => new Assert\AtLeastOneOf([
                new Assert\Collection(['a' => new Assert\NotBlank()], allowExtraFields: true),
                new Assert\Type('array'),
            ])],
        );

        $form->validate();

        self::assertSame(['either' => ['a' => 'x']], $form->validated());
    }

    /**
     * Only the branch of a `When` that ran contributes keys: a key declared only
     * by the inactive branch was never validated, so it never comes back.
     */
    #[Test]
    public function aKeyDeclaredOnlyByTheInactiveWhenBranchNeverComesBack(): void
    {
        $form = new FixtureFormRequest(
            $this->request(['f' => ['name' => 'x', 'role' => 'admin']]),
            ['f' => new Assert\When(
                expression: 'false',
                constraints: [new Assert\Collection(['role' => new Assert\Choice(choices: ['user'])], allowExtraFields: true)],
                otherwise: [new Assert\Collection(['name' => new Assert\NotBlank()], allowExtraFields: true)],
            )],
        );

        $form->validate();

        self::assertSame(['f' => ['name' => 'x']], $form->validated());
    }

    /**
     * A `When` whose active branch declares no collection hands back none of the
     * keys its other branch declares: the declared shape did not run.
     */
    #[Test]
    public function aFalseWhenWithoutOtherwiseKeepsNoKeyOfItsCollection(): void
    {
        $form = new FixtureFormRequest(
            $this->request(['f' => ['role' => 'admin', 'junk' => '1']]),
            ['f' => new Assert\When(
                expression: 'false',
                constraints: [new Assert\Collection(['role' => new Assert\Choice(choices: ['user'])], allowExtraFields: true)],
            )],
        );

        $form->validate();

        self::assertSame(['f' => []], $form->validated());
    }

    /**
     * The branch is decided per value: under `All`, each element keeps the keys
     * of the branch its own condition chose.
     */
    #[Test]
    public function eachElementKeepsTheKeysOfTheWhenBranchThatRanForIt(): void
    {
        $collection = static fn (array $fields): Assert\Collection => new Assert\Collection($fields, allowExtraFields: true);
        $form = new FixtureFormRequest(
            $this->request(['items' => [
                ['kind' => 'a', 'a' => '1', 'b' => '2'],
                ['kind' => 'b', 'a' => '1', 'b' => '2'],
            ]]),
            ['items' => new Assert\All([new Assert\When(
                expression: 'value["kind"] == "a"',
                constraints: [$collection(['kind' => new Assert\NotBlank(), 'a' => new Assert\NotBlank()])],
                otherwise: [$collection(['kind' => new Assert\NotBlank(), 'b' => new Assert\NotBlank()])],
            )])],
        );

        $form->validate();

        self::assertSame(['items' => [['kind' => 'a', 'a' => '1'], ['kind' => 'b', 'b' => '2']]], $form->validated());
    }

    /**
     * An `AtLeastOneOf` alternative that failed validated nothing, so the keys
     * only it declares never come back, even when another alternative passed.
     */
    #[Test]
    public function aKeyDeclaredOnlyByAFailedAlternativeNeverComesBack(): void
    {
        $form = new FixtureFormRequest(
            $this->request(['f' => ['name' => 'x', 'role' => 'admin']]),
            ['f' => new Assert\AtLeastOneOf([
                new Assert\Collection(['role' => new Assert\Choice(choices: ['user'])], allowExtraFields: true),
                new Assert\Collection(['name' => new Assert\NotBlank()], allowExtraFields: true),
            ])],
        );

        $form->validate();

        self::assertSame(['f' => ['name' => 'x']], $form->validated());
    }

    /**
     * The condition is the validator's own decision, made with the real
     * execution context: an expression that reads the root input picks the
     * same branch for the keys as for the validation.
     */
    #[Test]
    public function aConditionOnTheRootInputPicksTheSameBranchForTheKeys(): void
    {
        $collection = static fn (array $fields): Assert\Collection => new Assert\Collection($fields, allowExtraFields: true);
        $form = new FixtureFormRequest(
            $this->request(['mode' => 'simple', 'f' => ['name' => 'x', 'role' => 'admin']]),
            [
                'mode' => new Assert\NotBlank(),
                'f' => new Assert\When(
                    expression: 'context.getRoot()["mode"] == "admin"',
                    constraints: [$collection(['role' => new Assert\Choice(choices: ['user'])])],
                    otherwise: [$collection(['name' => new Assert\NotBlank()])],
                ),
            ],
        );

        $form->validate();

        self::assertSame(['mode' => 'simple', 'f' => ['name' => 'x']], $form->validated());
    }

    /**
     * A `When` inside an alternative that failed ran, but its alternative
     * validated nothing: its branch keys do not come back either.
     */
    #[Test]
    public function aWhenInsideAFailedAlternativeContributesNoKeys(): void
    {
        $collection = static fn (array $fields): Assert\Collection => new Assert\Collection($fields, allowExtraFields: true);
        $form = new FixtureFormRequest(
            $this->request(['f' => ['name' => 'x', 'role' => 'admin']]),
            ['f' => new Assert\AtLeastOneOf([
                new Assert\Sequentially([
                    new Assert\When(expression: 'true', constraints: [$collection(['role' => new Assert\Optional()])]),
                    // Fails after the When ran, without narrowing the keys itself.
                    new Assert\Count(min: 5),
                ]),
                $collection(['name' => new Assert\NotBlank()]),
            ])],
        );

        $form->validate();

        self::assertSame(['f' => ['name' => 'x']], $form->validated());
    }

    /**
     * A `When` of another validation group never runs in the form request's
     * validation, so it validated nothing and keeps no key.
     */
    #[Test]
    public function aWhenOfAnotherGroupKeepsNoKey(): void
    {
        $form = new FixtureFormRequest(
            $this->request(['f' => ['role' => 'admin']]),
            ['f' => new Assert\When(
                expression: 'true',
                constraints: [new Assert\Collection(['role' => new Assert\Choice(choices: ['user'], groups: ['strict'])], groups: ['strict'], allowExtraFields: true)],
                groups: ['strict'],
            )],
        );

        $form->validate();

        self::assertSame(['f' => []], $form->validated());
    }

    /**
     * A posted JSON key that holds "][" gives two values the same property
     * path. Two branches recorded under one path are an unknown branch: both
     * values keep no key, and the role the Choice never saw does not come
     * back.
     *
     * @param array<string, mixed> $rules
     * @param array<string, mixed> $expected
     */
    #[Test]
    #[DataProvider('collidingPaths')]
    public function twoValuesSharingAPropertyPathKeepNoKey(array $rules, string $body, array $expected): void
    {
        $form = new FixtureFormRequest($this->jsonRequest($body), $rules);

        $form->validate();

        self::assertSame($expected, $form->validated());
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string, array<string, mixed>}>
     */
    public static function collidingPaths(): iterable
    {
        $collection = static fn (array $fields): Assert\Collection => new Assert\Collection($fields, allowExtraFields: true);
        $when = static fn (): Assert\When => new Assert\When(
            expression: 'value["kind"] == "a"',
            constraints: [$collection(['kind' => new Assert\NotBlank(), 'role' => new Assert\Choice(choices: ['user'])])],
            otherwise: [$collection(['kind' => new Assert\NotBlank(), 'name' => new Assert\NotBlank()])],
        );
        $body = '{"m":{"x":{"y][z":{"kind":"a","role":"user"}},"x][y":{"z":{"kind":"b","name":"n","role":"admin"}}}}';
        $empty = ['m' => ['x' => ['y][z' => []], 'x][y' => ['z' => []]]];

        yield 'All in All with When' => [['m' => new Assert\All([new Assert\All([$when()])])], $body, $empty];

        yield 'All in All with AtLeastOneOf' => [
            ['m' => new Assert\All([new Assert\All([new Assert\AtLeastOneOf([
                $collection(['kind' => new Assert\EqualTo('a'), 'role' => new Assert\Choice(choices: ['user'])]),
                $collection(['name' => new Assert\NotBlank()]),
            ])])])],
            $body,
            $empty,
        ];

        yield 'When inside When' => [
            ['m' => new Assert\All([new Assert\All([new Assert\When(expression: 'true', constraints: [$when()])])])],
            $body,
            $empty,
        ];

        yield 'All in Collection in All with When' => [
            ['m' => new Assert\All([$collection(['i' => new Assert\All([$when()])])])],
            '{"m":{"a":{"i":{"b][i][c":{"kind":"a","role":"user"}}},"a][i][b":{"i":{"c":{"kind":"b","name":"n","role":"admin"}}}}}',
            ['m' => ['a' => ['i' => ['b][i][c' => []]], 'a][i][b' => ['i' => ['c' => []]]]],
        ];
    }

    #[Test]
    public function aFieldSentInTheQueryStringButNotDeclaredIsNotValidated(): void
    {
        $form = new FixtureFormRequest(
            Request::create('/x?is_admin=1&title=Hi', 'POST', ['note' => 'n']),
            ['title' => new Assert\NotBlank()],
        );

        $form->validate();

        self::assertSame(['title' => 'Hi'], $form->validated());
    }

    #[Test]
    public function aSubclassExtendsTheTrimExceptList(): void
    {
        $form = new class extends AbstractFormRequest {
            protected array $trimExcept = ['pin', 'card.*'];

            public function rules(): array
            {
                return [];
            }
        };
        $form->initialize($this->request(['pin' => ' 12 ', 'card' => ['number' => ' 4 '], 'name' => ' Ada ', 'password' => ' p ']));

        self::assertSame(['pin' => ' 12 ', 'card' => ['number' => ' 4 '], 'name' => 'Ada', 'password' => ' p '], $form->input());
    }

    #[Test]
    public function parsesAValidJsonBody(): void
    {
        $form = new FixtureFormRequest(
            $this->jsonRequest('{"title": "Hello"}'),
            ['title' => new Assert\NotBlank()],
        );

        $form->validate();

        self::assertSame(['title' => 'Hello'], $form->validated());
    }

    #[Test]
    public function anEmptyJsonBodyFallsBackToTheQueryString(): void
    {
        // An empty body is not "malformed": it must not raise a 400.
        $form = new FixtureFormRequest($this->jsonRequest(''), ['nickname' => new Assert\Optional()]);

        $form->validate();

        self::assertSame([], $form->validated());
    }

    /**
     * @return array<string, string|string[]>
     */
    private function validationErrors(FixtureFormRequest $form): array
    {
        try {
            $form->validate();
            self::fail('Expected MiddagValidationException');
        } catch (MiddagValidationException $middagValidationException) {
            return $middagValidationException->errors();
        }
    }

    /**
     * @param array<string, mixed> $body
     */
    private function request(array $body): Request
    {
        return Request::create('/x', 'POST', $body);
    }

    private function jsonRequest(string $content): Request
    {
        return Request::create('/x', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], $content);
    }
}

final class FixtureFormRequest extends AbstractFormRequest
{
    /**
     * @param array<string, array<Constraint>|Constraint> $ruleset
     */
    public function __construct(Request $request, private readonly array $ruleset)
    {
        $this->initialize($request);
        $this->useValidator(RequestSerializerDefinitions::createValidator(), new ViolationKeyMap());
    }

    public function rules(): array
    {
        return $this->ruleset;
    }
}
