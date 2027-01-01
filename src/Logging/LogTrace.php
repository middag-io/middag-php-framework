<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Logging;

use Closure;
use Middag\Framework\Bus\Contract\UserContextResolverInterface;
use Middag\Framework\Logging\Processor\TraceProcessor;
use Middag\Framework\Observability\RequestId;
use Throwable;

/**
 * What every line of the log carries, besides what the code wrote: the id of the
 * request, the version and the environment of the application, and the fixed name
 * of the event. {@see TraceLogger} and {@see TraceProcessor} write it.
 *
 * The application says the version and the environment: the parameters
 * `middag.version` and `middag.environment` of the container. With none, the
 * line says `unknown`, and never `prod`.
 *
 * With the user context, the line also says who acted, as `actorId`, and, when
 * somebody acts as another person, in whose name, as `onBehalfOfId`. They are the
 * ids of the application, never a name: a text that does not look like an id is
 * left out. Where nobody is known to act, the two are absent. A resolver that
 * fails, or that writes to the log while it is asked, costs only these two fields.
 *
 * @api
 */
final class LogTrace
{
    /** The parameter with the version of the application. */
    public const string VERSION_PARAMETER = 'middag.version';

    /** The parameter with the environment, under the name that the application gives it. */
    public const string ENVIRONMENT_PARAMETER = 'middag.environment';

    public const string UNKNOWN = 'unknown';

    /** The event of a line whose message is a sentence, and not a name. */
    public const string TEXT_EVENT = 'library_message';

    /** A name that nobody has to fill in, so all the lines of one event are found by it. */
    private const string EVENT = '/^[a-z][a-z0-9]*(?:_[a-z0-9]+)*$/D';

    /** What an id may be: enough for a UUID, and no e-mail, no name of a person with a space and no second line. */
    private const string ID = '/^[A-Za-z0-9._:-]{1,64}$/D';

    private bool $asking = false;

    /**
     * @param null|Closure(): UserContextResolverInterface|UserContextResolverInterface $userContext a closure is called at the first line that needs it: the resolver can itself need the logger
     */
    public function __construct(
        private readonly RequestId $requestId,
        private readonly string $version = self::UNKNOWN,
        private readonly string $environment = self::UNKNOWN,
        private readonly Closure|UserContextResolverInterface|null $userContext = null,
    ) {}

    /**
     * The event is the message, when it is a name in `snake_case`, or the field
     * `event` when that is one.
     *
     * @param array<array-key, mixed> $context the fields of the line
     *
     * @return array{requestId: null|string, externalRequestId?: string, version: string, environment: string, event: string, actorId?: int|string, onBehalfOfId?: int|string}
     */
    public function of(string $message, array $context = []): array
    {
        $external = $this->requestId->external();

        return ['requestId' => $this->requestId->current()]
            + ($external === null ? [] : ['externalRequestId' => $external])
            + [
                'version' => $this->version,
                'environment' => $this->environment,
                'event' => $this->event($message, $context['event'] ?? null),
            ]
            + $this->who();
    }

    /**
     * The fields of the code, without the ones that have a name of the trace: a
     * line has one version, and it is the one of the application. `event` leaves
     * only when it is the name of the line, which the trace has.
     *
     * @param array<array-key, mixed> $context
     *
     * @return array<array-key, mixed>
     *
     * @internal
     */
    public static function withoutItsNames(string $message, array $context): array
    {
        unset($context['level'], $context['requestId'], $context['version'], $context['environment']);

        if (!self::isEvent($message) && self::isEvent($context['event'] ?? null)) {
            unset($context['event']);
        }

        return $context;
    }

    /**
     * Whether a message is a fixed name, and not a sentence.
     *
     * @phpstan-assert-if-true =string $name
     *
     * @internal
     */
    public static function isEvent(mixed $name): bool
    {
        return is_string($name) && strlen($name) <= 100 && preg_match(self::EVENT, $name) === 1;
    }

    /**
     * @return array{actorId?: int|string, onBehalfOfId?: int|string}
     */
    private function who(): array
    {
        if ($this->asking || $this->userContext === null) {
            return [];
        }

        $this->asking = true;

        try {
            $context = $this->userContext instanceof Closure ? ($this->userContext)() : $this->userContext;
            $userId = $context->getCurrentUserId();
            $impersonation = $userId === null ? null : $context->getImpersonation();

            return array_filter([
                'actorId' => $impersonation === null ? $userId : $impersonation->actorId,
                'onBehalfOfId' => $impersonation === null ? null : $userId,
            ], static fn (int|string|null $id): bool => is_int($id) || (is_string($id) && preg_match(self::ID, $id) === 1));
        } catch (Throwable) {
            return [];
        } finally {
            $this->asking = false;
        }
    }

    private function event(string $message, mixed $field): string
    {
        foreach ([$message, $field] as $name) {
            if (self::isEvent($name)) {
                return $name;
            }
        }

        return self::TEXT_EVENT;
    }
}
