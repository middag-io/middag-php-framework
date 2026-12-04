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

use ArrayObject;
use Middag\Framework\Http\Attribute\Auth;
use Middag\Framework\Http\Auth\SessionAuthenticator;
use Middag\Framework\Http\Controller\AbstractController;
use Middag\Framework\Http\HttpKernelFactory;
use Middag\Framework\Http\Session\ArraySession;
use Middag\Framework\Tests\Http\Support\KernelHarness;
use Middag\Framework\Tests\Http\Support\StubAuthenticator;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsTargetedValueResolver;
use Symfony\Component\HttpKernel\Attribute\ValueResolver;
use Symfony\Component\HttpKernel\Controller\ValueResolverInterface;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * The adapter's extension point on the kernel factory: a host adapter plugs in
 * through the tags of the container and nothing else. A `kernel.controller`
 * listener registered with `kernel.event_listener` runs at its declared
 * priority, and after the access gate when it sits below 64; a value resolver
 * registered with `controller.argument_value_resolver` supplies an argument
 * of its own type, and neither the listener nor the resolver runs for a request
 * the gate refused. The adapter does not reimplement the gate's order.
 *
 * @internal
 */
#[CoversClass(HttpKernelFactory::class)]
final class AdapterExtensionPointTest extends TestCase
{
    #[Test]
    public function aTaggedListenerRunsAtItsPriorityAndAfterTheGate(): void
    {
        $trace = new ArrayObject();

        $response = $this->send('/open', true, $trace);

        self::assertSame(200, $response->getStatusCode());
        // 63 and 30 are below the gate (128) and the route middleware (64);
        // 200 is above the gate: the order is the declared priority.
        self::assertSame(['above-gate', 'adapter-63', 'adapter-30'], $trace->getArrayCopy());
    }

    #[Test]
    public function aListenerBelowTheGateDoesNotRunForARefusedRequest(): void
    {
        $trace = new ArrayObject();

        $response = $this->send('/secret', false, $trace);

        self::assertSame(401, $response->getStatusCode());
        self::assertSame(['above-gate'], $trace->getArrayCopy());
    }

    #[Test]
    public function aTaggedValueResolverSuppliesAnArgumentOfItsType(): void
    {
        $response = $this->send('/with-context', true, new ArrayObject());

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['platform' => 'adapter-context'], json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR));
    }

    #[Test]
    public function aTaggedValueResolverDoesNotRunForARefusedRequest(): void
    {
        $resolved = new ArrayObject();

        $response = $this->send('/secret-with-context', false, new ArrayObject(), $resolved);

        self::assertSame(401, $response->getStatusCode());
        self::assertSame([], $resolved->getArrayCopy(), 'a refused request never resolves the arguments');
    }

    #[Test]
    public function anAutoconfiguredTargetedValueResolverRunsOnlyForTheArgumentThatNamesIt(): void
    {
        $harness = KernelHarness::create()
            ->controller(AdapterProbe::class)
            ->route('plain_query', '/plain-query', [AdapterProbe::class, 'plainQuery'], ['GET'])
            ->route('targeted', '/targeted', [AdapterProbe::class, 'targeted'], ['GET'])
            ->authenticator(new StubAuthenticator(true))
            ->build(static function (ContainerBuilder $container): void {
                $container->register(MagicTargetedResolver::class, MagicTargetedResolver::class)
                    ->setAutoconfigured(true);
            });

        $plain = $harness->handle((new ServerRequest('GET', '/plain-query'))->withHeader('Accept', 'application/json'));
        self::assertSame(200, $plain->getStatusCode());
        self::assertSame(['q' => 'default'], json_decode((string) $plain->getBody(), true, 512, JSON_THROW_ON_ERROR), 'the targeted resolver never runs as a generic one');

        $targeted = $harness->handle((new ServerRequest('GET', '/targeted'))->withHeader('Accept', 'application/json'));
        self::assertSame(200, $targeted->getStatusCode());
        self::assertSame(['q' => 'MAGIC'], json_decode((string) $targeted->getBody(), true, 512, JSON_THROW_ON_ERROR));
    }

    /**
     * @param ArrayObject<int, string> $trace
     * @param ArrayObject<int, string> $resolved
     */
    private function send(string $path, bool $loggedIn, ArrayObject $trace, ?ArrayObject $resolved = null): ResponseInterface
    {
        $session = new ArraySession();
        $authenticator = new SessionAuthenticator($session);

        if ($loggedIn) {
            $authenticator->login(7);
        }

        $resolved ??= new ArrayObject();

        return KernelHarness::create()
            ->controller(AdapterProbe::class)
            ->route('open', '/open', [AdapterProbe::class, 'open'], ['GET'])
            ->route('secret', '/secret', [AdapterProbe::class, 'secret'], ['GET'])
            ->route('with_context', '/with-context', [AdapterProbe::class, 'withContext'], ['GET'])
            ->route('secret_with_context', '/secret-with-context', [AdapterProbe::class, 'secretWithContext'], ['GET'])
            ->authenticator($authenticator)
            ->build(static function (ContainerBuilder $container) use ($trace, $resolved): void {
                // What an adapter registers: listeners by tag, resolvers by tag.
                foreach ([['above-gate', 200], ['adapter-63', 63], ['adapter-30', 30]] as [$label, $priority]) {
                    $container->register('adapter.listener.' . $label, AdapterListener::class)
                        ->setArguments([$label, $trace])
                        ->addTag('kernel.event_listener', ['event' => KernelEvents::CONTROLLER, 'method' => 'record', 'priority' => $priority]);
                }

                $container->register(AdapterContextResolver::class, AdapterContextResolver::class)
                    ->setArguments([$resolved])
                    ->addTag('controller.argument_value_resolver', ['priority' => 150]);
            })
            ->handle((new ServerRequest('GET', $path))->withHeader('Accept', 'application/json'));
    }
}

/**
 * @internal
 */
final readonly class AdapterListener
{
    /**
     * @param ArrayObject<int, string> $trace
     */
    public function __construct(private string $label, private ArrayObject $trace) {}

    public function record(ControllerEvent $event): void
    {
        $this->trace->append($this->label);
    }
}

/**
 * @internal
 */
final class AdapterContext
{
    public string $platform = 'adapter-context';
}

/**
 * @internal
 */
final readonly class AdapterContextResolver implements ValueResolverInterface
{
    /**
     * @param ArrayObject<int, string> $resolved
     */
    public function __construct(private ArrayObject $resolved) {}

    public function resolve(Request $request, ArgumentMetadata $argument): iterable
    {
        if (AdapterContext::class !== $argument->getType()) {
            return [];
        }

        $this->resolved->append($argument->getName());

        return [new AdapterContext()];
    }
}

/**
 * @internal
 */
#[AsTargetedValueResolver('magic')]
final readonly class MagicTargetedResolver implements ValueResolverInterface
{
    public function resolve(Request $request, ArgumentMetadata $argument): iterable
    {
        return ['MAGIC'];
    }
}

/**
 * @internal
 */
final class AdapterProbe extends AbstractController
{
    public function plainQuery(string $q = 'default'): JsonResponse
    {
        return new JsonResponse(['q' => $q]);
    }

    public function targeted(#[ValueResolver('magic')] string $q): JsonResponse
    {
        return new JsonResponse(['q' => $q]);
    }

    public function open(): JsonResponse
    {
        return new JsonResponse(['ok' => true]);
    }

    #[Auth(login: true)]
    public function secret(): JsonResponse
    {
        return new JsonResponse(['ok' => true]);
    }

    public function withContext(AdapterContext $context): JsonResponse
    {
        return new JsonResponse(['platform' => $context->platform]);
    }

    #[Auth(login: true)]
    public function secretWithContext(AdapterContext $context): JsonResponse
    {
        return new JsonResponse(['platform' => $context->platform]);
    }
}
