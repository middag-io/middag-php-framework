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

    /** @var array<string, array{customer: string, path: string, name: string}> */
    private array $rows = [];

    /** @var array<string, array<string, mixed>> what was announced and did not end */
    private array $arriving = [];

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
        $field = FieldFactory::file('file')->label('File')->required()->accept(array_keys($this->suite['types']))->maxSize($this->suite['limit_bytes']);
        $errors = $this->services->validator->validate([$field], ['file' => $upload]);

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

        if (($step['dies'] ?? '') === 'row') {
            return ['error' => 'died'];
        }

        $this->rows[$step['id']] = ['customer' => $step['customer'], 'path' => $path, 'name' => $upload->getClientOriginalName()];

        return ['stored' => true, 'size' => $upload->getSize(), 'type' => $upload->getMimeType()];
    }

    /**
     * What a module can say is that this answer is a picture that the page shows.
     *
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function get(array $step): array
    {
        $row = $this->rows[$step['id']] ?? null;

        if ($row === null || $row['customer'] !== $step['customer']) {
            return ['error' => 'not_found'];
        }

        $pictures = array_filter($step['module_opens'] ?? [], static fn (string $type): bool => str_starts_with($type, 'image/'));
        $file = $this->services->files->open($row['path']);
        $response = $pictures === [] ? FileResponse::download($file, $row['name']) : FileResponse::picture($file, $row['name']);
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
     * Nothing in the library announces a file, or receives it in parts. What is
     * left is what a file passes when it enters.
     *
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function start(array $step): array
    {
        $this->arriving[$step['id']] = $step;

        return [];
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function work(array $step): array
    {
        return [];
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
     * @param array<string, mixed> $step
     *
     * @return array{error?: string}
     */
    private function attempt(array $step, callable $write): array
    {
        Disk::of($step);

        try {
            $write();
        } catch (Died) {
            return ['error' => 'died'];
        } catch (MiddagConflictException) {
            return ['error' => 'conflict'];
        } catch (UnsafeStoreException $exception) {
            return ['error' => $exception->getErrorCode()];
        } catch (MiddagInfrastructureException $exception) {
            // What the store says when what it reads back is not what it was given.
            return ['error' => $step['corrupted'] ?? false ? 'digest_mismatch' : $exception->getMessage()];
        } finally {
            Disk::of([]);
        }

        return [];
    }
}
