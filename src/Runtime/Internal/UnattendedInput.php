<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Runtime\Internal;

use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\StreamableInputInterface;
use Symfony\Component\Console\Question\ConfirmationQuestion;

/**
 * The input of a command that runs with nobody at a terminal: a yes or no
 * question receives no.
 *
 * Symfony gives the default of the question, which may be yes, and a command
 * builds its own `SymfonyStyle` with its own question helper, so the input is
 * the one object every question passes through. When the helper asks a
 * {@see ConfirmationQuestion}, the input says it can answer and gives "no".
 * For everything else it is not interactive: any other question keeps its
 * default, and `interact()` does not run.
 *
 * @internal
 */
final class UnattendedInput implements StreamableInputInterface
{
    private bool $answering = false;

    private bool $refused = false;

    public function __construct(private readonly InputInterface $input) {}

    public function __toString(): string
    {
        return (string) $this->input;
    }

    public function isInteractive(): bool
    {
        // Frame 1 is the caller: QuestionHelper::ask($input, $output, $question).
        $caller = debug_backtrace(limit: 2)[1] ?? [];

        return $this->answering = 'ask' === ($caller['function'] ?? '')
            && is_a($caller['class'] ?? '', QuestionHelper::class, true)
            && ($caller['args'][2] ?? null) instanceof ConfirmationQuestion;
    }

    /**
     * Whether a question received a no because nobody could answer.
     */
    public function hasRefused(): bool
    {
        return $this->refused;
    }

    public function setInteractive(bool $interactive): void {}

    /**
     * @param resource $stream
     */
    public function setStream($stream): void
    {
        if ($this->input instanceof StreamableInputInterface) {
            $this->input->setStream($stream);
        }
    }

    /**
     * @return null|resource
     */
    public function getStream()
    {
        if (!$this->answering) {
            return $this->input instanceof StreamableInputInterface ? $this->input->getStream() : null;
        }

        $this->answering = false;
        $this->refused = true;
        $stream = fopen('php://memory', 'r+');

        if (false === $stream) {
            return null;
        }

        fwrite($stream, "no\n");
        rewind($stream);

        return $stream;
    }

    public function getFirstArgument(): ?string
    {
        return $this->input->getFirstArgument();
    }

    public function hasParameterOption(array|string $values, bool $onlyParams = false): bool
    {
        return $this->input->hasParameterOption($values, $onlyParams);
    }

    public function getParameterOption(array|string $values, array|bool|float|int|string|null $default = false, bool $onlyParams = false): mixed
    {
        return $this->input->getParameterOption($values, $default, $onlyParams);
    }

    public function bind(InputDefinition $definition): void
    {
        $this->input->bind($definition);
    }

    public function validate(): void
    {
        $this->input->validate();
    }

    public function getArguments(): array
    {
        return $this->input->getArguments();
    }

    public function getArgument(string $name): mixed
    {
        return $this->input->getArgument($name);
    }

    public function setArgument(string $name, mixed $value): void
    {
        $this->input->setArgument($name, $value);
    }

    public function hasArgument(string $name): bool
    {
        return $this->input->hasArgument($name);
    }

    public function getOptions(): array
    {
        return $this->input->getOptions();
    }

    public function getOption(string $name): mixed
    {
        return $this->input->getOption($name);
    }

    public function setOption(string $name, mixed $value): void
    {
        $this->input->setOption($name, $value);
    }

    public function hasOption(string $name): bool
    {
        return $this->input->hasOption($name);
    }
}
