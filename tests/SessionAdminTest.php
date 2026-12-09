<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Seba1rx\SessionAdmin\Session;
use Seba1rx\SessionAdmin\SessionAdmin;
use Seba1rx\SessionAdmin\Contracts\SessionInterface;
use Seba1rx\SessionAdmin\Contracts\TabHandlerInterface;
use Seba1rx\SessionAdmin\Exceptions\SessionAdminException;

#[CoversClass(SessionAdmin::class)]
#[CoversClass(Session::class)]
class SessionAdminTest extends TestCase
{
    // ── Fixture factory ──────────────────────────────────────────────────────

    /**
     * Returns a concrete anonymous subclass of SessionAdmin ready for testing.
     *
     * The subclass:
     *  - accepts a $config array (sessionLifetime, allowedURLs, keys)
     *  - overrides setCookie / getCookie so no real HTTP headers are sent
     *  - overrides redirectToIndex() so tests are not killed by exit()
     *
     * @param array $config
     * @return SessionAdmin
     */
    protected function getSessionAdminConcrete(array $config = []): SessionAdmin
    {
        return new class($config) extends SessionAdmin {

            /** Stores cookies intercepted by the setCookie override. */
            public array $cookies = [];

            /** Set to true whenever redirectToIndex() is called. */
            public bool $redirectCalled = false;

            public function __construct(array $config = [])
            {
                if (isset($config['sessionLifetime'])) {
                    $this->sessionLifetime = $config['sessionLifetime'];
                }
                if (isset($config['allowedURLs'])) {
                    $this->allowedUrls = $config['allowedURLs'];
                }
                if (isset($config['keys'])) {
                    $this->keys = $config['keys'];
                }
            }

            /** Intercepts setcookie() so tests don't emit headers. */
            protected function setCookie(
                string $name,
                string $value = "",
                int|string|array $expiresOrOptions = 0,
                string $path = "",
                string $domain = "",
                bool $secure = false,
                bool $httponly = false
            ): bool {
                $this->cookies[$name] = compact(
                    'name', 'value', 'expiresOrOptions', 'path', 'domain', 'secure', 'httponly'
                );
                return true;
            }

            /** Reads from the in-memory cookie store instead of $_COOKIE. */
            protected function getCookie(string $name, mixed $default = null): mixed
            {
                return $this->cookies[$name]['value'] ?? $default;
            }

            /** Prevents exit() from killing the test process on redirects. */
            protected function redirectToIndex(): void
            {
                $this->redirectCalled = true;
            }
        };
    }

    // ── setUp ────────────────────────────────────────────────────────────────

    protected function setUp(): void
    {
        parent::setUp();

        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        // Prevent the next session_start() from reopening the same session file.
        // session_write_close() retains the session ID in PHP memory; setting a new
        // random ID here forces a fresh session on the next session_start() call.
        session_id(bin2hex(random_bytes(16)));

        $_SESSION = [];
        $_COOKIE  = [];
        $_SERVER  = [
            'REMOTE_ADDR'      => '192.168.1.100',
            'HTTP_USER_AGENT'  => 'PHPUnit',
            'SERVER_NAME'      => 'localhost',
        ];
    }

    // ── Helper ───────────────────────────────────────────────────────────────

    /** Expose any protected/private method via Reflection. */
    private function method(object $object, string $name): \ReflectionMethod
    {
        return new \ReflectionMethod($object::class, $name);
    }

    // ═══════════════════════════════════════════════════════════════════════
    // SESSION LIFECYCLE
    // ═══════════════════════════════════════════════════════════════════════

    public function testActivateSessionCreatesGuestSession(): void
    {
        $admin = $this->getSessionAdminConcrete();
        $admin->activateSession();

        $sa = $_SESSION['sessionadmin'];
        $this->assertFalse($sa['isUser']);
        $this->assertSame('you are a guest', $sa['msg']);
        $this->assertSame('SPA', $sa['appType']);                          // default is SPA
        $this->assertArrayNotHasKey('allowedUrl', $sa);                   // MPA-only keys absent
        $this->assertArrayNotHasKey('urlIsAllowedToLoad', $sa);
    }

    public function testGuestSessionInSpaDoesNotHaveAuthorizationKeys(): void
    {
        $admin = $this->getSessionAdminConcrete();
        $admin->appIsSpa = true;
        $admin->activateSession();

        $sa = $_SESSION['sessionadmin'];
        $this->assertSame('SPA', $sa['appType']);
        $this->assertArrayNotHasKey('allowedUrl', $sa);
        $this->assertArrayNotHasKey('urlIsAllowedToLoad', $sa);
    }

    public function testGuestSessionInMpaHasAuthorizationKeys(): void
    {
        $admin = $this->getSessionAdminConcrete(['allowedURLs' => ['index.php']]);
        $admin->appIsSpa = false;
        $admin->activateSession();

        $sa = $_SESSION['sessionadmin'];
        $this->assertSame('MPA', $sa['appType']);
        $this->assertArrayHasKey('allowedUrl', $sa);
        $this->assertArrayHasKey('urlIsAllowedToLoad', $sa);
        $this->assertFalse($sa['urlIsAllowedToLoad']);
    }

    public function testAppTypeIsUpdatedOnEveryActivation(): void
    {
        $admin = $this->getSessionAdminConcrete();
        $admin->appIsSpa = true;
        $admin->activateSession();
        $this->assertSame('SPA', $_SESSION['sessionadmin']['appType']);

        // Simulate a subsequent request where app switches mode (edge case)
        session_write_close();
        session_id(bin2hex(random_bytes(16)));
        $_SESSION = [];

        $admin2 = $this->getSessionAdminConcrete();
        $admin2->appIsSpa = false;
        $admin2->activateSession();
        $this->assertSame('MPA', $_SESSION['sessionadmin']['appType']);
    }

    public function testGuestUniqueIdPersistsAcrossSubsequentRequests(): void
    {
        $admin = $this->getSessionAdminConcrete();
        $admin->activateSession();

        $uniqueId = $_SESSION['sessionadmin']['uniqueId'];
        $this->assertNotEmpty($uniqueId);

        // Simulate next guest request: configureGuestSession() rebuilds the 'sessionadmin' namespace
        $this->method($admin, 'configureGuestSession')->invoke($admin);

        $this->assertSame(
            $uniqueId,
            $_SESSION['sessionadmin']['uniqueId'],
            'uniqueId must survive configureGuestSession() so it is stable across guest requests'
        );
    }

    public function testConfigureGuestSessionPreservesExistingUniqueId(): void
    {
        session_start();
        $_SESSION['sessionadmin'] = ['uniqueId' => 'abc123preserved'];

        $admin = $this->getSessionAdminConcrete();
        $this->method($admin, 'configureGuestSession')->invoke($admin);

        $this->assertSame('abc123preserved', $_SESSION['sessionadmin']['uniqueId']);
    }

    /**
     * App data stored by a guest (e.g. a CSRF token for the login form) survives the next guest request.
     *
     * @return void
     */
    public function testGuestAppDataSurvivesSubsequentGuestRequests(): void
    {
        $admin = $this->getSessionAdminConcrete();
        $admin->activateSession();
        $_SESSION['csrf'] = 'token-of-the-login-form';
        $_SESSION['cart'] = ['apple' => 3];

        $this->method($admin, 'setSessionTimeStamps')->invoke($admin);
        $this->method($admin, 'configureGuestSession')->invoke($admin);

        $this->assertSame('token-of-the-login-form', $_SESSION['csrf']);
        $this->assertSame(['apple' => 3], $_SESSION['cart']);
        $this->assertFalse($_SESSION['sessionadmin']['isUser']);
        $this->assertArrayHasKey('time_atRequest', $_SESSION['sessionadmin'], 'guest timestamps are kept so idle guests can expire');
    }

    /**
     * A guest session idle for longer than $sessionLifetime loses its app data (it keeps its uniqueId).
     *
     * @return void
     */
    public function testIdleGuestSessionLosesAppData(): void
    {
        session_start();
        $_SESSION['csrf'] = 'stale-token';
        $_SESSION['sessionadmin'] = ['uniqueId' => 'idleguest123', 'time_atRequest' => time(), 'time_sinceLastRequest' => 999999];

        $admin = $this->getSessionAdminConcrete();
        $this->method($admin, 'configureGuestSession')->invoke($admin);

        $this->assertArrayNotHasKey('csrf', $_SESSION);
        $this->assertSame('idleguest123', $_SESSION['sessionadmin']['uniqueId']);
        $this->assertFalse($_SESSION['sessionadmin']['isUser']);
    }

    /**
     * Only guest keys survive in the 'sessionadmin' namespace: a leftover id_user never reaches a guest.
     *
     * @return void
     */
    public function testGuestNamespaceDropsUserKeys(): void
    {
        session_start();
        $_SESSION['sessionadmin'] = ['uniqueId' => 'u1', 'isUser' => false, 'id_user' => 42, 'msg' => 'you are a user'];

        $admin = $this->getSessionAdminConcrete();
        $this->method($admin, 'configureGuestSession')->invoke($admin);

        $this->assertArrayNotHasKey('id_user', $_SESSION['sessionadmin']);
        $this->assertSame('you are a guest', $_SESSION['sessionadmin']['msg']);
    }

    public function testActivateSessionGeneratesUniqueId(): void
    {
        $admin = $this->getSessionAdminConcrete();
        $admin->activateSession();

        $this->assertArrayHasKey('uniqueId', $_SESSION['sessionadmin']);
        $this->assertNotEmpty($_SESSION['sessionadmin']['uniqueId']);
        $this->assertIsString($_SESSION['sessionadmin']['uniqueId']);
    }

    public function testActivateSessionInjectsConfiguredKeys(): void
    {
        $admin = $this->getSessionAdminConcrete([
            'keys' => ['theme' => 'dark', 'region' => 'us'],
        ]);
        $admin->activateSession();

        // Custom keys land at the root of $_SESSION, not under 'sessionadmin'
        $this->assertSame('dark', $_SESSION['theme']);
        $this->assertSame('us', $_SESSION['region']);
    }

    public function testCreateUserSessionDoesNotEmitManualCookieAfterRegeneration(): void
    {
        // Regression: after session_regenerate_id() PHP already sends the Set-Cookie for the
        // NEW id. The library must not queue a second one (the old code sent one without
        // HttpOnly/Secure/domain). Cookie behaviour is covered in depth by SessionCookieTest.
        $admin = $this->getSessionAdminConcrete();
        $admin->activateSession();
        $admin->createUserSession(42);

        $rc          = new \ReflectionClass($admin);
        $sessionName = $rc->getProperty('sessionName')->getValue($admin);

        $this->assertArrayNotHasKey($sessionName, $admin->cookies);
    }

    public function testCreateUserSessionSetsExpectedData(): void
    {
        $admin = $this->getSessionAdminConcrete();
        $admin->activateSession();
        $admin->createUserSession(42);

        $sa = $_SESSION['sessionadmin'];
        $this->assertTrue($sa['isUser']);
        $this->assertSame('you are a user', $sa['msg']);
        $this->assertSame(42, $sa['id_user']);
        $this->assertArrayHasKey('uniqueId', $sa);
        // createUserSession() calls setSessionTimeStamps() — verify timestamps are present
        $this->assertArrayHasKey('time_atRequest', $sa);
        $this->assertArrayHasKey('time_sinceLastRequest', $sa);
        $this->assertIsInt($sa['time_atRequest']);
        $this->assertGreaterThanOrEqual(0, $sa['time_sinceLastRequest']);
    }

    public function testCreateUserSessionAcceptsStringId(): void
    {
        $admin = $this->getSessionAdminConcrete();
        $admin->activateSession();
        $admin->createUserSession('usr-abc');

        $this->assertSame('usr-abc', $_SESSION['sessionadmin']['id_user']);
    }

    public function testCreateUserSessionDoesNotOverrideUrlIsAllowedToLoad(): void
    {
        // urlIsAllowedToLoad only exists in MPA mode; test in that context.
        $admin = $this->getSessionAdminConcrete(['allowedURLs' => ['index.php']]);
        $admin->appIsSpa         = false;
        $admin->useAuthorization = true;
        $_SERVER['SCRIPT_NAME']  = '/index.php';
        $admin->activateSession();

        // Simulate the URL already being marked allowed (e.g. on the login page itself)
        $this->assertTrue($_SESSION['sessionadmin']['urlIsAllowedToLoad']);

        $admin->createUserSession(1);

        // createUserSession() must not reset urlIsAllowedToLoad — that is checkIfUrlIsAllowed()'s job
        $this->assertTrue($_SESSION['sessionadmin']['urlIsAllowedToLoad']);
    }

    public function testTerminateResetsToGuestSession(): void
    {
        $admin = $this->getSessionAdminConcrete();
        $admin->appIsSpa = true; // SPA mode: no redirect on terminate()
        $admin->activateSession();
        $admin->createUserSession(1);

        $this->assertTrue($_SESSION['sessionadmin']['isUser']);

        $admin->terminate();

        $this->assertFalse($_SESSION['sessionadmin']['isUser']);
        $this->assertSame('you are a guest', $_SESSION['sessionadmin']['msg']);
    }

    public function testTerminateCallsRedirectInMpaMode(): void
    {
        $admin = $this->getSessionAdminConcrete();
        $admin->appIsSpa          = false;
        $admin->terminateRedirects = true;
        $admin->activateSession();
        $admin->createUserSession(1);

        $admin->terminate();

        $this->assertTrue($admin->redirectCalled);
    }

    public function testTerminateDoesNotRedirectWhenTerminateRedirectsIsFalse(): void
    {
        $admin = $this->getSessionAdminConcrete();
        $admin->appIsSpa           = false;
        $admin->terminateRedirects = false;
        $admin->activateSession();
        $admin->createUserSession(1);

        $admin->terminate();

        $this->assertFalse($admin->redirectCalled);
    }

    // ═══════════════════════════════════════════════════════════════════════
    // URL AUTHORIZATION
    // ═══════════════════════════════════════════════════════════════════════

    public function testActivateSessionAllowsListedUrl(): void
    {
        $admin = $this->getSessionAdminConcrete(['allowedURLs' => ['index.php']]);
        $admin->useAuthorization  = true;
        $admin->appIsSpa          = false;
        $_SERVER['SCRIPT_NAME']   = '/index.php';

        $admin->activateSession();

        $this->assertTrue($_SESSION['sessionadmin']['urlIsAllowedToLoad']);
        $this->assertFalse($admin->redirectCalled);
    }

    public function testActivateSessionBlocksUnlistedUrlAndCallsRedirect(): void
    {
        $admin = $this->getSessionAdminConcrete(['allowedURLs' => ['index.php']]);
        $admin->useAuthorization  = true;
        $admin->appIsSpa          = false;
        $_SERVER['SCRIPT_NAME']   = '/secret.php';

        $admin->activateSession();

        $this->assertFalse($_SESSION['sessionadmin']['urlIsAllowedToLoad']);
        $this->assertTrue($admin->redirectCalled);
    }

    public function testActivateSessionIgnoresAuthorizationInSpaMode(): void
    {
        $admin = $this->getSessionAdminConcrete(['allowedURLs' => ['index.php']]);
        $admin->useAuthorization  = true;
        $admin->appIsSpa          = true; // SPA: authorization is never checked
        $_SERVER['SCRIPT_NAME']   = '/anything.php';

        $admin->activateSession();

        // SPA mode skips URL checks entirely — no redirect and no MPA keys in session
        $this->assertFalse($admin->redirectCalled);
        $this->assertArrayNotHasKey('urlIsAllowedToLoad', $_SESSION['sessionadmin']);
    }

    public function testActivateSessionIgnoresUrlsInIgnoreList(): void
    {
        $admin = $this->getSessionAdminConcrete(['allowedURLs' => ['index.php']]);
        $admin->useAuthorization      = true;
        $admin->appIsSpa              = false;
        $admin->ignoreInAuthorization = ['public.php'];
        $_SERVER['SCRIPT_NAME']       = '/public.php';

        $admin->activateSession();

        // checkIfUrlIsAllowed() returns early for ignored files; no redirect is triggered
        $this->assertFalse($admin->redirectCalled);
    }

    // ═══════════════════════════════════════════════════════════════════════
    // STATE CHECKS
    // ═══════════════════════════════════════════════════════════════════════

    public function testCurrentStateIsUserReturnsFalseForGuest(): void
    {
        $admin = $this->getSessionAdminConcrete();
        $admin->activateSession();

        $result = $this->method($admin, 'currentStateIsUser')->invoke($admin);

        $this->assertFalse($result);
    }

    public function testCurrentStateIsUserReturnsTrueAfterLogin(): void
    {
        $admin = $this->getSessionAdminConcrete();
        $admin->activateSession();
        $admin->createUserSession(1);

        $result = $this->method($admin, 'currentStateIsUser')->invoke($admin);

        $this->assertTrue($result);
    }

    // ═══════════════════════════════════════════════════════════════════════
    // SESSION TIMESTAMPS & OBSOLESCENCE
    // ═══════════════════════════════════════════════════════════════════════

    public function testSetSessionTimeStampsSetsExpectedKeys(): void
    {
        session_start();
        $_SESSION['sessionadmin'] = [];

        $admin = $this->getSessionAdminConcrete();
        $this->method($admin, 'setSessionTimeStamps')->invoke($admin);

        $sa = $_SESSION['sessionadmin'];
        $this->assertArrayHasKey('time_atRequest', $sa);
        $this->assertArrayHasKey('time_sinceLastRequest', $sa);
        $this->assertIsInt($sa['time_atRequest']);
        // On first call previous == now, so elapsed is 0 or 1 second
        $this->assertGreaterThanOrEqual(0, $sa['time_sinceLastRequest']);
    }

    public function testRequestIsObsoleteReturnsTrueWhenExpired(): void
    {
        session_start();
        $_SESSION['sessionadmin']['time_sinceLastRequest'] = 99999;

        $admin = $this->getSessionAdminConcrete();
        $result = $this->method($admin, 'requestIsObsolete')->invoke($admin);

        $this->assertTrue($result);
    }

    public function testRequestIsObsoleteReturnsFalseForFreshSession(): void
    {
        session_start();
        $_SESSION['sessionadmin']['time_sinceLastRequest'] = 1;

        $admin = $this->getSessionAdminConcrete();
        $result = $this->method($admin, 'requestIsObsolete')->invoke($admin);

        $this->assertFalse($result);
    }

    // ═══════════════════════════════════════════════════════════════════════
    // HIJACKING DETECTION
    // ═══════════════════════════════════════════════════════════════════════

    public function testRequestIsHijackingAttemptReturnsFalseOnFreshSession(): void
    {
        session_start();
        $_SESSION = [];

        // Fresh session: ipPrefix/userAgent keys are absent → not a hijacking, just record them
        $admin  = $this->getSessionAdminConcrete();
        $result = $this->method($admin, 'requestIsHijackingAttempt')->invoke($admin);

        $this->assertFalse($result);
        // After the call the values must have been stored
        $this->assertArrayHasKey('ipPrefix', $_SESSION['sessionadmin']);
        $this->assertArrayHasKey('userAgent', $_SESSION['sessionadmin']);
    }

    public function testRequestIsHijackingAttemptReturnsFalseForSameIpAndAgent(): void
    {
        session_start();
        // Seed stored values that match the test environment
        $_SESSION['sessionadmin']['ipPrefix']  = '192.168'; // matches REMOTE_ADDR 192.168.1.100
        $_SESSION['sessionadmin']['userAgent'] = 'PHPUnit';

        $admin  = $this->getSessionAdminConcrete();
        $result = $this->method($admin, 'requestIsHijackingAttempt')->invoke($admin);

        $this->assertFalse($result);
    }

    public function testRequestIsHijackingAttemptReturnsTrueOnIpChange(): void
    {
        session_start();
        $_SESSION['sessionadmin']['ipPrefix']  = '192.168'; // original prefix
        $_SESSION['sessionadmin']['userAgent'] = 'PHPUnit';

        // Simulate request from a completely different IP
        $_SERVER['REMOTE_ADDR'] = '10.0.0.5'; // prefix '10.0' → mismatch

        $admin  = $this->getSessionAdminConcrete();
        $result = $this->method($admin, 'requestIsHijackingAttempt')->invoke($admin);

        $this->assertTrue($result);
    }

    public function testRequestIsHijackingAttemptReturnsTrueOnUserAgentChange(): void
    {
        session_start();
        $_SESSION['sessionadmin']['ipPrefix']  = '192.168'; // same IP
        $_SESSION['sessionadmin']['userAgent'] = 'PHPUnit';

        $_SERVER['HTTP_USER_AGENT'] = 'EvilBrowser/1.0';

        $admin  = $this->getSessionAdminConcrete();
        $result = $this->method($admin, 'requestIsHijackingAttempt')->invoke($admin);

        $this->assertTrue($result);
    }

    public function testRequestIsHijackingAttemptThrowsOnInvalidOctetRange(): void
    {
        session_start();
        $_SESSION = [];

        $admin                 = $this->getSessionAdminConcrete();
        $admin->ipOctetsToCheck = 1; // below the valid 2-4 range

        $this->expectException(SessionAdminException::class);
        $this->method($admin, 'requestIsHijackingAttempt')->invoke($admin);
    }

    public function testRequestIsHijackingAttemptThrowsWhenOctetsTooHigh(): void
    {
        session_start();
        $_SESSION = [];

        $admin                 = $this->getSessionAdminConcrete();
        $admin->ipOctetsToCheck = 5; // above the valid 2-4 range

        $this->expectException(SessionAdminException::class);
        $this->method($admin, 'requestIsHijackingAttempt')->invoke($admin);
    }

    public function testZeroOctetsIgnoresTheIpButStillChecksTheUserAgent(): void
    {
        session_start();
        $_SESSION['sessionadmin']['ipPrefix']  = '192.168';
        $_SESSION['sessionadmin']['userAgent'] = 'PHPUnit';
        $_SERVER['REMOTE_ADDR'] = '10.0.0.5'; // another network

        $admin = $this->getSessionAdminConcrete();
        $admin->ipOctetsToCheck = 0;
        $this->assertFalse($this->method($admin, 'requestIsHijackingAttempt')->invoke($admin));

        $_SERVER['HTTP_USER_AGENT'] = 'EvilBrowser/1.0';
        $this->assertTrue($this->method($admin, 'requestIsHijackingAttempt')->invoke($admin));
    }

    public function testZeroOctetsStoresNoIpPrefixAndAcceptsAnyIpLater(): void
    {
        session_start();
        $_SESSION = [];
        $_SERVER['REMOTE_ADDR'] = '192.168.1.100';

        $admin = $this->getSessionAdminConcrete();
        $admin->ipOctetsToCheck = 0;
        $this->assertFalse($this->method($admin, 'requestIsHijackingAttempt')->invoke($admin));
        $this->assertSame('', $_SESSION['sessionadmin']['ipPrefix']);

        $_SERVER['REMOTE_ADDR'] = '203.0.113.9';
        $this->assertFalse($this->method($admin, 'requestIsHijackingAttempt')->invoke($admin));
    }

    public function testTwoOctetsStillDetectsAnIpChange(): void
    {
        session_start();
        $_SESSION = [];
        $_SERVER['REMOTE_ADDR'] = '192.168.1.100';

        $admin = $this->getSessionAdminConcrete();
        $this->assertFalse($this->method($admin, 'requestIsHijackingAttempt')->invoke($admin));
        $_SERVER['REMOTE_ADDR'] = '10.0.0.5';
        $this->assertTrue($this->method($admin, 'requestIsHijackingAttempt')->invoke($admin));
    }

    public function testNonIntegerOctetsDoNotDisableTheCheck(): void
    {
        session_start();
        $_SESSION = [];

        foreach (['0', false, null, 'abc'] as $value) {
            $admin = $this->getSessionAdminConcrete();
            $admin->ipOctetsToCheck = $value;
            try {
                $this->method($admin, 'requestIsHijackingAttempt')->invoke($admin);
                $this->fail('ipOctetsToCheck = ' . var_export($value, true) . ' should throw');
            } catch (SessionAdminException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testHijackingAttemptCausesGuestSessionReset(): void
    {
        $admin = $this->getSessionAdminConcrete();
        $admin->activateSession();
        $admin->createUserSession(99);

        $this->assertTrue($_SESSION['sessionadmin']['isUser']);

        // requestIsHijackingAttempt() stores the fingerprint on its first call.
        // Seed it here to represent the fingerprint stored on the previous (normal) request.
        $_SESSION['sessionadmin']['ipPrefix']  = '192.168';
        $_SESSION['sessionadmin']['userAgent'] = 'PHPUnit';

        // Simulate the next request arriving from a different IP
        $_SERVER['REMOTE_ADDR'] = '10.0.0.99';

        $this->method($admin, 'checkTime')->invoke($admin);

        $this->assertFalse($_SESSION['sessionadmin']['isUser']);
        $this->assertSame('you are a guest', $_SESSION['sessionadmin']['msg']);
    }

    // ═══════════════════════════════════════════════════════════════════════
    // IP ADDRESS HELPERS
    // ═══════════════════════════════════════════════════════════════════════

    public function testGetIpAddressNoProxiesReturnsRemoteAddr(): void
    {
        $_SERVER['REMOTE_ADDR'] = '10.0.0.5';

        $admin  = $this->getSessionAdminConcrete();
        $result = $this->method($admin, 'getIpAddressNoProxies')->invoke($admin);

        $this->assertSame('10.0.0.5', $result);
    }

    public function testGetIpAddressProxyAwarePrefersForwardedHeader(): void
    {
        $_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.50';

        $admin  = $this->getSessionAdminConcrete();
        $result = $this->method($admin, 'getIpAddressProxyAware')->invoke($admin);

        $this->assertSame('203.0.113.50', $result);
    }

    public function testGetIpAddressProxyAwareFallsBackToRemoteAddr(): void
    {
        // No proxy headers → REMOTE_ADDR is the only source
        $admin  = $this->getSessionAdminConcrete();
        $result = $this->method($admin, 'getIpAddressProxyAware')->invoke($admin);

        $this->assertSame('192.168.1.100', $result);
    }

    public function testGetIpAddressProxyAwareHandlesCommaSeparatedList(): void
    {
        // First IP in the list is the client
        $_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.1, 10.0.0.1, 10.0.0.2';

        $admin  = $this->getSessionAdminConcrete();
        $result = $this->method($admin, 'getIpAddressProxyAware')->invoke($admin);

        $this->assertSame('198.51.100.1', $result);
    }

    public function testGetIpPrefixExtracts2Octets(): void
    {
        $admin  = $this->getSessionAdminConcrete();
        $result = $this->method($admin, 'getIpPrefix')->invoke($admin, '192.168.1.100', 2);

        $this->assertSame('192.168', $result);
    }

    public function testGetIpPrefixExtracts3Octets(): void
    {
        $admin  = $this->getSessionAdminConcrete();
        $result = $this->method($admin, 'getIpPrefix')->invoke($admin, '192.168.1.100', 3);

        $this->assertSame('192.168.1', $result);
    }

    public function testGetIpPrefixExtracts4Octets(): void
    {
        $admin  = $this->getSessionAdminConcrete();
        $result = $this->method($admin, 'getIpPrefix')->invoke($admin, '192.168.1.100', 4);

        $this->assertSame('192.168.1.100', $result);
    }

    /** @return array<string, array{string, string, int, string}> address, same prefix in another spelling, parts, prefix */
    public static function sameIpv6Prefix(): array
    {
        return [
            'compressed and expanded, same /64'    => ['2001:db8:1::5', '2001:db8:1:0:abcd:ef01:2345:6789', 4, '2001:db8:1:0'],
            'compression inside the prefix'        => ['2001:db8::1', '2001:0db8:0000:0000:0000:0000:0000:0002', 4, '2001:db8:0:0'],
            'upper case and leading zeros'         => ['2001:0DB8:00AB::1', '2001:db8:ab::2', 3, '2001:db8:ab'],
            'loopback, two groups'                 => ['::1', '0:0:0:0:0:0:0:1', 2, '0:0'],
            'IPv4-mapped and plain IPv4'           => ['::ffff:203.0.113.5', '203.0.113.5', 2, '203.0'],
            'IPv4-mapped written in hexadecimal'   => ['::ffff:cb00:7105', '203.0.113.5', 4, '203.0.113.5'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('sameIpv6Prefix')]
    public function testGetIpPrefixDoesNotDependOnHowTheAddressIsWritten(string $a, string $b, int $parts, string $prefix): void
    {
        $admin  = $this->getSessionAdminConcrete();
        $method = $this->method($admin, 'getIpPrefix');

        $this->assertSame($prefix, $method->invoke($admin, $a, $parts));
        $this->assertSame($prefix, $method->invoke($admin, $b, $parts));
    }

    public function testIpv4MappedClientsOfDifferentNetworksHaveDifferentPrefixes(): void
    {
        $admin  = $this->getSessionAdminConcrete();
        $method = $this->method($admin, 'getIpPrefix');

        $this->assertNotSame(
            $method->invoke($admin, '::ffff:203.0.113.5', 2),
            $method->invoke($admin, '::ffff:198.51.100.7', 2)
        );
    }

    public function testIpv6NetworksThatDifferInsideThePrefixHaveDifferentPrefixes(): void
    {
        $admin  = $this->getSessionAdminConcrete();
        $method = $this->method($admin, 'getIpPrefix');

        $this->assertNotSame($method->invoke($admin, '2001:db8:1::5', 3), $method->invoke($admin, '2001:db8:2::5', 3));
    }

    public function testAnIpv4MappedClientFromAnotherNetworkIsDetectedAsHijacking(): void
    {
        session_start();
        $_SESSION = [];
        $_SERVER['REMOTE_ADDR'] = '::ffff:203.0.113.5';

        $admin = $this->getSessionAdminConcrete();
        $this->assertFalse($this->method($admin, 'requestIsHijackingAttempt')->invoke($admin));
        $_SERVER['REMOTE_ADDR'] = '::ffff:198.51.100.7';
        $this->assertTrue($this->method($admin, 'requestIsHijackingAttempt')->invoke($admin));
    }

    public function testGetIpPrefixHandlesIPv6(): void
    {
        $admin  = $this->getSessionAdminConcrete();
        $result = $this->method($admin, 'getIpPrefix')->invoke($admin, '2001:db8::1', 2);

        $this->assertSame('2001:db8', $result);
    }

    // ═══════════════════════════════════════════════════════════════════════
    // STRING UTILITIES
    // ═══════════════════════════════════════════════════════════════════════

    public function testGetSubStrAfterLastReturnsSegmentAfterLastSlash(): void
    {
        $admin  = $this->getSessionAdminConcrete();
        $result = $this->method($admin, 'getSubStrAfterLast')
            ->invoke($admin, 'folder/subfolder/file.php', '/');

        $this->assertSame('file.php', $result);
    }

    public function testGetSubStrAfterLastReturnsSegmentAfterLastDot(): void
    {
        $admin  = $this->getSessionAdminConcrete();
        $result = $this->method($admin, 'getSubStrAfterLast')
            ->invoke($admin, 'a.b.c.extension', '.');

        $this->assertSame('extension', $result);
    }

    public function testGetSubStrAfterLastReturnsOriginalStringWhenNeedleAbsent(): void
    {
        $admin  = $this->getSessionAdminConcrete();
        $result = $this->method($admin, 'getSubStrAfterLast')
            ->invoke($admin, 'nodots', '/');

        $this->assertSame('nodots', $result);
    }

    // ═══════════════════════════════════════════════════════════════════════
    // COOKIE WRAPPER
    // ═══════════════════════════════════════════════════════════════════════

    public function testSetCookieStoresAllAttributes(): void
    {
        $admin = $this->getSessionAdminConcrete();
        $this->method($admin, 'setCookie')
            ->invoke($admin, 'session_token', 'abc123', 3600, '/', '', false, true);

        $this->assertArrayHasKey('session_token', $admin->cookies);
        $c = $admin->cookies['session_token'];
        $this->assertSame('abc123', $c['value']);
        $this->assertSame(3600, $c['expiresOrOptions']);
        $this->assertSame('/', $c['path']);
        $this->assertEmpty($c['domain']);
        $this->assertFalse($c['secure']);
        $this->assertTrue($c['httponly']);
    }

    public function testGetCookieReturnsValuePreviouslySet(): void
    {
        $admin = $this->getSessionAdminConcrete();
        $this->method($admin, 'setCookie')->invoke($admin, 'tok', 'val123', 3600, '/', '', false, true);

        $result = $this->method($admin, 'getCookie')->invoke($admin, 'tok');

        $this->assertSame('val123', $result);
    }

    public function testGetCookieReturnsNullForMissingCookie(): void
    {
        $admin  = $this->getSessionAdminConcrete();
        $result = $this->method($admin, 'getCookie')->invoke($admin, 'missing');

        $this->assertNull($result);
    }

    public function testGetCookieReturnsCustomDefaultForMissingCookie(): void
    {
        $admin  = $this->getSessionAdminConcrete();
        $result = $this->method($admin, 'getCookie')->invoke($admin, 'missing', 'fallback');

        $this->assertSame('fallback', $result);
    }

    // ═══════════════════════════════════════════════════════════════════════
    // CONFIGURATION
    // ═══════════════════════════════════════════════════════════════════════

    public function testConstructorAppliesAllConfigValues(): void
    {
        $config = [
            'sessionLifetime' => 999,
            'allowedURLs'     => ['index.php', 'contact.php'],
            'keys'            => ['foo' => 'bar', 'lang' => 'en'],
        ];

        $admin = $this->getSessionAdminConcrete($config);
        $rc    = new \ReflectionClass($admin);

        $this->assertSame(999, $rc->getProperty('sessionLifetime')->getValue($admin));
        $this->assertSame(['index.php', 'contact.php'], $rc->getProperty('allowedUrls')->getValue($admin));
        $this->assertSame(['foo' => 'bar', 'lang' => 'en'], $rc->getProperty('keys')->getValue($admin));
    }

    public function testDefaultConfigurationValues(): void
    {
        $admin = $this->getSessionAdminConcrete();
        $rc    = new \ReflectionClass($admin);

        $this->assertSame(2400, $rc->getProperty('sessionLifetime')->getValue($admin));
        $this->assertSame('SESSION', $rc->getProperty('sessionName')->getValue($admin));
        $this->assertSame('/', $rc->getProperty('path')->getValue($admin));
        $this->assertNull($rc->getProperty('domain')->getValue($admin));
        $this->assertNull($rc->getProperty('secure')->getValue($admin));
    }

    public function testPublicFlagDefaults(): void
    {
        $admin = $this->getSessionAdminConcrete();

        $this->assertTrue($admin->appIsSpa);
        $this->assertFalse($admin->useAuthorization);
        $this->assertTrue($admin->proxyAwareIpDetection);
        $this->assertSame(2, $admin->ipOctetsToCheck);
        $this->assertSame([], $admin->ignoreInAuthorization);
        $this->assertTrue($admin->terminateRedirects);
    }

    // ═══════════════════════════════════════════════════════════════════════
    // CONTRACTS
    // ═══════════════════════════════════════════════════════════════════════

    /**
     * SessionAdmin must implement SessionInterface so consumers can type-hint
     * the contract instead of the concrete class.
     */
    public function testSessionAdminImplementsSessionInterface(): void
    {
        $admin = $this->getSessionAdminConcrete();

        $this->assertInstanceOf(SessionInterface::class, $admin);
    }

    // ═══════════════════════════════════════════════════════════════════════
    // CUSTOM SESSION HANDLER
    // ═══════════════════════════════════════════════════════════════════════

    /**
     * setSessionHandler() must register the given handler so PHP calls it
     * when the session is started via activateSession().
     */
    public function testSetSessionHandlerIsCalledDuringActivateSession(): void
    {
        $opened = false;

        $handler = new class($opened) implements \SessionHandlerInterface {
            /** @param bool $opened Passed by reference; set to true on open(). */
            public function __construct(private bool &$opened) {}

            /** @inheritDoc */
            public function open(string $_path, string $_name): bool
            {
                $this->opened = true;
                return true;
            }

            /** @inheritDoc */
            public function close(): bool { return true; }

            /** @inheritDoc */
            public function read(string $_id): string|false { return ''; }

            /** @inheritDoc */
            public function write(string $_id, string $_data): bool { return true; }

            /** @inheritDoc */
            public function destroy(string $_id): bool { return true; }

            /** @inheritDoc */
            public function gc(int $_max_lifetime): int|false { return 0; }
        };

        $admin = $this->getSessionAdminConcrete();
        $admin->setSessionHandler($handler);
        $admin->activateSession();

        $this->assertTrue($opened, 'Custom session handler open() was not called during activateSession()');

        // Restore the native handler so subsequent tests are not affected.
        session_write_close();
        session_set_save_handler(new \SessionHandler());
    }

    /**
     * setSessionHandler() must accept any SessionHandlerInterface without
     * throwing, even when called before activateSession().
     */
    public function testSetSessionHandlerAcceptsValidHandlerWithoutThrowing(): void
    {
        $handler = new class implements \SessionHandlerInterface {
            /** @inheritDoc */
            public function open(string $_path, string $_name): bool { return true; }

            /** @inheritDoc */
            public function close(): bool { return true; }

            /** @inheritDoc */
            public function read(string $_id): string|false { return ''; }

            /** @inheritDoc */
            public function write(string $_id, string $_data): bool { return true; }

            /** @inheritDoc */
            public function destroy(string $_id): bool { return true; }

            /** @inheritDoc */
            public function gc(int $_max_lifetime): int|false { return 0; }
        };

        $admin = $this->getSessionAdminConcrete();

        // Must not throw
        $admin->setSessionHandler($handler);

        $this->assertTrue(true);

        // Restore native handler.
        session_set_save_handler(new \SessionHandler());
    }

    // ═══════════════════════════════════════════════════════════════════════
    // TAB HANDLER
    // ═══════════════════════════════════════════════════════════════════════

    /** $tabHandler must be null by default — no tab handling until explicitly configured. */
    public function testTabHandlerDefaultIsNull(): void
    {
        $admin = $this->getSessionAdminConcrete();

        $this->assertNull($admin->tabHandler);
    }

    /** $autoCleanupTabs must default to 0 (cleanup disabled). */
    public function testAutoCleanupTabsDefaultIsZero(): void
    {
        $admin = $this->getSessionAdminConcrete();

        $this->assertSame(0, $admin->autoCleanupTabs);
    }

    /** setTabHandler() must assign the handler to the $tabHandler property. */
    public function testSetTabHandlerAssignsHandler(): void
    {
        $admin   = $this->getSessionAdminConcrete();
        $handler = $this->createStub(TabHandlerInterface::class);

        $admin->setTabHandler($handler);

        $this->assertSame($handler, $admin->tabHandler);
    }

    /**
     * When a handler is set and $autoCleanupTabs > 0, activateSession() must
     * call cleanupInactiveTabs() with the configured threshold.
     */
    public function testActivateSessionCallsCleanupWhenHandlerSetAndAutoCleanupEnabled(): void
    {
        $admin   = $this->getSessionAdminConcrete();
        $handler = $this->createMock(TabHandlerInterface::class);
        $handler->expects($this->once())
                ->method('cleanupInactiveTabs')
                ->with(30);

        $admin->setTabHandler($handler);
        $admin->autoCleanupTabs = 30;
        $admin->activateSession();
    }

    /**
     * When $autoCleanupTabs is 0 (the default), cleanupInactiveTabs() must
     * never be called even if a handler is set.
     */
    public function testActivateSessionSkipsCleanupWhenAutoCleanupIsZero(): void
    {
        $admin   = $this->getSessionAdminConcrete();
        $handler = $this->createMock(TabHandlerInterface::class);
        $handler->expects($this->never())->method('cleanupInactiveTabs');

        $admin->setTabHandler($handler);
        // autoCleanupTabs stays at its default (0)
        $admin->activateSession();
    }

    /**
     * When no handler is set, activateSession() must complete without error
     * even if $autoCleanupTabs is non-zero.
     */
    public function testActivateSessionSkipsCleanupWhenNoHandlerSet(): void
    {
        $admin = $this->getSessionAdminConcrete();
        $admin->autoCleanupTabs = 30;

        // Must not throw
        $admin->activateSession();

        $this->assertNull($admin->tabHandler);
    }
}
