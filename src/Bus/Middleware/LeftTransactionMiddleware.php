<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Bus\Middleware;

use Doctrine\DBAL\Connection;
use Middag\Framework\Exception\MiddagPersistenceException;
use PDO;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Throwable;

/**
 * A handler ends the transactions that it begins. One left open would take in
 * what the next messages of the worker write, which would look saved and be
 * lost with the process: it is undone here, and the message fails.
 *
 * @internal
 */
final readonly class LeftTransactionMiddleware implements MiddlewareInterface
{
    public function __construct(
        private Connection $connection,
        private ?LoggerInterface $logger = null,
    ) {}

    public function handle(Envelope $envelope, StackInterface $stack): Envelope
    {
        $level = $this->connection->getTransactionNestingLevel();
        $native = $this->connection->getTransactionNestingLevel() > 0 ? true : $this->nativeIsOpen();

        try {
            $handled = $stack->next()->handle($envelope, $stack);
        } catch (Throwable $throwable) {
            $this->undo($envelope, $level, $native);

            throw $throwable;
        }

        $undone = $this->undo($envelope, $level, $native);

        if (null !== $undone) {
            throw new MiddagPersistenceException(sprintf(
                'The handling of %s left a transaction open. %s',
                $envelope->getMessage()::class,
                $undone ? 'What it wrote there was undone.' : 'It could not be undone, so what it wrote may be saved.',
            ));
        }

        return $handled;
    }

    /**
     * Ends what the handling left open. It throws nothing: the failure of the
     * handling is the one that answers for the message.
     *
     * @param int  $level  the transactions of DBAL open before the handling
     * @param bool $native whether the connection itself had one then
     *
     * @return null|bool null when nothing was left; false when it could not be undone,
     *                   as after a statement that committed it
     */
    private function undo(Envelope $envelope, int $level, bool $native): ?bool
    {
        $left = false;
        $failure = null;

        while (($open = $this->connection->getTransactionNestingLevel()) > $level) {
            $left = true;

            // A savepoint that is gone does not roll back, and DBAL lowers its
            // count on a commit that fails.
            foreach (['rollBack', 'commit'] as $leave) {
                try {
                    $this->connection->{$leave}();
                } catch (Throwable $throwable) {
                    $failure ??= $throwable;
                }

                if ($this->connection->getTransactionNestingLevel() < $open) {
                    continue 2;
                }
            }

            break;
        }

        // One begun on PDO itself, which DBAL does not count.
        if (!$native && $this->nativeIsOpen()) {
            $left = true;

            try {
                $pdo = $this->connection->getNativeConnection();

                if ($pdo instanceof PDO) {
                    $pdo->rollBack();
                }
            } catch (Throwable $throwable) {
                $failure ??= $throwable;
            }
        }

        if (!$left) {
            return null;
        }

        $this->logger?->error(
            $failure instanceof Throwable
                ? 'A transaction left open by the handling of {message} could not be undone.'
                : 'A transaction left open by the handling of {message} was undone.',
            ['message' => $envelope->getMessage()::class, ...($failure instanceof Throwable ? ['exception' => $failure] : [])],
        );

        return !$failure instanceof Throwable;
    }

    private function nativeIsOpen(): bool
    {
        if (!$this->connection->isConnected()) {
            return false;
        }

        $pdo = $this->connection->getNativeConnection();

        return $pdo instanceof PDO && $pdo->inTransaction();
    }
}
