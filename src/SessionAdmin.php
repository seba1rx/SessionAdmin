<?php

namespace Seba1rx\SessionAdmin;

use Seba1rx\SessionAdmin\Contracts\SessionInterface;
use Seba1rx\SessionAdmin\Contracts\TabHandlerInterface;
use Seba1rx\SessionAdmin\Exceptions\SessionAdminException;

/**
 * Abstract public API layer for session management.
 *
 * Extend this class and define a constructor to configure your session.
 * There are no abstract methods — the minimum implementation is a constructor
 * that sets the desired properties (see template below).
 *
 * Implements SessionInterface so consumers can type-hint the contract
 * without depending on the concrete class.
 *
 * Template:
 *
 *   class MySession extends SessionAdmin
 *   {
 *       public function __construct()
 *       {
 *           $this->sessionName     = 'my_app';
 *           $this->sessionLifetime = 3600;
 *           $this->keys            = ['theme' => 'light'];
 *       }
 *   }
 */
abstract class SessionAdmin extends Session implements SessionInterface
{

    /**
     * Tab handler injected via setTabHandler().
     *
     * Null until setTabHandler() is called. Access tab-scoped data through
     * this property after activateSession() has been called:
     *   $session->tabHandler->set('key', $value);
     *   $value = $session->tabHandler->get('key');
     *
     * @var TabHandlerInterface|null
     */
    public ?TabHandlerInterface $tabHandler = null;

    /**
     * Seconds after which inactive tabs are automatically removed on every
     * call to activateSession(). Requires $tabHandler to be set.
     *
     * A tab is eligible for removal when its is_active flag is false AND its
     * last_active timestamp is older than this many seconds. Set to 0
     * (default) to disable automatic cleanup.
     *
     * @var int
     */
    public int $autoCleanupTabs = 0;

    /**
     * Injects a tab handler. Must be called before activateSession().
     *
     * When $autoCleanupTabs > 0, the handler's cleanupInactiveTabs() is
     * called automatically on every activateSession() invocation.
     *
     * @param TabHandlerInterface $handler
     * @return void
     */
    public function setTabHandler(TabHandlerInterface $handler): void
    {
        $this->tabHandler = $handler;
    }

    /**
     * Plugs in a custom session storage backend.
     *
     * Must be called before activateSession(). Allows swapping PHP's default
     * file-based storage for any SessionHandlerInterface implementation
     * (Redis, database, Memcached, encrypted file store, etc.).
     *
     * The second argument to session_set_save_handler() is true so PHP
     * automatically calls session_write_close() on script shutdown, which
     * prevents data loss when exit() is called without an explicit close.
     *
     * @param \SessionHandlerInterface $handler Custom save handler instance.
     * @return void
     */
    public function setSessionHandler(\SessionHandlerInterface $handler): void
    {
        session_set_save_handler($handler, true);
    }

    /**
     * Starts a new session as guest or renews an existing user session.
     *
     * Configures the session cookie, starts the PHP session, enforces lifetime
     * and hijacking checks, and optionally validates URL authorization (MPA).
     * When a tab handler is set and $autoCleanupTabs > 0, stale inactive tabs
     * are pruned automatically on every call.
     *
     * @return void
     */
    public function activateSession(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_name($this->sessionName);
        }
        $this->setSessionTime();
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }
        $this->followRotatedSession();
        $this->refreshSessionCookie();

        if (!isset($_SESSION['sessionadmin'])) {
            $_SESSION['sessionadmin'] = [];
        }

        $this->setSessionTimeStamps();

        if ($this->currentStateIsUser()) {
            $this->checkTime();
        } else {
            $this->configureGuestSession();
        }

        $this->syncSessionCookies(); // before the URL check, which may redirect and exit

        $_SESSION['sessionadmin']['appType'] = $this->appIsSpa ? 'SPA' : 'MPA';

        if (!isset($_SESSION['sessionadmin']['uniqueId'])) {
            $this->uniqueId = bin2hex(random_bytes(6));
            $_SESSION['sessionadmin']['uniqueId'] = $this->uniqueId;
        } else {
            $this->uniqueId = $_SESSION['sessionadmin']['uniqueId'];
        }

        if ($this->useAuthorization && !$this->appIsSpa) {
            $this->checkIfUrlIsAllowed();
        }

        if ($this->tabHandler !== null && $this->autoCleanupTabs > 0) {
            $this->tabHandler->cleanupInactiveTabs($this->autoCleanupTabs);
        }

        foreach ($this->keys as $key => $item) {
            if (!isset($_SESSION[$key])) {
                $_SESSION[$key] = $item;
            }
        }
    }

    /**
     * Marks the current session as authenticated and stores the user identifier.
     *
     * Replaces the session ID FIRST (the old session is deleted at once, so the id the
     * visitor had before logging in is never authenticated; guest data of this request
     * moves to the new id) and only then marks the session as authenticated. Fails closed:
     * if the id cannot be replaced an exception is thrown and nothing is authenticated.
     * Then refreshes cookie lifetime and timestamps.
     *
     * @param mixed $id_user Any scalar identifier (int, string, etc.)
     * @return void
     * @throws SessionAdminException when the id cannot be rotated; the session is then NOT authenticated
     */
    public function createUserSession(mixed $id_user): void
    {
        // rotate FIRST: the pre-login id must never hold an authenticated session
        $this->replaceSessionId();

        $_SESSION['sessionadmin']['isUser'] = true;
        $_SESSION['sessionadmin']['msg'] = 'you are a user';
        $_SESSION['sessionadmin']['id_user'] = $id_user;

        $this->setSessionTime();
        $this->setSessionTimeStamps();
        $this->syncSessionCookies();
    }

    /**
     * Terminates the session by wiping out all session data, reinitialises as guest,
     * and redirects to index (MPA only, when $terminateRedirects is true).
     *
     * @return void
     */
    public function terminate(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            $this->buryAndRestart();
        } else {
            $_SESSION = [];
            $this->destroySession();
        }

        if (!$this->appIsSpa && $this->terminateRedirects) {
            $this->redirectToIndex();
        }
    }

    /**
     * Wipes all session data, destroys the current session, and opens a fresh guest session.
     *
     * session_destroy() requires an active session; session_write_close() must NOT be called
     * before it, as that would leave the session in PHP_SESSION_NONE and trigger a warning.
     *
     * @return void
     */
    protected function destroySession(): void
    {
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
        // never resume the id the browser sent: after session_destroy() session_start() would
        // read the request cookie again, which can be a different, still valid id
        session_id(session_create_id());
        $this->activateSession();
    }

    /**
     * Ends the current session for good and starts a guest session with a new id.
     *
     * The current id is not deleted but BURIED: a tombstone is written under it and read back. A
     * delete would unlink the record while another request is queued on its lock; that request
     * would then read the removed, still authenticated data. The read-back catches a store that
     * refuses the write (then the record is deleted, which is the best that store can do).
     *
     * @return void
     */
    protected function buryAndRestart(): void
    {
        $id = session_id();
        $_SESSION = $this->tombstone();
        session_write_close();

        session_id($id);
        if (session_start()) {
            if ($this->sessionIsReplaced()) {
                session_abort(); // leaves the tombstone (and its timestamp) untouched
            } else {
                session_destroy();
            }
        }

        $_SESSION = [];
        session_id(session_create_id());
        $this->activateSession();
    }

    /**
     * Turns the session just opened into a guest session without a cookie.
     *
     * Used when the id the request presented has been replaced (login) or buried (logout): the
     * tombstone is released untouched (session_abort() writes nothing and takes no lock), the
     * request continues under a fresh guest id, and no Set-Cookie is sent for it, so the good
     * cookie the browser already received is not overwritten. Extension point.
     *
     * @return void
     */
    protected function detachSession(): void
    {
        session_abort();
        session_id(session_create_id());
        session_start();
        $this->removeQueuedSessionCookie();
    }

    /**
     * Removes the session cookie PHP has queued in this response, keeping every other
     * Set-Cookie header.
     *
     * @return void
     */
    protected function removeQueuedSessionCookie(): void
    {
        $queued = headers_list();
        header_remove('Set-Cookie');
        foreach ($queued as $header) {
            if (stripos($header, 'Set-Cookie:') !== 0) {
                continue;
            }
            if (!str_starts_with(ltrim(substr($header, 11)), $this->sessionName . '=')) {
                header($header, false);
            }
        }
    }

    /**
     * Resolves the id the browser presented.
     *
     * - A tombstone (replaced by login, buried by logout): valid -> detachSession() (guest, no
     *   cookie); expired -> destroySession() (fresh id with cookie).
     * - A rotation stub (random rotation, opt-in): while within $rotationGraceSeconds the request
     *   continues in the session it was rotated to, without being sent the new id; an expired stub
     *   is destroyed. Up to 3 hops are followed, and the tombstone check runs before every hop and
     *   after the last one, so a pointer that ends in a tombstone ends as a guest.
     *
     * @return void
     */
    protected function followRotatedSession(): void
    {
        for ($hops = 0; $hops < 4; $hops++) {
            if ($this->sessionIsReplaced()) {
                if (time() > (int) $_SESSION['sessionadmin']['replacedUntil']) {
                    $this->destroySession();
                } else {
                    $this->detachSession();
                }
                return;
            }
            $stub = $_SESSION['sessionadmin'] ?? null;
            if (!is_array($stub) || !isset($stub['rotatedTo']) || $hops === 3) {
                return;
            }
            if (time() > (int) ($stub['rotatedUntil'] ?? 0)) {
                $this->destroySession();
                return;
            }
            session_write_close();
            session_id((string) $stub['rotatedTo']);
            session_start();
            // The old id's holder must not learn the new id, but PHP queues the cookie of a
            // preset id on session_start(): drop that header (and only that one).
            $this->removeQueuedSessionCookie();
        }
    }

    /**
     * Calls to destroySession if request is obsolete.
     * If request is still on time, checks for hijacking attempt and destroys
     * the session if one is detected, or randomly regenerates the session ID.
     *
     * @return void
     */
    protected function checkTime(): void
    {
        if ($this->requestIsObsolete()) {
            $this->destroySession();
        } else {
            if ($this->requestIsHijackingAttempt()) {
                $this->destroySession();
            } elseif ($this->shouldRandomlyRegenerate()) {
                $this->regenerateSession();
            }
        }
    }

}
