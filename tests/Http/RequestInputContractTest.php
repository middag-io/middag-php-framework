<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Http;

use DateTimeZone;
use Middag\Framework\Http\HttpKernelFactory;
use Middag\Framework\Http\Request\RequestPayload;
use Middag\Framework\Shared\Contract\InputTimeZoneProviderInterface;
use Middag\Framework\Tests\Http\Fixture\RequestInput\FixedInputTimeZone;
use Middag\Framework\Tests\Http\Fixture\RequestInput\RequestSerializerProbe;
use Middag\Framework\Tests\Http\Fixture\RequestInput\SignupDto;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpFoundation\Exception\JsonException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Serializer\Encoder\DecoderInterface;
use Symfony\Component\Serializer\Exception\NotNormalizableValueException;
use Symfony\Component\Serializer\Exception\PartialDenormalizationException;
use Symfony\Component\Serializer\Normalizer\DateTimeNormalizer;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Serializer\SerializerInterface;

/**
 * The two pieces a host adapter's own argument resolver may use (API-STABILITY.md,
 * "Input for a host adapter's own argument resolver"): `RequestPayload::extract()`
 * and the service id `middag.request_serializer`. Every assertion goes through
 * the public id and the public method, never through the `@internal` classes
 * that build them.
 *
 * @internal
 */
#[CoversClass(RequestPayload::class)]
final class RequestInputContractTest extends TestCase
{
    private const string SERIALIZER_ID = 'middag.request_serializer';

    #[Test]
    public function extractMergesQueryAndBodyWithTheBodyWinning(): void
    {
        $request = Request::create('/x?page=2&name=query', 'POST', ['name' => 'body', 'role' => 'admin']);

        self::assertSame(['name' => 'body', 'role' => 'admin', 'page' => '2'], RequestPayload::extract($request));
    }

    #[Test]
    public function extractTrimsAndTurnsEmptyStringsIntoNullInNestedArrays(): void
    {
        $request = Request::create('/x', 'POST', [
            'title' => "  Printer down \u{00A0}",
            'note' => '   ',
            'tags' => [' a ', ''],
            'password' => ' secret ',
        ]);

        self::assertSame([
            'title' => 'Printer down',
            'note' => null,
            'tags' => ['a', null],
            'password' => ' secret ',
        ], RequestPayload::extract($request));
    }

    #[Test]
    public function extractLeavesTheTrimExceptKeysByDottedPathAndWildcard(): void
    {
        $request = Request::create('/x', 'POST', ['user' => ['pin' => ' 12 ', 'name' => ' Ana '], 'keys' => [' k1 ']]);

        self::assertSame(
            ['user' => ['pin' => ' 12 ', 'name' => 'Ana'], 'keys' => [' k1 ']],
            RequestPayload::extract($request, ['user.pin', 'keys.*']),
        );
    }

    #[Test]
    public function theDefaultTrimExceptListIsLaravels(): void
    {
        self::assertSame(['current_password', 'password', 'password_confirmation'], RequestPayload::DEFAULT_TRIM_EXCEPT);
    }

    #[Test]
    public function extractReadsAJsonBody(): void
    {
        $request = Request::create('/x?page=1', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: '{"name":" Ana ","empty":""}');

        self::assertSame(['name' => 'Ana', 'empty' => null, 'page' => '1'], RequestPayload::extract($request));
    }

    #[Test]
    public function aMalformedJsonBodyIsAJsonException(): void
    {
        $request = Request::create('/x', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: '{"name":');

        $this->expectException(JsonException::class);

        RequestPayload::extract($request);
    }

    #[Test]
    public function aJsonBodyThatIsAScalarIsAJsonException(): void
    {
        $request = Request::create('/x', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: '"text"');

        $this->expectException(JsonException::class);

        RequestPayload::extract($request);
    }

    #[Test]
    public function onlyExtractIsPromisedAmongTheMethods(): void
    {
        $class = new ReflectionClass(RequestPayload::class);

        self::assertStringContainsString('@api', (string) $class->getDocComment());

        foreach (['merged', 'trim'] as $method) {
            self::assertStringContainsString('@internal', (string) $class->getMethod($method)->getDocComment(), $method);
        }

        self::assertStringNotContainsString('@internal', (string) $class->getMethod('extract')->getDocComment());
    }

    #[Test]
    public function theKernelRegistersTheSerializerUnderItsPublicId(): void
    {
        $container = new ContainerBuilder();
        HttpKernelFactory::register($container);

        self::assertTrue($container->has(self::SERIALIZER_ID));
    }

    #[Test]
    public function theSerializerByItsIdHonoursTheSymfonyInterfaces(): void
    {
        $serializer = $this->serializer();

        self::assertInstanceOf(SerializerInterface::class, $serializer);
        self::assertInstanceOf(DenormalizerInterface::class, $serializer);
        self::assertInstanceOf(DecoderInterface::class, $serializer);
    }

    #[Test]
    public function theSerializerMapsSnakeCaseAndSerializedNameAndAnIsoDate(): void
    {
        $serializer = $this->serializer();
        self::assertInstanceOf(DenormalizerInterface::class, $serializer);

        $dto = $serializer->denormalize(
            ['full_name' => 'Ana Lima', 'mail' => 'ana@example.org', 'seat_count' => 3, 'starts_on' => '2026-12-24'],
            SignupDto::class,
        );

        self::assertInstanceOf(SignupDto::class, $dto);
        self::assertSame('Ana Lima', $dto->fullName);
        self::assertSame('ana@example.org', $dto->emailAddress);
        self::assertSame(3, $dto->seatCount);
        self::assertSame('2026-12-24T00:00:00+00:00', $dto->startsOn?->format(DATE_ATOM));
    }

    #[Test]
    public function aCalendarDateIsMidnightInTheBoundInputTimeZone(): void
    {
        $serializer = $this->serializer(new DateTimeZone('America/Sao_Paulo'));
        self::assertInstanceOf(DenormalizerInterface::class, $serializer);

        $dto = $serializer->denormalize(['starts_on' => '2026-12-24'], SignupDto::class);

        self::assertInstanceOf(SignupDto::class, $dto);
        self::assertSame('2026-12-24T00:00:00-03:00', $dto->startsOn?->format(DATE_ATOM));
    }

    #[Test]
    public function aDateOutsideTheIsoGrammarIsRefusedByDefault(): void
    {
        $serializer = $this->serializer();
        self::assertInstanceOf(DenormalizerInterface::class, $serializer);

        $this->expectException(NotNormalizableValueException::class);

        $serializer->denormalize(['starts_on' => 'next monday'], SignupDto::class);
    }

    #[Test]
    public function aDatetimeFormatKeyInTheContextSelectsSymfonysParserEvenWhenNull(): void
    {
        $serializer = $this->serializer();
        self::assertInstanceOf(DenormalizerInterface::class, $serializer);

        $dto = $serializer->denormalize(['starts_on' => '24 December 2026'], SignupDto::class, null, [DateTimeNormalizer::FORMAT_KEY => null]);

        self::assertInstanceOf(SignupDto::class, $dto);
        self::assertSame('2026-12-24', $dto->startsOn?->format('Y-m-d'));
    }

    #[Test]
    public function thePropertyContextIsRead(): void
    {
        $serializer = $this->serializer();
        self::assertInstanceOf(DenormalizerInterface::class, $serializer);

        $dto = $serializer->denormalize(['ends_on' => '31/12/2026'], SignupDto::class);

        self::assertInstanceOf(SignupDto::class, $dto);
        self::assertSame('2026-12-31', $dto->endsOn?->format('Y-m-d'));
    }

    #[Test]
    public function theSerializerDecodesAJsonBody(): void
    {
        $serializer = $this->serializer();
        self::assertInstanceOf(SerializerInterface::class, $serializer);

        $dto = $serializer->deserialize('{"full_name":"Ana","mail":"a@example.org","seat_count":1}', SignupDto::class, 'json');

        self::assertInstanceOf(SignupDto::class, $dto);
        self::assertSame('Ana', $dto->fullName);
    }

    #[Test]
    public function theSerializerCollectsDenormalizationErrorsUnderThePropertyNames(): void
    {
        $serializer = $this->serializer();
        self::assertInstanceOf(DenormalizerInterface::class, $serializer);

        try {
            $serializer->denormalize(
                ['full_name' => 'Ana', 'seat_count' => 'many', 'starts_on' => 'tomorrow'],
                SignupDto::class,
                null,
                [DenormalizerInterface::COLLECT_DENORMALIZATION_ERRORS => true],
            );
            self::fail('a partial denormalization was expected');
        } catch (PartialDenormalizationException $partialDenormalizationException) {
            $errors = method_exists($partialDenormalizationException, 'getNotNormalizableValueErrors')
                ? $partialDenormalizationException->getNotNormalizableValueErrors()
                : $partialDenormalizationException->getErrors();
            $paths = array_map(static fn (object $error): ?string => method_exists($error, 'getPath') ? $error->getPath() : null, $errors);
            sort($paths);

            self::assertInstanceOf(SignupDto::class, $partialDenormalizationException->getData());
            self::assertSame(['seatCount', 'startsOn'], $paths);
        }
    }

    private function serializer(?DateTimeZone $inputTimeZone = null): object
    {
        $container = new ContainerBuilder();

        if ($inputTimeZone instanceof DateTimeZone) {
            $container->register(InputTimeZoneProviderInterface::class, FixedInputTimeZone::class)
                ->setArguments([$inputTimeZone->getName()]);
        }

        HttpKernelFactory::register($container);
        $container->register(RequestSerializerProbe::class, RequestSerializerProbe::class)
            ->setArguments([new Reference(self::SERIALIZER_ID)])
            ->setPublic(true);
        $container->compile();

        $probe = $container->get(RequestSerializerProbe::class);
        self::assertInstanceOf(RequestSerializerProbe::class, $probe);

        return $probe->serializer;
    }
}
