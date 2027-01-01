<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Observability;

use Closure;
use LogicException;
use Middag\Framework\Observability\Contract\ErrorReporterInterface;
use Sentry\ClientInterface;
use Sentry\Dsn;
use Sentry\SentrySdk;
use Throwable;

use function Sentry\captureException;

/**
 * Sentry-backed {@see ErrorReporterInterface} (requires `sentry/sentry` 4 or 5, see
 * the composer `suggest` — the SDK is NOT a framework dependency; this class
 * only loads when the consumer installs it and binds this reporter).
 *
 * Thin by design: the host initialises the SDK (`\Sentry\init()` with DSN,
 * environment, release) — this class only forwards the throwable and attaches
 * the structured context to the event scope. When the SDK was never
 * initialised, Sentry's capture functions are a no-op, so binding this
 * reporter without a DSN is harmless (mirrors the never-throw contract).
 * Binding it without `sentry/sentry` installed is a composition error: the
 * constructor throws, instead of every report vanishing in silence.
 *
 * @api
 */
final readonly class SentryErrorReporter implements ErrorReporterInterface
{
    /** @var Closure(callable(object): void): mixed runs the callable with a scope of its own */
    private Closure $withScope;

    /**
     * @throws LogicException when `sentry/sentry` is not installed
     */
    public function __construct()
    {
        // Sentry 5 has the first name, and Sentry 4 the second.
        $withScope = array_filter(['Sentry\withIsolationScope', 'Sentry\withScope'], is_callable(...));

        if (!\function_exists('Sentry\captureException')) {
            throw new LogicException('SentryErrorReporter needs sentry/sentry; run "composer require sentry/sentry".');
        }

        $this->withScope = reset($withScope)(...);
    }

    /**
     * Whether what is reported gets anywhere: `Sentry\init()` ran, and there is a DSN.
     */
    public function hasDestination(): bool
    {
        /** @var string $getClient of Sentry 5, which has no hub */
        $getClient = 'Sentry\getClient';

        /** @var string $getHub of Sentry 4 */
        $getHub = SentrySdk::class . '::getCurrentHub';
        $client = match (true) {
            is_callable($getClient) => $getClient(),
            is_callable($getHub) => $getHub()->getClient(),
            default => null,
        };

        return $client instanceof ClientInterface && $client->getOptions()->getDsn() instanceof Dsn;
    }

    public function report(Throwable $throwable, array $context = []): void
    {
        try {
            ($this->withScope)(static function (object $scope) use ($throwable, $context): void {
                foreach ($context as $key => $value) {
                    $scope->setContext($key, \is_array($value) ? $value : ['value' => $value]);
                }
                captureException($throwable);
            });
        } catch (Throwable) {
            // Never let telemetry take the request down.
        }
    }
}
