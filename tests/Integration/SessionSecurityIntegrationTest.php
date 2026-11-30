<?php
declare(strict_types=1);

namespace Seba1rx\SessionAdmin\Tests\Integration;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Session fixation / logout invalidation, checked on the wire against the real library.
 * Old ids are replayed with explicit Cookie headers.
 */
#[Group('integration')]
#[CoversNothing]
class SessionSecurityIntegrationTest extends TestCase
{
    use PhpServerTrait;

    protected function tearDown(): void
    {
        $this->stopServer();
        parent::tearDown();
    }

    /**
     * strict mode x storage/flow variants. Each case = [ini settings, query suffix appended to EVERY request].
     *
     * @return array<string, array{string[], string}>
     */
    public static function variantProvider(): array
    {
        $out = [];
        foreach ([0, 1] as $strict) {
            $ini = ["session.use_strict_mode={$strict}"];
            $out["strict {$strict}"]                     = [$ini, ''];
            $out["strict {$strict} + custom handler"]    = [$ini, 'handler=custom'];
            $out["strict {$strict} + exhaust flow"]      = [$ini, 'flow=exhaust'];
            $out["strict {$strict} + grace 0"]           = [$ini, 'grace=0'];
        }
        return $out;
    }

    /**
     * Reduced matrix for tests that must sleep (expiry): keeps the suite fast.
     *
     * @return array<string, array{string[], string}>
     */
    public static function slowVariantProvider(): array
    {
        return [
            'strict 0'                       => [['session.use_strict_mode=0'], ''],
            'strict 1 + custom handler'      => [['session.use_strict_mode=1'], 'handler=custom'],
        ];
    }

    /**
     * Appends the variant switches to a path.
     *
     * @param string $path  e.g. '/login' or '/logout?regen=1'
     * @param string $extra variant query, e.g. 'handler=custom'
     * @return string
     */
    private function url(string $path, string $extra): string
    {
        if ($extra === '') {
            return $path;
        }
        return $path . (str_contains($path, '?') ? '&' : '?') . $extra;
    }

    /**
     * @param array{cookies: string[]} $response
     * @return void
     */
    private function assertAtMostOneHardenedCookie(array $response, string $step): void
    {
        $this->assertLessThanOrEqual(1, count($response['cookies']), "{$step}: at most one session Set-Cookie");
        foreach ($response['cookies'] as $cookie) {
            $this->assertMatchesRegularExpression('/;\s*HttpOnly/i', $cookie, "{$step}: HttpOnly");
        }
    }

    /**
     * Failure 1: the id the visitor had before logging in must not be authenticated.
     *
     * @param string[] $ini
     */
    #[DataProvider('variantProvider')]
    public function testLoginDoesNotLeaveThePreLoginIdAuthenticated(array $ini, string $x): void
    {
        $this->startServer('security.php', $ini);
        $guest = $this->request($this->url('/whoami', $x));
        $login = $this->request($this->url('/login', $x), $guest['id']);
        $userId = $login['cookieId'] ?? $login['id'];

        $this->assertNotSame($guest['id'], $userId);
        $this->assertCount(1, $login['cookies'], 'login sends exactly one session cookie');
        $this->assertAtMostOneHardenedCookie($login, 'login');
        $this->assertTrue($this->request($this->url('/whoami', $x), $userId)['isUser'], 'new id is logged in');
        $this->assertFalse($this->request($this->url('/whoami', $x), $guest['id'])['isUser'], 'pre-login id must not be logged in');
    }

    /**
     * Failure 2: logout in a request that also hits the random rotation.
     *
     * @param string[] $ini
     */
    #[DataProvider('variantProvider')]
    public function testLogoutWithRandomRotationEndsAsGuest(array $ini, string $x): void
    {
        $this->startServer('security.php', $ini);
        $userId = $this->loginFresh($x === '' ? '' : "?{$x}")[1];

        $logout = $this->request($this->url('/logout?regen=1', $x), $userId);
        $this->assertFalse($logout['isUser'], 'logout request ends as guest');
        $this->assertNotSame($userId, $logout['id'], 'logout request ends with a new id');
        $this->assertCount(1, $logout['cookies']);
        $this->assertSame($logout['id'], $logout['cookieId'], 'the cookie carries the id the request ended with');
        $this->assertAtMostOneHardenedCookie($logout, 'logout');
        $this->assertFalse($this->request($this->url('/whoami', $x), $userId)['isUser'], 'cookie the browser sent is dead');
        $this->assertFalse($this->request($this->url('/whoami', $x), $logout['id'])['isUser']);
    }

    /**
     * Failure 3: an id from before an earlier rotation must die at logout.
     *
     * @param string[] $ini
     */
    #[DataProvider('variantProvider')]
    public function testLogoutKillsIdsFromBeforeAnEarlierRotation(array $ini, string $x): void
    {
        $this->startServer('security.php', $ini);
        $b = $this->loginFresh($x === '' ? '' : "?{$x}")[1];

        $c = $this->request($this->url('/whoami?regen=1', $x), $b)['cookieId'] ?? $b; // B -> C
        $this->assertNotSame($b, $c, 'precondition: the id rotated');

        $this->request($this->url('/logout', $x), $c);

        $this->assertFalse($this->request($this->url('/whoami', $x), $c)['isUser'], 'current id dead after logout');
        $this->assertFalse($this->request($this->url('/whoami', $x), $b)['isUser'], 'id from before the rotation dead after logout');
    }

    /**
     * Plain logout (no rotation in the request) also ends with a new id, with strict mode off too.
     *
     * @param string[] $ini
     */
    #[DataProvider('variantProvider')]
    public function testLogoutIssuesANewIdAndKillsTheOldOne(array $ini, string $x): void
    {
        $this->startServer('security.php', $ini);
        $b = $this->loginFresh($x === '' ? '' : "?{$x}")[1];

        $logout = $this->request($this->url('/logout', $x), $b);
        $this->assertFalse($logout['isUser']);
        $this->assertNotSame($b, $logout['id']);
        $this->assertCount(1, $logout['cookies']);
        $this->assertSame($logout['id'], $logout['cookieId']);
        $this->assertAtMostOneHardenedCookie($logout, 'logout');
        $this->assertFalse($this->request($this->url('/whoami', $x), $b)['isUser']);
    }

    /**
     * Guest data (a cart) moves to the new session at login.
     *
     * @param string[] $ini
     */
    #[DataProvider('variantProvider')]
    public function testGuestDataSurvivesLogin(array $ini, string $x): void
    {
        $this->startServer('security.php', $ini);
        // guests start every request with an empty $_SESSION, so the cart is written in the login request itself
        $guest = $this->request($this->url('/whoami', $x));
        $login = $this->request($this->url('/cart-login', $x), $guest['id']);
        $after = $this->request($this->url('/whoami', $x), $login['cookieId'] ?? $login['id']);

        $this->assertTrue($after['isUser']);
        $this->assertSame('apple', $after['cart'], 'the data moved to the new session');
        $old = $this->request($this->url('/whoami', $x), $guest['id']);
        $this->assertNull($old['cart'], 'the old id keeps neither the data nor the login');
        $this->assertFalse($old['isUser']);
    }

    /**
     * Expiry destroys the session: the expired id ends as a guest with a new id and stays dead.
     *
     * @param string[] $ini
     */
    #[DataProvider('slowVariantProvider')]
    public function testExpiredSessionIsDestroyed(array $ini, string $x): void
    {
        $this->startServer('security.php', $ini);
        $q = $this->url('/whoami?lifetime=1', $x);
        $b = $this->loginFresh('?lifetime=1' . ($x === '' ? '' : "&{$x}"))[1];
        sleep(2);

        $late = $this->request($q, $b);
        $this->assertFalse($late['isUser']);
        $this->assertNotSame($b, $late['id']);
        $this->assertAtMostOneHardenedCookie($late, 'expired request');
        $this->assertFalse($this->request($this->url('/whoami', $x), $b)['isUser']);
    }

    /**
     * Hijacking detection (User-Agent changed) destroys the session for the genuine id as well.
     *
     * @param string[] $ini
     */
    #[DataProvider('variantProvider')]
    public function testHijackingAttemptDestroysTheSession(array $ini, string $x): void
    {
        $this->startServer('security.php', $ini);
        $b = $this->loginFresh($x === '' ? '' : "?{$x}")[1];
        // the fingerprint (IP + User-Agent) is recorded on the first authenticated request
        $this->assertTrue($this->request($this->url('/whoami', $x), $b)['isUser']);

        $thief = $this->request($this->url('/whoami', $x), $b, 'SomethingElse/1.0');
        $this->assertFalse($thief['isUser']);
        $this->assertNotSame($b, $thief['id']);
        $this->assertAtMostOneHardenedCookie($thief, 'hijack request');
        $this->assertFalse($this->request($this->url('/whoami', $x), $b)['isUser'], 'genuine id dead too');
    }

    /**
     * A request still carrying the pre-rotation id keeps the user's session during the grace
     * period and does NOT receive the new id.
     */
    public function testStaleIdKeepsTheSessionDuringGraceWithoutLearningTheNewId(): void
    {
        $this->startServer('security.php', ['session.use_strict_mode=1']);
        $b = $this->loginFresh()[1];
        $c = $this->request('/whoami?regen=1', $b)['cookieId'];

        $stale = $this->request('/whoami', $b);
        $this->assertTrue($stale['isUser'], 'in-flight request is not downgraded to guest');
        $this->assertSame($c, $stale['id']);
        $this->assertSame([], $stale['cookies'], 'no cookie for the successor is sent to the holder of the old id');
        $this->assertTrue($this->request('/whoami', $c)['isUser'], 'the good cookie keeps working');
    }

    /** After the grace period the old id is dead. */
    public function testStaleIdDiesWhenGraceExpires(): void
    {
        $this->startServer('security.php', ['session.use_strict_mode=1']);
        $b = $this->loginFresh()[1];
        $c = $this->request('/whoami?regen=1&grace=1', $b)['cookieId'];
        sleep(2);

        $stale = $this->request('/whoami?grace=1', $b);
        $this->assertFalse($stale['isUser']);
        $this->assertNotSame($c, $stale['id']);
        $this->assertTrue($this->request('/whoami', $c)['isUser'], 'the rotated session itself is unaffected');
    }

    /** Documented cost of $rotationGraceSeconds = 0: a parallel request with the old id ends as guest. */
    public function testWithoutGraceAStaleIdIsTreatedAsGuest(): void
    {
        $this->startServer('security.php', ['session.use_strict_mode=1']);
        $b = $this->loginFresh('?grace=0')[1];
        $this->request('/whoami?regen=1&grace=0', $b);

        $this->assertFalse($this->request('/whoami?grace=0', $b)['isUser']);
    }
}
