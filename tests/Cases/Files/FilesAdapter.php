<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Files;

use FilesystemIterator;
use LogicException;
use Middag\Framework\Exception\MiddagConflictException;
use Middag\Framework\Exception\MiddagInfrastructureException;
use Middag\Framework\Filesystem\ContentsChangedException;
use Middag\Framework\Filesystem\DigestMismatchException;
use Middag\Framework\Filesystem\LocalFilesystem;
use Middag\Framework\Filesystem\UnsafeStoreException;
use Middag\Framework\Form\FieldFactory;
use Middag\Framework\Http\Response\FileResponse;
use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Runtime\NoAuthenticator;
use Middag\Framework\Tests\Cases\Applications;
use Middag\Framework\Tests\Cases\Files\App\src\Services;
use Middag\Ui\Form\FieldMessage;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\HeaderUtils;

/**
 * A file enters by the field of a form, is kept by the store that a service of
 * a standalone application receives, and leaves by {@see FileResponse}.
 *
 * The library has no table of files: whose the file is, its name and its path
 * are of the application. They are in `$rows`, and the path is the customer and
 * the id of the case. What the library does not answer is not in the answer.
 */
final class FilesAdapter
{
    private readonly Services $services;

    private readonly string $root;

    /** @var array<string, string> path => the name that came with the file, which an application keeps in a row */
    private array $names = [];

    /** @param array<string, mixed> $suite */
    public function __construct(private readonly array $suite, private readonly string $folder)
    {
        Disk::of([]);
        Services::$received = null;
        $this->root = $folder . '/var/storage';
        $console = Applications::start(
            projectDir: $folder,
            debug: false,
            authenticator: NoAuthenticator::None,
            accessDefault: AccessDefault::Public,
            environment: 'test',
            trustedHosts: ['^localhost$'],
        )->console();
        $console->setAutoExit(false);
        $console->run(new ArrayInput(['command' => 'services']), new NullOutput());
        $this->services = Services::$received ?? throw new LogicException('The service received nothing.');
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function put(array $step): array
    {
        $sent = $this->folder . '/sent-' . bin2hex(random_bytes(4));
        file_put_contents($sent, $step['body']);
        $upload = new UploadedFile($sent, $step['name'], test: true);
        $errors = $this->errorsOf($upload, array_keys($this->suite['types']));

        if ($errors !== []) {
            $error = is_array($errors['file']) ? $errors['file'][0] : $errors['file'];

            return ['error' => match ($error instanceof FieldMessage ? $error->key : null) {
                'validation.file.empty', 'validation.required' => 'empty',
                'validation.file.too_large' => 'too_large',
                'validation.file.invalid_type' => 'type_not_allowed',
                default => json_encode($error, JSON_THROW_ON_ERROR),
            }];
        }

        // The store takes no digest from who sends.
        $path = "{$step['customer']}/{$step['id']}";
        $answer = $this->attempt($step, fn () => $this->services->files->write($path, $step['body']));

        if ($answer !== []) {
            return $answer;
        }

        $this->names[$path] = $upload->getClientOriginalName();
        $kept = $this->services->files->open($path);
        $size = $kept->size();
        $kept->close();

        return ['stored' => true, 'size' => $size, 'type' => $this->typeOf($upload)];
    }

    /**
     * What a module can say is that this answer is a picture that the page shows, so
     * it says it of a file of a type that it opens. The library decides if it is one.
     *
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function get(array $step): array
    {
        $path = "{$step['customer']}/{$step['id']}";

        if (!$this->services->files->exists($path)) {
            return ['error' => 'not_found'];
        }

        $file = $this->services->files->open($path);
        $type = $this->typeByName($this->names[$path]);
        $response = match (true) {
            !in_array($type, $step['module_opens'] ?? [], true) => FileResponse::download($file, $this->names[$path]),
            $type === 'application/pdf' => FileResponse::pdf($file, $this->names[$path]),
            default => FileResponse::picture($file, $this->names[$path]),
        };
        $body = '';
        // One buffer for the answer, and one that the answer empties after each piece.
        ob_start(static function (string $piece) use (&$body): string {
            $body .= $piece;

            return '';
        });
        $response->sendContent();
        ob_end_clean();
        $disposition = HeaderUtils::split((string) $response->headers->get('Content-Disposition'), ';=');
        $names = HeaderUtils::combine(array_slice($disposition, 1));
        $cache = array_map(trim(...), explode(',', (string) $response->headers->get('Cache-Control')));
        rsort($cache);

        return [
            'body' => $body,
            'disposition' => $disposition[0][0],
            'filename' => isset($names['filename*']) ? rawurldecode(substr($names['filename*'], strlen("utf-8''"))) : $names['filename'],
            'sniff' => $response->headers->get('X-Content-Type-Options') !== 'nosniff',
            'cache' => implode(', ', $cache),
        ];
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function store(array $step): array
    {
        $files = is_dir($this->root) ? array_values(array_map(
            static fn (SplFileInfo $file): string => $file->getFilename(),
            array_filter(iterator_to_array(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS)), false), static fn (SplFileInfo $file): bool => $file->isFile()),
        )) : [];
        $temporary = array_filter($files, static fn (string $name): bool => str_starts_with($name, '.') && str_ends_with($name, '.tmp'));

        return ['objects' => count($files) - count($temporary), 'temporary' => count($temporary)];
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function write(array $step): array
    {
        $accepts = $step['accepts_risk'] ?? false;
        $store = new LocalFilesystem($this->root, acceptNotWhole: $accepts, acceptNotInOneStep: $accepts);
        $answer = $this->attempt($step, static fn () => $store->write($step['path'], $step['body'], $step['replace'] ?? false));

        return $answer === [] ? ['written' => true] : $answer;
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function read(array $step): array
    {
        return $this->services->files->exists($step['path']) ? ['body' => $this->services->files->read($step['path'])] : ['error' => 'not_found'];
    }

    /**
     * @param list<string> $types the types that the form accepts
     *
     * @return array<string, mixed>
     */
    private function errorsOf(UploadedFile $upload, array $types): array
    {
        $field = FieldFactory::file('file')->label('File')->required()->accept($types)->maxSize($this->suite['limit_bytes']);

        return $this->services->validator->validate([$field], ['file' => $upload]);
    }

    /** The library says no type: it accepts the file for one or refuses it. So each one is asked for by itself. */
    private function typeOf(UploadedFile $upload): string
    {
        return implode(', ', array_filter(array_keys($this->suite['types']), fn (string $type): bool => $this->errorsOf($upload, [$type]) === []));
    }

    /** What a module knows of a file that it opens: the type of the extension, in the file of cases. */
    private function typeByName(string $name): ?string
    {
        return array_key_first(array_filter($this->suite['types'], static fn (array $type): bool => in_array(pathinfo($name, PATHINFO_EXTENSION), $type['extensions'], true)));
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array{error?: string}
     */
    private function attempt(array $step, callable $write): array
    {
        Disk::of($step);

        try {
            if (Disk::$stops) {
                return self::inAProcessThatDies($write);
            }

            $write();
        } catch (MiddagConflictException) {
            return ['error' => 'conflict'];
        } catch (ContentsChangedException) {
            // The cases have one word for what is not what was announced and for what changed on the way.
            return ['error' => DigestMismatchException::DIGEST_MISMATCH];
        } catch (DigestMismatchException|UnsafeStoreException $exception) {
            return ['error' => $exception->getErrorCode()];
        } catch (MiddagInfrastructureException $exception) {
            return ['error' => $exception->getMessage()];
        } finally {
            Disk::of([]);
        }

        return [];
    }

    /** @return array{error: string} */
    private static function inAProcessThatDies(callable $write): array
    {
        $child = pcntl_fork();

        if ($child === 0) {
            try {
                $write();
            } finally {
                // It did not die where the case says, and it is not the process of the tests.
                posix_kill(posix_getpid(), SIGTERM);
            }
        }

        pcntl_waitpid($child, $status);

        return ['error' => pcntl_wifsignaled($status) && pcntl_wtermsig($status) === SIGKILL ? 'died' : 'it did not die'];
    }
}
