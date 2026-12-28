<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Kernel;

use Closure;
use InvalidArgumentException;
use LogicException;
use Middag\Framework\Kernel\Container\MissingReferencesPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Throwable;

/**
 * Keeps what is wrong in the configuration, so the start tells everything at
 * once and not the first thing only.
 *
 * One error is thrown as it is. Two or more are thrown together, in one
 * `InvalidArgumentException` whose message lists them; the first one is its
 * previous exception.
 *
 * @internal
 */
final class StartErrors
{
    /** @var array<string, Throwable> each error once, by its message */
    private array $errors = [];

    private bool $waiting = false;

    /**
     * The errors of a compile, shared by the passes that check the
     * configuration. A builder without the passes of the framework has nobody
     * to throw them later: each pass then throws its own.
     */
    public static function of(ContainerBuilder $container): self
    {
        foreach ($container->getCompilerPassConfig()->getRemovingPasses() as $pass) {
            if ($pass instanceof MissingReferencesPass) {
                return $pass->errors;
            }
        }

        return new self();
    }

    public function add(Throwable $error): void
    {
        $this->errors[$error->getMessage()] ??= $error;
    }

    /**
     * Run one check and keep its error.
     *
     * @template T
     *
     * @param Closure(): T $check
     * @param T            $fallback the answer when the check fails
     *
     * @return T
     */
    public function attempt(Closure $check, mixed $fallback = null): mixed
    {
        try {
            return $check();
        } catch (LogicException $logicException) {
            $this->add($logicException);

            return $fallback;
        }
    }

    /**
     * Say that somebody calls {@see self::stop()} later, so {@see self::settle()}
     * throws nothing until then.
     */
    public function wait(): void
    {
        $this->waiting = true;
    }

    /**
     * Throw what a pass found, unless the end of the compile does it.
     *
     * @throws Throwable
     */
    public function settle(): void
    {
        if (!$this->waiting) {
            $this->stop();
        }
    }

    /**
     * Throw what was kept, if anything was.
     *
     * @throws Throwable
     */
    public function stop(): void
    {
        $errors = array_values($this->errors);
        $this->errors = [];
        $this->waiting = false;

        if ($errors === []) {
            return;
        }

        throw \count($errors) === 1 ? $errors[0] : new InvalidArgumentException(
            sprintf('The configuration has %d errors:', \count($errors))
                . implode('', array_map(static fn (Throwable $error): string => "\n- " . $error->getMessage(), $errors)),
            0,
            $errors[0],
        );
    }
}
