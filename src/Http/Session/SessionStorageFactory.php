<?php

declare(strict_types=1);

/**
 * middag-io/framework — MIDDAG PHP Framework.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Http\Session;

use Closure;
use LogicException;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Attribute\AttributeBagInterface;
use Symfony\Component\HttpFoundation\Session\Flash\FlashBagInterface;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpFoundation\Session\Storage\SessionStorageInterface;

/**
 * Builds the session storage of a target, and the one `Session` over it.
 *
 * The composition calls it when the `Session` service is first requested, so a
 * console command that never touches the session builds no storage.
 *
 * - Test environment, or the explicit `$mockStorage` option: the
 *   `MockArraySessionStorage`, on any target.
 * - {@see SessionTarget::Host}: the {@see HostSessionStorage} the adapter
 *   supplies, returned as it is. The framework never builds a raw
 *   `PhpBridgeSessionStorage`, so `regenerate()` is never open on a host
 *   session by accident.
 * - {@see SessionTarget::Standalone}: {@see RequestAwareNativeSessionStorage} over the options
 *   of {@see SessionOptionsResolver}, `Secure` resolved when the session starts.
 *   The save handler is the one of the PHP configuration, and each record is
 *   kept under the hash of the session id. It throws a `LogicException` where the
 *   hardened options would be dropped without a message (a session already
 *   active, headers already sent) and on a CLI SAPI, where one `Session` would
 *   be shared between users by a long-running worker. `cli-server` is a web
 *   SAPI.
 *
 * @api
 */
final readonly class SessionStorageFactory
{
    /** How long the record of a session that ended is kept: one day. */
    private const int KEEP_ENDED_SECONDS = 86_400;

    /**
     * @param null|string             $environment       the composition's environment; `test` selects the mock storage
     * @param bool                    $mockStorage       the explicit option that selects the mock storage
     * @param bool                    $allowSameSiteNone the explicit option that lets `SameSite=None` stand (with `Secure`)
     * @param null|HostSessionStorage $hostStorage       the adapter's storage, for {@see SessionTarget::Host}
     * @param null|Closure(): int     $sessionStatus     probe of `session_status()`, for tests
     * @param null|Closure(): bool    $headersSent       probe of `headers_sent()`, for tests
     * @param null|string             $sapi              the SAPI name; `PHP_SAPI` when null
     * @param null|int                $sessionLifetime   seconds a session lasts, for {@see SessionTarget::Standalone}: its record is kept until then and erased
     *                                                   by the sweep of PHP one day after its last use, or after this time when it is longer; null leaves the ini as it is
     */
    public function __construct(
        private SessionTarget $target,
        private ?string $environment = null,
        private bool $mockStorage = false,
        private bool $allowSameSiteNone = false,
        private ?HostSessionStorage $hostStorage = null,
        private SessionOptionsResolver $resolver = new SessionOptionsResolver(),
        private ?Closure $sessionStatus = null,
        private ?Closure $headersSent = null,
        private ?string $sapi = null,
        private ?int $sessionLifetime = null,
    ) {}

    /**
     * @throws LogicException where no storage can be built safely
     */
    public function create(?RequestStack $requestStack = null): SessionStorageInterface
    {
        if ($this->mockStorage || $this->environment === 'test') {
            return new MockArraySessionStorage();
        }

        if ($this->target === SessionTarget::Host) {
            return $this->hostStorage ?? throw new LogicException('A host session needs a HostSessionStorage; the adapter supplies it.');
        }

        $sapi = $this->sapi ?? \PHP_SAPI;

        if (\in_array($sapi, ['cli', 'phpdbg'], true)) {
            throw new LogicException('The native session storage does not run on the CLI SAPI: one Session would be shared between users. Pass the "mock_storage" option (a test) or build the kernel per request on a web SAPI.');
        }

        if ($this->status() === \PHP_SESSION_ACTIVE) {
            throw new LogicException('A PHP session is already active (session.auto_start=1?); the hardened session options would be dropped without a message. Turn auto_start off.');
        }

        if ($this->headersSent()) {
            throw new LogicException('Headers were already sent; the hardened session options would be dropped without a message. Build the session before any output.');
        }

        $ini = SessionOptionsResolver::currentIni();

        foreach ($this->resolver->directivesOutsideStorage($ini) as $directive => $value) {
            ini_set('session.' . $directive, $value);
        }

        $this->keepRecordsLongEnough();

        // The Secure flag is decided when the session starts, from the main
        // request of the stack: the Session can be resolved before handle().
        return new RequestAwareNativeSessionStorage($this->resolver, $ini, $this->allowSameSiteNone, $requestStack);
    }

    /**
     * The one `Session` of the composition: `new Session($storage, null, $flashBag, null)`,
     * a {@see HostSession} over a {@see HostSessionStorage}.
     *
     * @throws LogicException where no storage can be built safely
     */
    public function createSession(?RequestStack $requestStack = null, ?FlashBagInterface $flashBag = null, ?AttributeBagInterface $attributeBag = null): SessionInterface
    {
        $storage = $this->create($requestStack);

        return $storage instanceof HostSessionStorage
            ? new HostSession($storage, $attributeBag, $flashBag)
            : new Session($storage, $attributeBag, $flashBag);
    }

    /**
     * PHP erases a record by the time since its last use, so a value below the
     * lifetime ends a session early. A larger value of the ini stays: the
     * directory may be shared with an application that needs it.
     */
    private function keepRecordsLongEnough(): void
    {
        if (null === $this->sessionLifetime) {
            return;
        }

        $seconds = max($this->sessionLifetime, self::KEEP_ENDED_SECONDS);

        if ((int) \ini_get('session.gc_maxlifetime') < $seconds) {
            ini_set('session.gc_maxlifetime', (string) $seconds);
        }
    }

    private function status(): int
    {
        return $this->sessionStatus instanceof Closure ? ($this->sessionStatus)() : session_status();
    }

    private function headersSent(): bool
    {
        return $this->headersSent instanceof Closure ? ($this->headersSent)() : headers_sent();
    }
}
