<?php
declare(strict_types=1);

namespace Seba1rx\SessionAdmin\Tests\Integration;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Races between login/logout and requests that still carry the replaced id.
 *
 * A request whose id was replaced by login, or buried by logout, must end as a guest and must
 * not be given a cookie (it would overwrite the good one in the browser). Order is forced with
 * file barriers: a request is held after activateSession() (it keeps the session lock) while
 * the other one is verifiably blocked in the handler's flock (/proc/locks).
 */
#[Group('integration')]
#[CoversNothing]
class SessionRaceIntegrationTest extends TestCase
{
    use PhpServerTrait;

    protected function tearDown(): void
    {
        if ($this->multi !== null) {
            curl_multi_close($this->multi);
            $this->multi = null;
        }
        $this->stopServer();
        parent::tearDown();
    }

    /** @return array<string, array{int, string}> strict mode x handler (lock-less / flock) */
    public static function matrix(): array
    {
        $out = [];
        foreach ([0, 1] as $strict) {
            foreach (['custom' => 'lock-less handler', 'files' => 'files handler'] as $handler => $label) {
                $out["strict {$strict}, {$label}"] = [$strict, $handler];
            }
        }
        return $out;
    }

    /** @return array<string, array{int}> */
    public static function strictOnly(): array
    {
        return ['strict 0' => [0], 'strict 1' => [1]];
    }

    /**
     * @param int $strict
     * @return void
     */
    private function boot(int $strict): void
    {
        $this->startServer('security.php', ["session.use_strict_mode={$strict}"], 8);
    }

    private function isUser(string $path, ?string $id): bool
    {
        return $this->request($path, $id)['isUser'];
    }

    /**
     * Raw content of a stored session (tests may look at the store; the library never does).
     *
     * @param string $handler 'custom' | 'files'
     * @param string $id
     * @return string
     */
    private function stored(string $handler, string $id): string
    {
        $file = $handler === 'files' ? "{$this->store}/files/sess_{$id}" : "{$this->store}/{$id}";
        return (string) @file_get_contents($file);
    }

    // ── case 3: a request with the old id arrives AFTER the login ───────────

    #[DataProvider('matrix')]
    public function testRequestWithTheOldIdAfterLoginIsAGuestWithoutCookie(int $strict, string $h): void
    {
        $this->boot($strict);
        $q = "handler={$h}";
        $a = $this->request("/whoami?{$q}")['id'];
        $login = $this->request("/login?{$q}", $a);
        $b = $login['cookieId'];
        $this->assertCount(1, $login['cookies']);
        $this->assertMatchesRegularExpression('/;\s*HttpOnly/i', $login['cookies'][0]);

        $late = $this->request("/whoami?{$q}", $a);

        $this->assertFalse($late['isUser']);
        $this->assertSame([], $late['cookies'], 'the holder of the replaced id gets no cookie: it would overwrite the good one');
        $this->assertTrue($this->isUser("/whoami?{$q}", $b), 'the browser keeps B, which still works');
        $this->assertFalse($this->isUser("/whoami?{$q}", $a));
    }

    // ── case 7: queued in A's lock while the login runs ─────────────────────

    #[DataProvider('strictOnly')]
    public function testRequestQueuedOnTheOldIdDuringLoginIsAGuestWithoutCookie(int $strict): void
    {
        $this->boot($strict);
        $a = $this->request('/whoami?handler=files')['id'];

        $held   = $this->startHeld('/login?handler=files', $a, $k); // holds A's lock after activateSession()
        $queued = $this->startQueued('/whoami?handler=files', $a);  // blocked in flock behind the login
        $this->release($k);
        $login  = $this->finishAsync($held);
        $q      = $this->finishAsync($queued);

        $this->assertNotNull($login['cookieId']);
        $this->assertFalse($q['isUser']);
        $this->assertSame([], $q['cookies'], 'no cookie for the queued request: it would overwrite the new one');
        $this->assertTrue($this->isUser('/whoami?handler=files', $login['cookieId']));
        $this->assertFalse($this->isUser('/whoami?handler=files', $a));
    }

    // ── case 8: queued in B's lock while the logout runs ────────────────────

    /** @return array<string, array{int, bool}> */
    public static function strictAndRotation(): array
    {
        return [
            'strict 0'              => [0, false],
            'strict 1'              => [1, false],
            'strict 0, rotation'    => [0, true],
            'strict 1, rotation'    => [1, true],
        ];
    }

    #[DataProvider('strictAndRotation')]
    public function testRequestQueuedOnAnIdDuringLogoutDoesNotStayAuthenticated(int $strict, bool $rotation): void
    {
        $this->boot($strict);
        [, $b] = $this->loginFresh('?handler=files');
        $this->assertTrue($this->isUser('/whoami?handler=files', $b), 'also records the fingerprint');

        $held   = $this->startHeld('/logout?handler=files', $b, $k);
        $queued = $this->startQueued('/whoami?handler=files' . ($rotation ? '&regen=1' : ''), $b);
        $this->release($k);
        $logout = $this->finishAsync($held);
        $q      = $this->finishAsync($queued);

        $this->assertFalse($logout['isUser']);
        $this->assertCount(1, $logout['cookies']);
        $this->assertFalse($q['isUser'], 'the queued request reads a buried session, not the authenticated one');
        $this->assertSame([], $q['cookies']);
        foreach (array_filter([$b, $logout['cookieId'], $q['cookieId'], $q['id']]) as $id) {
            $this->assertFalse($this->isUser('/whoami?handler=files', $id), "no id may stay authenticated after logout ({$id})");
        }
    }

    // ── cases 12b / 14 / 14b / 16: lifecycle of replaced ids ────────────────

    #[DataProvider('matrix')]
    public function testSecondLoginWithTheSameGuestIdAuthenticatesAndLeavesTheFirstValid(int $strict, string $h): void
    {
        $this->boot($strict);
        $q = "handler={$h}";
        $a  = $this->request("/whoami?{$q}")['id'];
        $b1 = $this->request("/login?{$q}", $a)['cookieId'];
        $second = $this->request("/login?{$q}", $a); // the first response "got lost": A is buried
        $b2 = $second['cookieId'];

        $this->assertNotNull($b2);
        $this->assertCount(1, $second['cookies']);
        $this->assertTrue($this->isUser("/whoami?{$q}", $b1));
        $this->assertTrue($this->isUser("/whoami?{$q}", $b2));
        $this->assertFalse($this->isUser("/whoami?{$q}", $a));
    }

    #[DataProvider('matrix')]
    public function testExpiredTombstoneGivesAnewIdWithCookie(int $strict, string $h): void
    {
        $this->boot($strict);
        $q = "handler={$h}";
        $a = $this->request("/whoami?{$q}")['id'];
        $this->request("/login?{$q}&ttl=-1", $a); // the tombstone is born expired

        $r = $this->request("/whoami?{$q}", $a);
        $this->assertFalse($r['isUser']);
        $this->assertCount(1, $r['cookies']);
        $this->assertNotNull($r['cookieId']);
        $this->assertNotSame($a, $r['cookieId'], 'an expired tombstone is destroyed and the visitor gets a fresh id');
    }

    #[DataProvider('matrix')]
    public function testTombstoneHoldsOnlyTheMarkAndDoesNotChange(int $strict, string $h): void
    {
        $this->boot($strict);
        $q = "handler={$h}";
        $a = $this->request("/whoami?{$q}")['id'];
        $b = $this->request("/cart-login?{$q}", $a)['cookieId'];

        $content = $this->stored($h, $a);
        $this->assertMatchesRegularExpression('/^sessionadmin\|a:1:\{s:13:"replacedUntil";i:\d+;\}$/', $content, 'only the mark: no user, no cart, no pointer');
        $this->assertStringNotContainsString($b, $content);

        $this->request("/whoami?{$q}", $a);
        $this->request("/cart?{$q}", $a);
        $this->assertSame($content, $this->stored($h, $a), 'requests with the old id do not touch the tombstone');
    }

    #[DataProvider('matrix')]
    public function testNoIdStaysAuthenticatedAfterRotationLoginAndLogout(int $strict, string $h): void
    {
        $this->boot($strict);
        $q = "handler={$h}";
        $b = $this->loginFresh("?{$q}")[1];
        $x = $this->request("/whoami?regen=1&{$q}", $b)['cookieId']; // B -> X by random rotation
        $this->assertNotNull($x);
        $c = $this->request("/login?{$q}", $x)['cookieId'];          // a new login replaces X

        $this->assertSame([false, false, true], [
            $this->isUser("/whoami?{$q}", $b), $this->isUser("/whoami?{$q}", $x), $this->isUser("/whoami?{$q}", $c),
        ], 'old ids end in a tombstone or a pointer to one');

        $this->request("/logout?{$q}", $c);
        $this->assertSame([false, false, false], [
            $this->isUser("/whoami?{$q}", $b), $this->isUser("/whoami?{$q}", $x), $this->isUser("/whoami?{$q}", $c),
        ]);
    }

    // ── cases 18 / 18b: a store that refuses writes ─────────────────────────

    #[DataProvider('strictOnly')]
    public function testLogoutOnAStoreThatRefusesWritesStillEndsTheSession(int $strict): void
    {
        $this->boot($strict);
        [, $b] = $this->loginFresh('?handler=custom');
        $this->assertTrue($this->isUser('/whoami?handler=custom', $b));

        $this->request('/logout?handler=custom&failwrite=1', $b); // no tombstone can be written: the session must be deleted

        $this->assertFalse($this->isUser('/whoami?handler=custom', $b));
    }

    #[DataProvider('strictOnly')]
    public function testLoginOnAStoreThatRefusesWritesFailsClosed(int $strict): void
    {
        $this->boot($strict);
        $a = $this->request('/whoami?handler=custom')['id'];

        $r = $this->request('/login?handler=custom&failwrite=1', $a);

        $this->assertNotNull($r['threw'], 'the login throws instead of authenticating');
        $this->assertFalse($r['isUser']);
        $this->assertFalse($this->isUser('/whoami?handler=custom', $a));
    }

    // ── the process dies half way ───────────────────────────────────────────

    /**
     * Number of stored records that hold an authenticated session.
     *
     * @return int
     */
    private function authenticatedRecords(): int
    {
        $n = 0;
        foreach (glob("{$this->store}/{,files/sess_}*", GLOB_BRACE) ?: [] as $file) {
            if (is_file($file) && str_contains((string) file_get_contents($file), '"isUser";b:1')) {
                $n++;
            }
        }
        return $n;
    }

    #[DataProvider('matrix')]
    public function testProcessDeathAfterLoginOrLogoutLeavesNothingAuthenticated(int $strict, string $h): void
    {
        if (!function_exists('posix_kill')) {
            $this->markTestSkipped('posix extension not available');
        }
        $this->boot($strict);
        $q = "handler={$h}";

        // login: the tombstone is written, the new session never is
        $a = $this->request("/whoami?{$q}")['id'];
        $this->request("/cart-login?{$q}&die=1", $a);
        $this->assertSame(0, $this->authenticatedRecords(), 'a login that died leaves nothing authenticated');
        $this->assertFalse($this->isUser("/whoami?{$q}", $a));

        // logout: the tombstone is written before the process dies
        [, $b] = $this->loginFresh("?{$q}");
        $this->assertTrue($this->isUser("/whoami?{$q}", $b));
        $this->assertSame(1, $this->authenticatedRecords());
        $this->request("/logout?{$q}&die=1", $b);
        $this->assertSame(0, $this->authenticatedRecords(), 'a logout that died leaves nothing authenticated');
        $this->assertFalse($this->isUser("/whoami?{$q}", $b));
    }

    // ── output already sent ─────────────────────────────────────────────────

    #[DataProvider('matrix')]
    public function testLoginAfterOutputWasSentThrowsAndKeepsTheData(int $strict, string $h): void
    {
        $this->boot($strict);
        $q = "handler={$h}";
        $a = $this->request("/whoami?{$q}")['id'];

        $r = $this->request("/cart-login?{$q}&early=1", $a);

        $this->assertNotNull($r['threw']);
        $this->assertFalse($r['isUser']);
        $this->assertSame('apple', $r['cart'], 'the data of the request is intact');
        $this->assertSame($a, $r['id'], 'the id was not replaced');
        $this->assertFalse($this->isUser("/whoami?{$q}", $a));
        $this->assertSame($a, $this->request("/whoami?{$q}", $a)['id'], 'A is not buried: the failed login left it usable');
    }
}
