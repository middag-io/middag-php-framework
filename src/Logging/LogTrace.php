<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Logging;

use Middag\Framework\Logging\Processor\TraceProcessor;
use Middag\Framework\Observability\RequestId;

/**
 * What every line of the log carries, besides what the code wrote: the id of the
 * request, the version and the environment of the application, and the fixed name
 * of the event. {@see TraceLogger} and {@see TraceProcessor} write it.
 *
 * The application says the version and the environment: the parameters
 * `middag.version` and `middag.environment` of the container. With none, the
 * line says `unknown`, and never `prod`.
 *
 * @api
 */
final readonly class LogTrace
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

    public function __construct(
        private RequestId $requestId,
        private string $version = self::UNKNOWN,
        private string $environment = self::UNKNOWN,
    ) {}

    /**
     * The event is the message, when it is a name in `snake_case`, or the field
     * `event` when that is one.
     *
     * @param array<array-key, mixed> $context the fields of the line
     *
     * @return array{requestId: null|string, externalRequestId?: string, version: string, environment: string, event: string}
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
            ];
    }

    private function event(string $message, mixed $field): string
    {
        foreach ([$message, $field] as $name) {
            if (is_string($name) && strlen($name) <= 100 && preg_match(self::EVENT, $name) === 1) {
                return $name;
            }
        }

        return self::TEXT_EVENT;
    }
}
