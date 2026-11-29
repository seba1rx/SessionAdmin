<?php
declare(strict_types=1);

namespace Seba1rx\SessionAdmin\Tests\Integration;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Wire-level check: boots the real library behind `php -S` and inspects the raw
 * Set-Cookie headers with curl. Skipped when curl or the PHP binary is unavailable.
 *
 * Run only these with: phpunit --group integration
 */
#[Group('integration')]
#[CoversNothing]
class CookieIntegrationTest extends TestCase
{
    /** @var resource|null */
    private $server = null;
    private int $port = 0;
    private string $jar = '';

    protected function setUp(): void
    {
        parent::setUp();
        if (!function_exists('proc_open') || trim((string) @shell_exec('command -v curl')) === '') {
            $this->markTestSkipped('curl / proc_open not available');
        }
    }

    protected function tearDown(): void
    {
        if (is_resource($this->server)) {
            proc_terminate($this->server);
            proc_close($this->server);
        }
        if ($this->jar !== '' && is_file($this->jar)) {
            unlink($this->jar);
        }
        parent::tearDown();
    }

    /**
     * Starts php -S with the given extra ini settings and waits until it answers.
     *
     * @param string[] $ini e.g. ['session.use_strict_mode=1']
     * @return void
     */
    private function startServer(array $ini = []): void
    {
        $sock = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        $this->port = (int) substr(strrchr((string) stream_socket_get_name($sock, false), ':'), 1);
        fclose($sock);

        $cmd = [PHP_BINARY, '-d', 'xdebug.mode=off'];
        foreach ($ini as $setting) {
            array_push($cmd, '-d', $setting);
        }
        array_push($cmd, '-S', "127.0.0.1:{$this->port}", __DIR__ . '/fixtures/app.php');

        $this->server = proc_open($cmd, [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        $this->jar    = sys_get_temp_dir() . '/sessionadmin-jar-' . getmypid() . '-' . $this->port . '.txt';

        for ($i = 0; $i < 50; $i++) {
            if (@fsockopen('127.0.0.1', $this->port)) {
                return;
            }
            usleep(100000);
        }
        $this->fail('php -S did not start');
    }

    /**
     * Requests a path keeping cookies in the jar; returns the session Set-Cookie header lines.
     *
     * @param string $path
     * @return string[]
     */
    private function sessionCookies(string $path): array
    {
        $out = shell_exec(sprintf(
            'curl -s -i -b %1$s -c %1$s %2$s',
            escapeshellarg($this->jar),
            escapeshellarg("http://127.0.0.1:{$this->port}{$path}")
        ));
        preg_match_all('/^Set-Cookie:\s*(FIXSESS=[^\r\n]*)/mi', (string) $out, $m);
        return $m[1];
    }

    /**
     * @param string[] $cookies
     * @return void
     */
    private function assertSingleHardenedCookie(array $cookies, string $step): void
    {
        $this->assertCount(1, $cookies, "{$step}: exactly one session Set-Cookie, got: " . implode(' | ', $cookies));
        $this->assertMatchesRegularExpression('/;\s*HttpOnly/i', $cookies[0], "{$step}: HttpOnly");
        $this->assertMatchesRegularExpression('/;\s*domain=127\.0\.0\.1/i', $cookies[0], "{$step}: domain");
        $this->assertMatchesRegularExpression('/;\s*path=\//i', $cookies[0], "{$step}: path");
        $this->assertMatchesRegularExpression('/;\s*expires=/i', $cookies[0], "{$step}: expires");
    }

    /**
     * @return array<string, array{string[]}>
     */
    public static function iniProvider(): array
    {
        return [
            'defaults'                       => [[]],
            'cookie_lifetime > 0'            => [['session.cookie_lifetime=1000']],
            'strict mode'                    => [['session.use_strict_mode=1']],
            'strict mode + cookie_lifetime'  => [['session.use_strict_mode=1', 'session.cookie_lifetime=1000']],
        ];
    }

    /**
     * @param string[] $ini
     * @return void
     */
    #[DataProvider('iniProvider')]
    public function testExactlyOneHardenedSessionCookiePerRequest(array $ini): void
    {
        $this->startServer($ini);

        foreach (['/' /* first guest */, '/' /* normal */, '/login', '/' /* normal after login */, '/logout', '/' /* after logout */] as $i => $path) {
            $this->assertSingleHardenedCookie($this->sessionCookies($path), "step {$i} ({$path})");
        }
    }
}
