<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\PasswordHashing;

use LogicException;
use Middag\Framework\Http\Security\AccessDefault;
use Middag\Framework\Runtime\NoAuthenticator;
use Middag\Framework\Tests\Cases\Applications;
use Middag\Framework\Tests\Cases\PasswordHashing\App\src\Services;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\PasswordHasher\Exception\InvalidPasswordException;
use Symfony\Component\PasswordHasher\PasswordHasherInterface;

/**
 * Keeps and checks with the hasher that a service of a standalone application
 * receives. The rows are here, because the table of the accounts is of the
 * application, and so is the change of an old row: the library says when, with
 * `needsRehash()`, and makes the new one.
 */
final class PasswordHashingAdapter
{
    private readonly PasswordHasherInterface $hasher;

    /** @var array<string, string> */
    private array $rows = [];

    public function __construct(string $folder)
    {
        Services::$hasher = null;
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
        $this->hasher = Services::$hasher ?? throw new LogicException('The service received nothing.');
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function keep(array $step): array
    {
        try {
            $this->rows[$step['account']] = $this->hasher->hash($this->text($step['password']));
        } catch (InvalidPasswordException) {
            // The one reason that the library has to refuse a password is its size.
            return ['ok' => false, 'code' => 'too_long'];
        }

        return ['ok' => true];
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function check(array $step): array
    {
        $password = $this->text($step['password']);
        $row = $this->rows[$step['account']];

        if (!$this->hasher->verify(hashedPassword: $row, plainPassword: $password)) {
            return ['ok' => false, 'code' => 'wrong'];
        }

        if ($this->hasher->needsRehash($row)) {
            $this->rows[$step['account']] = $this->hasher->hash($password);
        }

        return ['ok' => true];
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function row(array $step): array
    {
        $row = $this->rows[$step['account']];

        return [
            'found' => str_contains($row, $step['look_for']),
            // The row says its method and its cost, and the library says if they are the ones of now.
            'method' => password_get_info($row)['algo'] === null ? null : ($this->hasher->needsRehash($row) ? 'old' : 'now'),
        ];
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function compare(array $step): array
    {
        [$one, $other] = $step['accounts'];

        return ['same' => $this->rows[$one] === $this->rows[$other]];
    }

    /**
     * The same method, with the smallest cost.
     *
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function old_row(array $step): array
    {
        $this->rows[$step['account']] = password_hash($step['password'], PASSWORD_BCRYPT, ['cost' => 4]);

        return [];
    }

    /**
     * @param array<string, mixed> $step
     *
     * @return array<string, mixed>
     */
    public function broken_row(array $step): array
    {
        $this->rows[$step['account']] = '$2y$13$broken';

        return [];
    }

    /** @param array{repeat: string, times: int}|string $password */
    private function text(array|string $password): string
    {
        return is_array($password) ? str_repeat($password['repeat'], $password['times']) : $password;
    }
}
