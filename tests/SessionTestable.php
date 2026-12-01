<?php

namespace Seba1rx\SessionAdmin\Tests;

use Seba1rx\SessionAdmin\SessionAdmin;

/**
 * Concrete test double for SessionAdmin.
 *
 * Extends SessionAdmin so all protected methods from both Session and SessionAdmin
 * are accessible. Overrides cookie/header/redirect I/O so tests run without
 * emitting HTTP headers or calling exit().
 *
 * Each public call* method exposes one protected method for direct unit testing.
 */
abstract class SessionTestable extends SessionAdmin
{
    /** Cookies intercepted by the setCookie override. */
    public array $cookies = [];

    /** Every cookie the library asked to send, in order (one entry per setCookie() call). */
    public array $emitted = [];

    /** Cookies the "browser" sent with the request; read by getCookie(). */
    public array $incoming = [];

    /** True whenever redirectToIndex() is called. */
    public bool $redirectCalled = false;

    /** Intercepts setcookie() so tests never emit headers. */
    protected function setCookie(
        string $name,
        string $value = "",
        int|string|array $expiresOrOptions = 0,
        string $path = "",
        string $domain = "",
        bool $secure = false,
        bool $httponly = false
    ): bool {
        if (is_array($expiresOrOptions)) {
            // Options-array form: remaining positional arguments are ignored (as in setcookie()).
            $entry = ['name' => $name, 'value' => $value] + $expiresOrOptions;
            $entry['expiresOrOptions'] = $expiresOrOptions;
        } else {
            $entry = compact('name', 'value', 'expiresOrOptions', 'path', 'domain', 'secure', 'httponly');
        }
        $this->cookies[$name] = $entry;
        $this->emitted[] = $entry;
        return true;
    }

    /** Reads request cookies from the in-memory store instead of $_COOKIE. */
    protected function getCookie(string $name, mixed $default = null): mixed
    {
        return $this->incoming[$name] ?? $this->cookies[$name]['value'] ?? $default;
    }

    /** Prevents exit() from killing the test process on redirects. */
    protected function redirectToIndex(): void
    {
        $this->redirectCalled = true;
    }

    // ── Exposed Session internals ────────────────────────────────────────────

    public function callCurrentStateIsUser(): bool
    {
        return $this->currentStateIsUser();
    }

    public function callConfigureGuestSession(): void
    {
        $this->configureGuestSession();
    }

    public function callPreparesDomainAndSecureVars(): void
    {
        $this->preparesDomainAndSecureVars();
    }

    public function callSetSessionTime(): void
    {
        $this->setSessionTime();
    }

    public function callRefreshSessionCookie(): void
    {
        $this->refreshSessionCookie();
    }

    public function callSetSessionTimeStamps(): void
    {
        $this->setSessionTimeStamps();
    }

    public function callRequestIsObsolete(): bool
    {
        return $this->requestIsObsolete();
    }

    public function callCheckTime(): void
    {
        $this->checkTime();
    }

    public function callDestroySession(): void
    {
        $this->destroySession();
    }

    public function callCheckIfUrlIsAllowed(): void
    {
        $this->checkIfUrlIsAllowed();
    }

    public function callRequestIsHijackingAttempt(): bool
    {
        return $this->requestIsHijackingAttempt();
    }

    public function callGetIpAddressProxyAware(): string
    {
        return $this->getIpAddressProxyAware();
    }

    public function callGetIpAddressNoProxies(): string
    {
        return $this->getIpAddressNoProxies();
    }

    public function callGetIpPrefix(string $ip, int $parts = 2): string
    {
        return $this->getIpPrefix($ip, $parts);
    }

    public function callGetUserAgent(): string
    {
        return $this->getUserAgent();
    }

    public function callRegenerateSession(): void
    {
        $this->regenerateSession();
    }

    public function callSessionIsReplaced(): bool
    {
        return $this->sessionIsReplaced();
    }

    public function callTombstone(): array
    {
        return $this->tombstone();
    }

    public function callBuryAndRestart(): void
    {
        $this->buryAndRestart();
    }

    public function callDetachSession(): void
    {
        $this->detachSession();
    }

    public function callQueuedSessionCookies(): array
    {
        return $this->queuedSessionCookies();
    }

    public function callReplaceSessionId(): void
    {
        $this->replaceSessionId();
    }

    public function callFollowRotatedSession(): void
    {
        $this->followRotatedSession();
    }

    public function callShouldRandomlyRegenerate(): bool
    {
        return $this->shouldRandomlyRegenerate();
    }

    public function callGetSubStrAfterLast(string $haystack, string $needle): string
    {
        return $this->getSubStrAfterLast($haystack, $needle);
    }

    public function callRedirectToIndex(): void
    {
        $this->redirectToIndex();
    }
}
