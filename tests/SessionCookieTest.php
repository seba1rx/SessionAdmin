<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Seba1rx\SessionAdmin\Session;
use Seba1rx\SessionAdmin\SessionAdmin;
use Seba1rx\SessionAdmin\Tests\SessionTestable;

/**
 * Verifies how many session cookies the library asks to send, and with which attributes.
 *
 * PHP itself sends the Set-Cookie whenever the session id is new or regenerated; the
 * library only sends a refresh cookie when the browser's id is kept (sliding expiration).
 * Either way a request must end up with exactly one session Set-Cookie, carrying the
 * attributes of session_get_cookie_params() plus HttpOnly. The wire-level check lives in
 * Integration/CookieIntegrationTest.
 */
#[CoversClass(Session::class)]
#[CoversClass(SessionAdmin::class)]
class SessionCookieTest extends TestCase
{
    private const NAME = 'COOKIETEST';

    private string $savedStrict;
    private string $savedSameSite;

    protected function setUp(): void
    {
        parent::setUp();
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        $this->savedStrict   = (string) ini_get('session.use_strict_mode');
        $this->savedSameSite = (string) ini_get('session.cookie_samesite');

        session_id(bin2hex(random_bytes(16)));
        $_SESSION = [];
        $_COOKIE  = [];
        $_SERVER  = [
            'REMOTE_ADDR'     => '192.168.1.100',
            'HTTP_USER_AGENT' => 'PHPUnit',
            'SERVER_NAME'     => 'localhost',
        ];
    }

    protected function tearDown(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        ini_set('session.use_strict_mode', $this->savedStrict);
        ini_set('session.cookie_samesite', $this->savedSameSite);
        parent::tearDown();
    }

    /**
     * Concrete test double using the shared SessionTestable I/O overrides.
     *
     * @return SessionTestable
     */
    private function makeSession(): SessionTestable
    {
        return new class extends SessionTestable {
            public function __construct()
            {
                $this->sessionName     = 'COOKIETEST';
                $this->sessionLifetime = 1800;
            }
        };
    }

    /**
     * Returns a session whose browser already holds a cookie for the id PHP will resume.
     *
     * @return SessionTestable
     */
    private function makeReturningSession(): SessionTestable
    {
        $admin = $this->makeSession();
        $admin->incoming[self::NAME] = session_id();
        return $admin;
    }

    /**
     * Asserts the cookie carries the attributes PHP uses plus HttpOnly.
     *
     * @param array $cookie
     * @return void
     */
    private function assertHardenedCookie(array $cookie): void
    {
        $this->assertSame(self::NAME, $cookie['name']);
        $this->assertSame('/', $cookie['path']);
        $this->assertSame('localhost', $cookie['domain']);
        $this->assertTrue($cookie['httponly']);
        $this->assertEqualsWithDelta(time() + 1800, $cookie['expires'], 5);

        $params = session_get_cookie_params();
        $this->assertSame($params['path'], $cookie['path']);
        $this->assertSame($params['domain'], $cookie['domain']);
        $this->assertSame($params['secure'], $cookie['secure']);
        $this->assertSame($params['samesite'], $cookie['samesite']);
    }

    // ── Scenario 1: first guest request ─────────────────────────────────────

    public function testFirstGuestRequestEmitsNoManualCookie(): void
    {
        $admin = $this->makeSession();
        $admin->activateSession();

        // PHP sends the cookie for the brand new id; the library must not add a second one.
        $this->assertSame([], $admin->emitted);

        $params = session_get_cookie_params();
        $this->assertTrue($params['httponly']);
        $this->assertSame('localhost', $params['domain']);
        $this->assertSame(1800, $params['lifetime']);
    }

    // ── Scenario 2: normal request with cookie ──────────────────────────────

    public function testNormalRequestEmitsExactlyOneHardenedCookie(): void
    {
        $admin = $this->makeReturningSession();
        $id    = session_id();
        $admin->activateSession();

        $this->assertCount(1, $admin->emitted);
        $this->assertSame($id, $admin->emitted[0]['value']);
        $this->assertHardenedCookie($admin->emitted[0]);
        $this->assertFalse($admin->emitted[0]['secure']);
    }

    public function testNormalRequestOverHttpsMarksCookieSecure(): void
    {
        $_SERVER['HTTPS'] = 'on';
        $admin = $this->makeReturningSession();
        $admin->activateSession();

        $this->assertCount(1, $admin->emitted);
        $this->assertTrue($admin->emitted[0]['secure']);
        $this->assertHardenedCookie($admin->emitted[0]);
    }

    public function testRefreshCookieInheritsSameSiteFromPhpParams(): void
    {
        ini_set('session.cookie_samesite', 'Lax');
        $admin = $this->makeReturningSession();
        $admin->activateSession();

        $this->assertCount(1, $admin->emitted);
        $this->assertSame('Lax', $admin->emitted[0]['samesite']);
        $this->assertHardenedCookie($admin->emitted[0]);
    }

    public function testRepeatedBootInSameRequestDoesNotDuplicateCookie(): void
    {
        $admin = $this->makeReturningSession();
        $admin->activateSession();
        $admin->callRefreshSessionCookie();
        $admin->callSetSessionTime();

        $this->assertCount(1, $admin->emitted);
    }

    public function testRefreshSessionCookieIsNoOpWithoutActiveSession(): void
    {
        $admin = $this->makeReturningSession();
        $admin->callRefreshSessionCookie();

        $this->assertSame([], $admin->emitted);
    }

    // ── Scenario 3: createUserSession() ─────────────────────────────────────

    public function testLoginOnFirstRequestEmitsNoManualCookie(): void
    {
        $admin = $this->makeSession();
        $admin->activateSession();
        $old = session_id();
        $admin->createUserSession(7);

        $this->assertNotSame($old, session_id());
        $this->assertSame([], $admin->emitted, 'PHP sends the cookie for the regenerated id');
    }

    public function testLoginAddsNoCookieOnTopOfTheRefresh(): void
    {
        $admin = $this->makeReturningSession();
        $admin->activateSession();
        $this->assertCount(1, $admin->emitted);

        $old = session_id();
        $admin->createUserSession(7);

        $this->assertNotSame($old, session_id());
        // Still the single refresh cookie of the boot; PHP's regenerate cookie replaces it on the wire.
        $this->assertCount(1, $admin->emitted);
        $this->assertSame($old, $admin->emitted[0]['value']);
    }

    // ── Scenario 4: terminate() ─────────────────────────────────────────────

    public function testTerminateKeepsExactlyOneCookieWhenIdIsReused(): void
    {
        ini_set('session.use_strict_mode', '0');
        $admin = $this->makeReturningSession();
        $admin->terminateRedirects = false;
        $admin->activateSession();
        $admin->createUserSession(7);
        $admin->terminate();

        $this->assertFalse($_SESSION['sessionadmin']['isUser']);
        $this->assertCount(1, $admin->emitted);
        $this->assertHardenedCookie($admin->emitted[0]);
    }

    public function testTerminateWithStrictModeAddsNoStaleCookie(): void
    {
        ini_set('session.use_strict_mode', '1');
        $admin = $this->makeSession();
        $admin->terminateRedirects = false;
        $admin->activateSession();
        $admin->createUserSession(7);
        $admin->terminate();

        // Strict mode makes PHP issue a fresh id (and its own cookie) after destroy.
        $this->assertSame([], $admin->emitted);
    }

    // ── setCookie() wrapper ─────────────────────────────────────────────────

    public function testSetCookieAcceptsOptionsArray(): void
    {
        $admin = $this->makeSession();
        $m = new \ReflectionMethod($admin, 'setCookie');
        $m->invoke($admin, 'x', 'v', ['expires' => 10, 'path' => '/p', 'httponly' => true, 'samesite' => 'Strict']);

        $c = $admin->emitted[0];
        $this->assertSame('/p', $c['path']);
        $this->assertTrue($c['httponly']);
        $this->assertSame('Strict', $c['samesite']);
    }

    public function testSetCookieLegacyPositionalFormStillWorks(): void
    {
        $admin = $this->makeSession();
        $m = new \ReflectionMethod($admin, 'setCookie');
        $m->invoke($admin, 'x', 'v', 99, '/', 'example.com', true, true);

        $c = $admin->emitted[0];
        $this->assertSame(99, $c['expiresOrOptions']);
        $this->assertSame('example.com', $c['domain']);
        $this->assertTrue($c['secure']);
    }
}
