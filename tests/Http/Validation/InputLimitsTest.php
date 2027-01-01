<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http\Validation;

use Middag\Framework\Exception\MiddagValidationException;
use Middag\Framework\Http\Request\AbstractFormRequest;
use Middag\Framework\Http\Serializer\RequestSerializerDefinitions;
use Middag\Framework\Http\Validation\InputLimits;
use Middag\Framework\Http\Validation\MappedInputValidator;
use Middag\Framework\Tests\Http\Support\KernelHarness;
use Middag\Framework\Tests\Http\Validation\Fixture\LimitsDto;
use Middag\Framework\Tests\Http\Validation\Fixture\LimitsNotInForce;
use Middag\Framework\Tests\Http\Validation\Fixture\LimitsParent;
use Middag\Framework\Translation\Resolver\ViolationKeyMap;
use Nyholm\Psr7\ServerRequest;
use Nyholm\Psr7\Stream;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\ConstraintViolationInterface;

/**
 * A text and a list of a mapped input have a limit even when nobody wrote one.
 *
 * @internal
 */
#[CoversClass(InputLimits::class)]
#[CoversClass(MappedInputValidator::class)]
#[CoversClass(AbstractFormRequest::class)]
final class InputLimitsTest extends TestCase
{
    private const string LONG = 'validation.length.too_long';

    private const string MANY = 'validation.count.too_many';

    /**
     * @param array<string, mixed> $body
     */
    #[Test]
    #[DataProvider('accepted')]
    public function whatIsInsideTheLimitReachesTheAction(array $body): void
    {
        self::assertSame([], $this->json($body));
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function accepted(): iterable
    {
        // Two bytes each, so bytes would refuse it.
        yield 'a text of 10,000 characters' => [['full_title' => str_repeat('é', 10_000)]];

        yield 'a list of 1,000 items' => [['tags' => array_fill(0, 1_000, 'a')]];

        yield 'a longer limit of the property' => [['body' => str_repeat('a', 20_000)]];

        yield 'a limit inside another constraint' => [['inside' => str_repeat('a', 20_000)]];

        yield 'no limit' => [['free' => str_repeat('a', 300_000)]];

        yield 'a longer list' => [['many_tags' => array_fill(0, 1_500, 'a')]];

        yield 'a longer limit of each item' => [['long_tags' => [str_repeat('a', 20_000)]]];

        yield 'a longer limit of a key of a map' => [['address' => ['street' => str_repeat('a', 20_000)]]];

        yield 'an enum' => [['kind' => 'one']];

        yield 'a field that the object does not have' => [['other' => str_repeat('a', 10_001)]];
    }

    /**
     * @param array<string, mixed>  $body
     * @param array<string, string> $errors
     */
    #[Test]
    #[DataProvider('refused')]
    public function whatIsOverTheLimitIsAnErrorOfItsField(array $body, array $errors): void
    {
        self::assertSame($errors, $this->json($body));
    }

    /** @return iterable<string, array{array<string, mixed>, array<string, string>}> */
    public static function refused(): iterable
    {
        $text = str_repeat('é', 10_001);
        $list = array_fill(0, 1_001, 'a');

        yield 'a text' => [['full_title' => $text], ['full_title' => self::LONG]];

        yield 'a text whose rule says only the least' => [['short' => $text], ['short' => self::LONG]];

        yield 'a list' => [['tags' => $list], ['tags' => self::MANY]];

        yield 'an item of a list' => [['tags' => ['a', $text]], ['tags.1' => self::LONG]];

        yield 'an item of a list with a larger count' => [['many_tags' => ['a', $text]], ['many_tags.1' => self::LONG]];

        yield 'a list whose items say a limit' => [['long_tags' => $list], ['long_tags' => self::MANY]];

        yield 'a list in a list' => [['tags' => [['a'], $list]], ['tags.1' => self::MANY]];

        yield 'a text in a list in a list' => [['tags' => [[$text]]], ['tags.0.0' => self::LONG]];

        yield 'a map' => [['settings' => array_combine(range(10_000, 11_000), $list)], ['settings' => self::MANY]];

        yield 'a value of a map in a map' => [['settings' => ['mail' => ['footer' => $text]]], ['settings.mail.footer' => self::LONG]];

        yield 'the name of a key of a map' => [['settings' => [$text => 'a']], ['settings' => self::LONG]];

        yield 'a key that the map does not declare' => [['address' => ['street' => 'a', 'note' => $text]], ['address.note' => self::LONG]];

        yield 'an object in the object' => [['child' => ['full_title' => $text]], ['child.full_title' => self::LONG]];

        yield 'two fields, all at once' => [['full_title' => $text, 'tags' => $list], ['full_title' => self::LONG, 'tags' => self::MANY]];
    }

    #[Test]
    public function theLimitIsToldBesideTheOtherErrorsAndAValueOverItIsReportedAlone(): void
    {
        self::assertSame(
            ['short' => 'validation.length.too_short', 'full_title' => self::LONG],
            $this->json(['full_title' => str_repeat('a', 10_001), 'short' => 'a']),
        );
        self::assertSame(['body' => self::LONG], $this->json(['body' => str_repeat('a', 20_001)]));
    }

    #[Test]
    public function aValueOfTheWrongTypeDoesNotHideTheLimit(): void
    {
        self::assertSame(
            ['full_title' => self::LONG, 'tags' => 'validation.invalid_type'],
            $this->json(['tags' => 'a', 'full_title' => str_repeat('a', 10_001)]),
        );
    }

    #[Test]
    public function aFormAndAQueryStringHaveTheSameLimits(): void
    {
        $text = str_repeat('a', 10_001);
        $form = (new ServerRequest('POST', '/input'))
            ->withHeader('Accept', 'application/json')
            ->withHeader('Content-Type', 'application/x-www-form-urlencoded')
            ->withParsedBody(['full_title' => $text]);
        $query = (new ServerRequest('GET', '/query?full_title=' . $text))
            ->withHeader('Accept', 'application/json')
            ->withQueryParams(['full_title' => $text]);

        self::assertSame(['full_title' => self::LONG], $this->send($form));
        // The status is the one that Symfony gives to a query string.
        self::assertSame(404, $this->harness()->handle($query)->getStatusCode());
    }

    #[Test]
    public function theListOfTheWholeBodyHasTheLimitToo(): void
    {
        $item = ['full_title' => 'a'];

        self::assertSame([], $this->send($this->request('/list', array_fill(0, 1_000, $item))));
        self::assertSame(['_' => self::MANY], $this->send($this->request('/list', array_fill(0, 1_001, $item))));
    }

    #[Test]
    public function theAnswerDoesNotRepeatWhatWasSentAndHasAnEnd(): void
    {
        $response = $this->harness()->handle($this->request('/input', ['tags' => array_fill(0, 60, str_repeat('z', 10_001))]));
        $body = (string) $response->getBody();

        self::assertSame(422, $response->getStatusCode());
        self::assertStringNotContainsString('zz', $body);
        self::assertCount(50, json_decode($body, true, 512, JSON_THROW_ON_ERROR)['errors']);
    }

    #[Test]
    public function aFormRequestHasTheLimitsInWhatItDeclares(): void
    {
        $text = str_repeat('a', 10_001);

        self::assertSame([], $this->formRequest(['title' => 'a', 'other' => $text, 'address' => ['city' => 'Rio', 'other' => $text]]));
        self::assertSame([], $this->formRequest(['title' => 'a', 'body' => $text]));
        self::assertSame(['title'], $this->formRequest(['title' => $text]));
        self::assertSame(['tags'], $this->formRequest(['title' => 'a', 'tags' => array_fill(0, 1_001, 'a')]));
        self::assertSame(['address.city'], $this->formRequest(['title' => 'a', 'address' => ['city' => $text]]));
    }

    /**
     * @param list<string> $errors
     */
    #[Test]
    #[DataProvider('notInForce')]
    public function aLimitThatDoesNotRunLeavesTheDefaultOne(LimitsNotInForce $input, array $errors): void
    {
        self::assertSame($errors, $this->paths($input));
    }

    /** @return iterable<string, array{LimitsNotInForce, list<string>}> */
    public static function notInForce(): iterable
    {
        $text = str_repeat('a', 10_001);

        yield 'a group that does not run' => [new LimitsNotInForce(grouped: $text), ['grouped']];

        yield 'a condition that is false' => [new LimitsNotInForce(conditional: $text), ['conditional']];

        yield 'another way to be right' => [new LimitsNotInForce(alternative: $text), ['alternative']];

        yield 'a list, in a group that does not run' => [new LimitsNotInForce(groupedTags: array_fill(0, 1_001, 'a')), ['groupedTags']];

        yield 'inside the default one' => [new LimitsNotInForce(grouped: str_repeat('a', 10_000)), []];
    }

    #[Test]
    public function theRulesDoNotReadWhatIsOverTheLimit(): void
    {
        LimitsNotInForce::$runs = 0;

        // The other fields are checked, in the object and in a list of objects.
        self::assertSame(['name', 'checked'], $this->paths(new LimitsNotInForce(checked: array_fill(0, 1_001, 'a'), name: '')));
        self::assertSame(['[0].name', '[1].name', '[0].checked'], $this->paths([
            new LimitsNotInForce(checked: array_fill(0, 1_001, 'a'), name: ''),
            new LimitsNotInForce(name: ''),
        ]));
        self::assertSame(0, LimitsNotInForce::$runs);

        $this->paths(new LimitsNotInForce(checked: ['a', 'b']));
        self::assertSame(2, LimitsNotInForce::$runs);

        $ran = 0;
        $request = $this->form(['tags' => new Assert\All([new Assert\Callback(static function () use (&$ran): void {
            ++$ran;
        })])], ['tags' => array_fill(0, 1_001, 'a')]);

        try {
            $request->validate();
            self::fail('The list is over the limit.');
        } catch (MiddagValidationException $exception) {
            self::assertSame(['tags'], array_keys($exception->errors()));
        }

        self::assertSame(0, $ran);
    }

    #[Test]
    public function objectsThatPointToEachOtherAreReadOnce(): void
    {
        $one = new LimitsNotInForce(grouped: str_repeat('a', 10_001));
        $two = new LimitsNotInForce();
        $one->others = [$two, $two];
        $two->others = [$one];

        self::assertSame(['grouped'], $this->paths($one));
    }

    #[Test]
    public function aPrivatePropertyOfAParentIsReadAndOneWithNoValueIsNot(): void
    {
        $input = new class(str_repeat('a', 10_001)) extends LimitsParent {
            public string $later;
        };

        self::assertSame(['hidden'], $this->paths($input));
    }

    #[Test]
    public function anObjectThatTheApplicationChecksByItselfHasOnlyItsOwnLimits(): void
    {
        self::assertCount(0, RequestSerializerDefinitions::createValidator()->validate(new LimitsDto(fullTitle: str_repeat('a', 10_001))));
    }

    /**
     * @return list<string> where each error is
     */
    private function paths(mixed $input): array
    {
        $violations = (new MappedInputValidator(RequestSerializerDefinitions::createValidator()))->validate($input);

        return array_map(static fn (ConstraintViolationInterface $violation): string => $violation->getPropertyPath(), array_values(iterator_to_array($violations)));
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, string>
     */
    private function json(array $body): array
    {
        return $this->send($this->request('/input', $body));
    }

    /**
     * @param array<array-key, mixed> $body
     */
    private function request(string $path, array $body): ServerRequest
    {
        return (new ServerRequest('POST', $path))
            ->withHeader('Accept', 'application/json')
            ->withHeader('Content-Type', 'application/json')
            ->withBody(Stream::create(json_encode($body, JSON_THROW_ON_ERROR)));
    }

    /**
     * @return array<string, string> the key of each error, by field
     */
    private function send(ServerRequest $request): array
    {
        $response = $this->harness()->handle($request);
        $body = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertSame(($body['errors'] ?? []) === [] ? 200 : 422, $response->getStatusCode());

        return array_map(static fn (array $error): string => $error['key'], $body['errors'] ?? []);
    }

    private function harness(): KernelHarness
    {
        return KernelHarness::create()
            ->route('input', '/input', static fn (#[MapRequestPayload] LimitsDto $input): Response => new Response('{}'), ['POST'])
            ->route('list', '/list', static fn (#[MapRequestPayload(type: LimitsDto::class)] array $input): Response => new Response('{}'), ['POST'])
            ->route('query', '/query', static fn (#[MapQueryString] LimitsDto $input): Response => new Response('{}'), ['GET']);
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return list<string>
     */
    private function formRequest(array $input): array
    {
        $request = $this->form([
            'title' => new Assert\NotBlank(),
            'body' => new Assert\Optional([new Assert\Length(max: 20_000)]),
            'tags' => new Assert\Optional([new Assert\Type('array')]),
            'address' => new Assert\Optional([new Assert\Collection(fields: ['city' => new Assert\Type('string')], allowExtraFields: true)]),
        ], $input);

        try {
            $request->validate();
        } catch (MiddagValidationException $exception) {
            return array_keys($exception->errors());
        }

        return [];
    }

    /**
     * @param array<string, Constraint> $rules
     * @param array<string, mixed>      $input
     */
    private function form(array $rules, array $input): AbstractFormRequest
    {
        $request = new class($rules) extends AbstractFormRequest {
            /**
             * @param array<string, Constraint> $rules
             */
            public function __construct(private readonly array $rules) {}

            public function rules(): array
            {
                return $this->rules;
            }
        };
        $request->useValidator(RequestSerializerDefinitions::createValidator(), new ViolationKeyMap());
        $request->initialize(Request::create('/', 'POST', $input));

        return $request;
    }
}
