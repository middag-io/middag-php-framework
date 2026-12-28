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

        if ($this->undo($envelope, $level, $native)) {
            throw new MiddagPersistenceException(sprintf('The handling of %s left a transaction open. What it wrote there was undone.', $envelope->getMessage()::class));
        }

        return $handled;
    }

    /**
     * @param int  $level  the transactions of DBAL open before the handling
     * @param bool $native whether the connection itself had one then
     */
    private function undo(Envelope $envelope, int $level, bool $native): bool
    {
        $left = false;

        while (($open = $this->connection->getTransactionNestingLevel()) > $level) {
            $left = true;
            $this->connection->rollBack();

            if ($this->connection->getTransactionNestingLevel() >= $open) {
                break;
            }
        }

        // One begun on PDO itself, which DBAL does not count.
        if (!$native && $this->nativeIsOpen()) {
            $left = true;
            $pdo = $this->connection->getNativeConnection();

            if ($pdo instanceof PDO) {
                $pdo->rollBack();
            }
        }

        if ($left) {
            $this->logger?->error('A transaction left open by the handling of {message} was undone.', ['message' => $envelope->getMessage()::class]);
        }

        return $left;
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
