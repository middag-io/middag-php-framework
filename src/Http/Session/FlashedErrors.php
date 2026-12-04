<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Session;

use Middag\Ui\Form\FormErrorBags;
use Middag\Ui\Form\FormErrors;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

/**
 * Inertia validation errors kept for one redirect.
 *
 * They need the client's per-field map and an optional bag name, which the flash
 * bag cannot carry, so they live in one session attribute: the serialized
 * envelope (`bag` and `errors`). There is one writer, {@see self::flash()}, and
 * one reader, {@see self::pull()}, which reads and deletes it, so a bag name
 * never outlives its errors and the session never holds objects.
 *
 * The attribute key is an option of the composition (`registerSession()`), so a
 * host passes the key of its product without changing this class.
 *
 * @api
 */
final readonly class FlashedErrors
{
    /** The key of the standalone composition. */
    public const string DEFAULT_KEY = '_middag_errors';

    public function __construct(
        private SessionInterface $session,
        private string $key = self::DEFAULT_KEY,
    ) {}

    /**
     * Keep field-level validation errors for the next request.
     *
     * Without a bag the next request reads them as a flat {@see FormErrors}.
     * With a bag name (the `X-Inertia-Error-Bag` header of the failed request)
     * it reads a {@see FormErrorBags} that holds that one bag.
     *
     * @param ?string $bag Inertia error bag name; null or '' for the flat map
     */
    public function flash(FormErrors $errors, ?string $bag = null): void
    {
        $this->session->set($this->key, [
            'bag' => $bag === '' ? null : $bag,
            'errors' => (array) $errors->jsonSerialize(),
        ]);
    }

    /**
     * Read and delete the kept errors.
     *
     * Nothing kept, or a value that is not an envelope written by
     * {@see self::flash()}, reads as an empty {@see FormErrors}.
     */
    public function pull(): FormErrorBags|FormErrors
    {
        $envelope = $this->session->remove($this->key);
        $envelope = is_array($envelope) ? $envelope : [];

        $errors = $envelope['errors'] ?? null;

        if (!is_array($errors)) {
            return new FormErrors();
        }

        /** @var array<string, mixed> $errors */
        $formErrors = new FormErrors($errors);
        $bag = $envelope['bag'] ?? null;

        return is_string($bag) && $bag !== ''
            ? new FormErrorBags([$bag => $formErrors])
            : $formErrors;
    }
}
