<?php
declare(strict_types=1);

namespace Seba1rx\SessionAdmin\Tests\Integration;

/**
 * Starts the fixture app behind `php -S` and replays requests with curl, one explicit
 * Cookie header per request (no cookie jar) so tests can replay OLD session ids.
 */
trait PhpServerTrait
{
    /** @var resource|null */
    private $server = null;
    private int $port = 0;
    private string $store = '';

    /**
     * @param string $fixture file name inside tests/Integration/fixtures
     * @param string[] $ini    extra -d settings
     * @return void
     */
    private function startServer(string $fixture, array $ini = []): void
    {
        if (!function_exists('proc_open') || trim((string) @shell_exec('command -v curl')) === '') {
            $this->markTestSkipped('curl / proc_open not available');
        }
        $sock = stream_socket_server('tcp://127.0.0.1:0');
        $this->port = (int) substr(strrchr((string) stream_socket_get_name($sock, false), ':'), 1);
        fclose($sock);

        $this->store = sys_get_temp_dir() . '/sa-store-' . getmypid() . '-' . $this->port;
        mkdir($this->store);
        putenv('SA_STORE=' . $this->store);

        $cmd = [PHP_BINARY, '-d', 'xdebug.mode=off'];
        foreach ($ini as $setting) {
            array_push($cmd, '-d', $setting);
        }
        array_push($cmd, '-S', "127.0.0.1:{$this->port}", __DIR__ . '/fixtures/' . $fixture);
        $this->server = proc_open($cmd, [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);

        for ($i = 0; $i < 50; $i++) {
            if (@fsockopen('127.0.0.1', $this->port)) {
                return;
            }
            usleep(100000);
        }
        $this->fail('php -S did not start');
    }

    /** @return void */
    private function stopServer(): void
    {
        if (is_resource($this->server)) {
            proc_terminate($this->server);
            proc_close($this->server);
        }
        if ($this->store !== '' && is_dir($this->store)) {
            array_map('unlink', glob($this->store . '/*') ?: []);
            rmdir($this->store);
        }
    }

    /**
     * Sends one request.
     *
     * @param string      $path    e.g. '/login?regen=1'
     * @param string|null $id      session id sent in the Cookie header (null = no cookie)
     * @param string      $agent   User-Agent
     * @return array{isUser: bool, id: string, cart: ?string, cookies: string[], cookieId: ?string}
     *         cookies = raw session Set-Cookie lines; cookieId = id in the last one
     */
    private function request(string $path, ?string $id = null, string $agent = 'IntegrationTest'): array
    {
        $cmd = sprintf(
            'curl -s -i -A %s %s %s',
            escapeshellarg($agent),
            $id !== null ? '-H ' . escapeshellarg("Cookie: FIXSESS={$id}") : '',
            escapeshellarg("http://127.0.0.1:{$this->port}{$path}")
        );
        $out = (string) shell_exec($cmd);
        preg_match_all('/^Set-Cookie:\s*(FIXSESS=([^;\r\n]*)[^\r\n]*)/mi', $out, $m);
        $body = json_decode(trim(substr($out, (int) strrpos($out, "\r\n\r\n"))), true) ?? [];

        return [
            'isUser'   => (bool) ($body['isUser'] ?? false),
            'id'       => (string) ($body['id'] ?? ''),
            'cart'     => $body['cart'] ?? null,
            'cookies'  => $m[1],
            'cookieId' => $m[2] ? end($m[2]) : null,
        ];
    }

    /**
     * Logs a fresh visitor in and returns [guestId, userId].
     *
     * @param string $query extra query string for the login request, e.g. '?handler=custom'
     * @return array{0: string, 1: string}
     */
    private function loginFresh(string $query = ''): array
    {
        $guest = $this->request('/whoami' . $query);
        $login = $this->request('/login' . $query, $guest['id']);
        return [$guest['id'], $login['cookieId'] ?? $login['id']];
    }
}
