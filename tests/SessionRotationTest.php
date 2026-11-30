<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Seba1rx\SessionAdmin\Exceptions\SessionAdminException;
use Seba1rx\SessionAdmin\Session;
use Seba1rx\SessionAdmin\SessionAdmin;
use Seba1rx\SessionAdmin\Tests\SessionTestable;

/**
 * Session id rotation: login (fixation), logout/expiry/hijack (destroy), random rotation
 * and its grace pointer. Old ids are inspected by re-opening them ("peek") with strict mode off.
 */
#[CoversClass(Session::class)]
#[CoversClass(SessionAdmin::class)]
class SessionRotationTest extends TestCase
{
    private const NAME = 'ROTATIONTEST';

    private string $savedStrict;

    protected function setUp(): void
    {
        parent::setUp();
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        $this->savedStrict = (string) ini_get('session.use_strict_mode');
        ini_set('session.use_strict_mode', '0');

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
        parent::tearDown();
    }

    /**
     * Builds a session object for one "request".
     *
     * @param int         $chance percentage of random rotation
     * @param int         $grace  grace seconds
     * @param string|null $cookie id the browser sends (null = first visit)
     * @return SessionTestable
     */
    private function makeSession(int $chance = 0, int $grace = 30, ?string $cookie = null): SessionTestable
    {
        $admin = new class($chance, $grace) extends SessionTestable {
            public function __construct(int $chance, int $grace)
            {
                $this->sessionName          = 'ROTATIONTEST';
                $this->sessionLifetime      = 1800;
                $this->terminateRedirects   = false;
                $this->rotationChance       = $chance;
                $this->rotationGraceSeconds = $grace;
            }
        };
        if ($cookie !== null) {
            $admin->incoming[self::NAME] = $cookie;
            if (session_status() !== PHP_SESSION_ACTIVE) {
                session_id($cookie);
            }
        }
        return $admin;
    }

    /**
     * Ends the current request (session written and closed) and returns its id.
     *
     * @return string
     */
    private function endRequest(): string
    {
        $id = session_id();
        session_write_close();
        $_SESSION = [];
        return $id;
    }

    /**
     * Reads what is stored under an id, without going through the library.
     *
     * @param string $id
     * @return array
     */
    private function peek(string $id): array
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        session_id($id);
        session_start();
        $data = $_SESSION;
        session_write_close();
        $_SESSION = [];
        return $data;
    }

    /**
     * Logs a fresh visitor in, returns the authenticated id (request ended).
     *
     * @return string
     */
    private function loginAndEnd(): string
    {
        $admin = $this->makeSession();
        $admin->activateSession();
        $admin->createUserSession(5);
        return $this->endRequest();
    }

    // ── random rotation configuration ───────────────────────────────────────

    public function testRandomRotationIsOffByDefault(): void
    {
        $admin = $this->makeSession();
        for ($i = 0; $i < 300; $i++) {
            $this->assertFalse($admin->callShouldRandomlyRegenerate());
        }
    }

    public function testRotationChanceOf100AlwaysRotates(): void
    {
        $admin = $this->makeSession(100);
        $this->assertTrue($admin->callShouldRandomlyRegenerate());
    }

    // ── login ───────────────────────────────────────────────────────────────

    public function testLoginDeletesTheOldSessionAndAuthenticatesTheNewOne(): void
    {
        $admin = $this->makeSession();
        $admin->activateSession();
        $old = session_id();
        $admin->createUserSession(5);
        $new = $this->endRequest();

        $this->assertNotSame($old, $new);
        $this->assertSame([], $this->peek($old), 'old id keeps nothing');
        $this->assertTrue($this->peek($new)['sessionadmin']['isUser']);
    }

    public function testLoginRotatesBeforeMarkingTheSessionAuthenticated(): void
    {
        $admin = new class extends SessionTestable {
            public array $isUserWhenRotating = [];
            public function __construct() { $this->sessionName = 'ROTATIONTEST'; }
            protected function replaceSessionId(): void
            {
                $this->isUserWhenRotating[] = $_SESSION['sessionadmin']['isUser'] ?? null;
                parent::replaceSessionId();
            }
        };
        $admin->activateSession();
        $admin->createUserSession(5);

        $this->assertSame([false], $admin->isUserWhenRotating, 'isUser must still be false when the id is rotated');
    }

    public function testGuestDataMovesToTheNewSessionAtLogin(): void
    {
        $admin = $this->makeSession();
        $admin->activateSession();
        $_SESSION['cart'] = 'apple';
        $admin->createUserSession(5);

        $this->assertSame('apple', $_SESSION['cart']);
    }

    public function testLoginFailsClosedWhenTheIdCannotBeReplaced(): void
    {
        $admin = $this->makeSession();
        $admin->activateSession();
        session_write_close(); // no active session: session_regenerate_id() returns false

        set_error_handler(static fn() => true); // swallow PHP's own warning
        try {
            $this->expectException(SessionAdminException::class);
            $admin->createUserSession(5);
        } finally {
            restore_error_handler();
            $this->assertFalse($_SESSION['sessionadmin']['isUser'] ?? false, 'must not be authenticated');
        }
    }

    // ── logout / destroy ────────────────────────────────────────────────────

    public function testTerminateDoesNotResumeTheIdTheBrowserSent(): void
    {
        $b = $this->loginAndEnd();

        $admin = $this->makeSession(0, 30, $b);
        $admin->activateSession();
        $admin->terminate();
        $final = $this->endRequest();

        $this->assertNotSame($b, $final, 'a new id, also with strict mode off');
        $this->assertArrayNotHasKey('isUser', array_filter($this->peek($b)['sessionadmin'] ?? []) , 'old id not authenticated');
        $this->assertEmpty($this->peek($b)['sessionadmin']['isUser'] ?? false);
        $this->assertEmpty($this->peek($final)['sessionadmin']['isUser'] ?? false);
    }

    public function testTerminateInARotatingRequestKillsBothIds(): void
    {
        $b = $this->loginAndEnd();

        $admin = $this->makeSession(100, 30, $b); // activateSession() rotates B -> C
        $admin->activateSession();
        $c = session_id();
        $this->assertNotSame($b, $c, 'precondition: rotated');
        $admin->terminate();
        $final = $this->endRequest();

        foreach ([$b, $c, $final] as $id) {
            $this->assertEmpty($this->peek($id)['sessionadmin']['isUser'] ?? false, "id {$id} must not be authenticated");
        }
        $this->assertNotContains($final, [$b, $c]);
    }

    public function testExpiredSessionIsDestroyedWithANewId(): void
    {
        $b = $this->loginAndEnd();
        $stored = $this->peek($b);
        $stored['sessionadmin']['time_atRequest'] = time() - 5000; // idle for longer than the lifetime
        session_id($b); session_start(); $_SESSION = $stored; session_write_close();

        $admin = $this->makeSession(0, 30, $b);
        $admin->activateSession();
        $final = $this->endRequest();

        $this->assertNotSame($b, $final);
        $this->assertEmpty($this->peek($b)['sessionadmin']['isUser'] ?? false);
    }

    public function testHijackingAttemptDestroysTheSessionWithANewId(): void
    {
        $b = $this->loginAndEnd();
        $first = $this->makeSession(0, 30, $b); // records the fingerprint
        $first->activateSession();
        $this->endRequest();

        $_SERVER['HTTP_USER_AGENT'] = 'SomethingElse';
        $thief = $this->makeSession(0, 30, $b);
        $thief->activateSession();
        $final = $this->endRequest();

        $this->assertNotSame($b, $final);
        $this->assertEmpty($this->peek($b)['sessionadmin']['isUser'] ?? false);
    }

    // ── random rotation + grace pointer ─────────────────────────────────────

    public function testRotationWithGraceLeavesAPointerNotData(): void
    {
        $b = $this->loginAndEnd();
        $admin = $this->makeSession(100, 30, $b);
        $admin->activateSession();
        $c = $this->endRequest();

        $this->assertNotSame($b, $c);
        $stub = $this->peek($b);
        $this->assertSame($c, $stub['sessionadmin']['rotatedTo']);
        $this->assertArrayNotHasKey('isUser', $stub['sessionadmin'], 'the old id holds no authenticated data');
        $this->assertTrue($this->peek($c)['sessionadmin']['isUser']);
    }

    public function testRotationWithoutGraceDeletesTheOldSession(): void
    {
        $b = $this->loginAndEnd();
        $admin = $this->makeSession(100, 0, $b);
        $admin->activateSession();
        $c = $this->endRequest();

        $this->assertNotSame($b, $c);
        $this->assertSame([], $this->peek($b));
    }

    public function testRequestWithARotatedIdFollowsTheSuccessorWithoutCookie(): void
    {
        $b = $this->loginAndEnd();
        $this->makeSession(100, 30, $b)->activateSession();
        $c = $this->endRequest();

        $stale = $this->makeSession(0, 30, $b);
        $stale->activateSession();

        $this->assertSame($c, session_id());
        $this->assertTrue($_SESSION['sessionadmin']['isUser']);
        $this->assertSame([], $stale->emitted, 'the holder of the old id is not given the new one');
        $this->assertSame('1', ini_get('session.use_cookies'), 'use_cookies restored');
    }

    public function testExpiredPointerIsDestroyed(): void
    {
        $b = $this->loginAndEnd();
        $this->makeSession(100, 30, $b)->activateSession();
        $c = $this->endRequest();
        session_id($b); session_start();
        $_SESSION['sessionadmin']['rotatedUntil'] = time() - 1;
        session_write_close();

        $stale = $this->makeSession(0, 30, $b);
        $stale->activateSession();

        $this->assertFalse($_SESSION['sessionadmin']['isUser']);
        $this->assertNotContains(session_id(), [$b, $c]);
        $this->endRequest();
        $this->assertTrue($this->peek($c)['sessionadmin']['isUser'], 'the rotated session is untouched');
    }

    public function testPointerDiesWithTheSuccessorAtLogout(): void
    {
        $b = $this->loginAndEnd();
        $this->makeSession(100, 30, $b)->activateSession();
        $c = $this->endRequest();

        $out = $this->makeSession(0, 30, $c);
        $out->activateSession();
        $out->terminate();
        $this->endRequest();

        $stale = $this->makeSession(0, 30, $b);
        $stale->activateSession();
        $this->assertFalse($_SESSION['sessionadmin']['isUser'], 'old id leads to a guest after logout');
    }
}
