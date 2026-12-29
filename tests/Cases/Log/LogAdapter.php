<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Log;

use LogicException;
use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Logging\LoggerFactory;
use Middag\Framework\Logging\LogTrace;
use Middag\Framework\Logging\NullActorResolver;
use Middag\Framework\Logging\NullOriginResolver;
use Middag\Framework\Logging\Redactor\DefaultSecretRedactor;
use Middag\Framework\Logging\UnreadableValue;
use Middag\Framework\Observability\RequestId;
use Middag\Framework\Runtime\NoAuthenticator;
use Middag\Framework\Tests\Cases\Applications;
use Middag\Framework\Tests\Cases\Log\App\src\Line;
use Middag\Framework\Tests\Cases\RunningApplication;
use Middag\Framework\Tests\Cases\TemporaryProject;
use stdClass;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Throwable;

/**
 * Writes the line of a step with the logger of the library, and reads back the
 * line that the library wrote. It hides nothing, cuts nothing and adds no field.
 *
 * Two ways in: the default logger that a service of a standalone application
 * receives, and a channel of {@see LoggerFactory}, which a host uses.
 */
final class LogAdapter
{
    public const string APPLICATION = 'application';

    public const string CHANNEL = 'channel';

    /** The words of the library, and the ones of the cases. */
    private const array MARKS = [DefaultSecretRedactor::REDACTED => '[redacted]', UnreadableValue::MARKER => '[unreadable]'];

    private int $step = 0;

    /** @var array<string, RunningApplication> by the configuration of the log */
    private array $applications = [];

    /** @var array<string, array{RequestId, LoggerFactory}> by the folder of the log */
    private array $channels = [];

    /** @var list<TemporaryProject> */
    private array $copies = [];

    /** @param array<string, mixed> $suite */
    public function __construct(private readonly array $suite, private readonly string $path, private readonly TemporaryProject $project) {}

    public function __destruct()
    {
        array_map(static fn (TemporaryProject $copy) => $copy->remove(), $this->copies);
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function write(array $step): array
    {
        Line::$names = $step['also'] ?? [];
        Line::$shapes = array_map(static fn (string $shape): string => "~{$shape}~", $step['shapes'] ?? []);
        Line::$level = $step['level'] === 'warn' ? 'warning' : $step['level'];
        Line::$message = $step['event'] ?? $step['text'];
        Line::$fields = $this->fields($step);
        Line::$request = $step['request'] ?? null;
        Line::$reached = false;
        Line::$written = '';

        Line::$broken = ($step['output'] ?? '') === 'broken';
        $line = $this->path === self::CHANNEL ? $this->channel() : $this->application();

        if (!Line::$reached) {
            throw new LogicException('The service did not reach the log: ' . @file_get_contents(Line::$file));
        }

        return ['written' => $line !== '', 'broke' => !Line::$wentOn] + ($line === '' ? [] : $this->read($line));
    }

    /** The steps of a case with the same configuration are of the same application, one after the other. */
    private function application(): string
    {
        Line::$file = $this->project->directory . '/application-' . ++$this->step . '.log';
        $before = ini_set('error_log', Line::$file);

        try {
            $console = ($this->applications[$this->configuration()] ??= $this->start())->console();
            $console->setAutoExit(false);
            $console->run(new ArrayInput(['command' => 'write']), new NullOutput());
        } finally {
            ini_set('error_log', (string) $before);
        }

        // One line of the step; the start of the application writes its own.
        $lines = array_filter(explode("\n", Line::$written), static fn (string $line): bool => str_contains($line, ' app.') && !str_contains($line, 'middag.'));

        return (string) end($lines);
    }

    private function start(): RunningApplication
    {
        $this->copies[] = $copy = TemporaryProject::from(__DIR__ . '/App');

        return Applications::start(
            projectDir: $copy->directory,
            debug: false,
            authenticator: NoAuthenticator::None,
            accessDefault: AccessDefault::Public,
            environment: $this->suite['environment'],
            trustedHosts: ['^localhost$'],
            rateLimit: null,
            version: $this->suite['version'],
        );
    }

    /** As the application: one factory for the steps with the same configuration, and one id that changes. */
    private function channel(): string
    {
        $folder = $this->project->directory . '/channel-' . hash('xxh128', $this->configuration());

        if (!isset($this->channels[$folder])) {
            // Broken: the folder of the log is a file.
            Line::$broken ? touch($folder) : mkdir($folder);
            $id = new RequestId();
            $this->channels[$folder] = [$id, new LoggerFactory(
                $folder,
                new NullActorResolver(),
                new NullOriginResolver(),
                redactor: new DefaultSecretRedactor(Line::$names, Line::$shapes),
                trace: new LogTrace($id, $this->suite['version'], $this->suite['environment']),
            )];
        }

        [$requestId, $factory] = $this->channels[$folder];
        $requestId->set(Line::$request);
        Line::$file = $folder . '.log';
        $before = ini_set('error_log', Line::$file);
        $written = strlen($this->contents($folder));

        try {
            Line::write($factory->forChannel());
        } catch (Throwable) {
            // Line::$wentOn says that who wrote received the error.
        } finally {
            ini_set('error_log', (string) $before);
        }

        return rtrim(substr($this->contents($folder), $written));
    }

    private function contents(string $folder): string
    {
        return implode('', array_map(static fn (string $file): string => (string) file_get_contents($file), glob($folder . '/*/*/*.log') ?: []));
    }

    private function configuration(): string
    {
        return json_encode([Line::$names, Line::$shapes, Line::$broken], JSON_THROW_ON_ERROR);
    }

    /**
     * The values that the case describes.
     *
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    private function fields(array $step): array
    {
        $fields = $step['fields'];

        if ($step['expand'] ?? false) {
            $fields = array_map(static fn (array $field): array|string => isset($field['list'])
                ? array_fill(0, $field['times'], $field['list'])
                : str_repeat($field['repeat'], $field['times']) . ($field['then'] ?? ''), $fields);
        }

        if (isset($step['error'])) {
            $cause = $step['error']['cause'];
            $fields['exception'] = new PaymentError($step['error']['message'], $step['error']['code'], new HttpError($cause['message']));
        }

        if (($step['odd'] ?? '') === 'circular') {
            $fields['odd'] = new stdClass();
            $fields['odd']->self = $fields['odd'];
        }

        if (($step['odd'] ?? '') === 'breaks') {
            $fields['odd'] = new BreaksWhenRead();
        }

        return $fields;
    }

    /** @return array<string, mixed> */
    private function read(string $line): array
    {
        // A mark at the end of the message is not a list of fields.
        $shape = $this->path === self::CHANNEL
            ? '/^\[[^\]]+\] \[[^\]]*\] \[[^\]]*\] (?<level>[A-Z]+): (?<message>.*?)(?<fields>\{.*\}|\[(?!(?:redacted|unreadable)\]).*\])? (?<trace>\{"requestId".*\})$/s'
            : '/^\[[^\]]+\] (?:\[[^\]]+\] )?app\.(?<level>[A-Z]+): (?<message>.*?) (?<fields>\{".*) \[\]$/s';

        if (preg_match($shape, strtr($line, self::MARKS), $match) !== 1) {
            throw new LogicException("The line cannot be read: {$line}");
        }

        $fields = json_decode($match['fields'] === '' ? '[]' : $match['fields'], true, 512, JSON_THROW_ON_ERROR);
        $trace = $this->path === self::CHANNEL ? json_decode($match['trace'], true, 512, JSON_THROW_ON_ERROR) : $fields['_trace'];
        unset($fields['_trace']);

        if (is_string($fields['exception'] ?? null)) {
            $fields['error'] = $this->error($fields['exception']);
            unset($fields['exception']);
        }

        return [
            'level' => $match['level'] === 'WARNING' ? 'warn' : strtolower($match['level']),
            'message' => $match['message'],
            'fields' => $fields,
        ] + $trace;
    }

    /**
     * Monolog writes an error and its causes in one text.
     *
     * @return null|array<string, mixed>
     */
    private function error(string $text): ?array
    {
        preg_match_all('/\[object\] \((?<name>[\w\\\]+)\(code: (?<code>[^)]*)\): (?<message>.*?) at \S+:\d+\)/s', $text, $links, PREG_SET_ORDER);
        $error = null;

        foreach (array_reverse($links) as $link) {
            $error = ['name' => substr((string) strrchr($link['name'], '\\'), 1), 'message' => $link['message']]
                + ($link['code'] === '0' ? [] : ['code' => $link['code']])
                + ($error === null ? [] : ['cause' => $error]);
        }

        return $error;
    }
}
