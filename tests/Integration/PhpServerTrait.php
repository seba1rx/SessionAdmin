<?php
declare(strict_types=1);

namespace Seba1rx\SessionAdmin\Tests\Integration;

/**
 * Starts the fixture app behind `php -S` and replays requests with curl, one explicit
 * Cookie header per request (no cookie jar) so tests can replay OLD session ids.
 *
 * Concurrency tests use several php -S workers, file barriers (BAR/<key>.in / .go) and, to know
 * that a request is really queued in a flock, /proc/locks. No sleeps order the races.
 */
trait PhpServerTrait
{
    /** @var resource|null */
    private $server = null;
    private int $port = 0;
    private string $store = '';
    private string $bar = '';
    private int $barSeq = 0;
    /** @var \CurlMultiHandle|null */
    private $multi = null;

    /**
     * @param string $fixture file name inside tests/Integration/fixtures
     * @param string[] $ini    extra -d settings
     * @param int $workers     php -S workers (> 1 for concurrency tests)
     * @return void
     */
    private function startServer(string $fixture, array $ini = [], int $workers = 1): void
    {
        if (!function_exists('proc_open') || trim((string) @shell_exec('command -v curl')) === '') {
            $this->markTestSkipped('curl / proc_open not available');
        }
        $sock = stream_socket_server('tcp://127.0.0.1:0');
        $this->port = (int) substr(strrchr((string) stream_socket_get_name($sock, false), ':'), 1);
        fclose($sock);

        $this->store = sys_get_temp_dir() . '/sa-store-' . getmypid() . '-' . $this->port;
        $this->bar   = $this->store . '-bar';
        mkdir($this->store);
        mkdir($this->bar);
        putenv('SA_STORE=' . $this->store);
        putenv('BAR=' . $this->bar);
        putenv('PHP_CLI_SERVER_WORKERS=' . $workers);

        $cmd = [PHP_BINARY, '-d', 'xdebug.mode=off', '-d', 'output_buffering=0'];
        foreach ($ini as $setting) {
            array_push($cmd, '-d', $setting);
        }
        array_push($cmd, '-S', "127.0.0.1:{$this->port}", __DIR__ . '/fixtures/' . $fixture);
        $this->server = proc_open($cmd, [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        putenv('PHP_CLI_SERVER_WORKERS');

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
        foreach ([$this->store, $this->bar] as $dir) {
            if ($dir !== '' && is_dir($dir)) {
                $this->removeTree($dir);
            }
        }
    }

    /**
     * @param string $dir
     * @return void
     */
    private function removeTree(string $dir): void
    {
        foreach (scandir($dir) ?: [] as $f) {
            if ($f === '.' || $f === '..') {
                continue;
            }
            is_dir("$dir/$f") ? $this->removeTree("$dir/$f") : @unlink("$dir/$f");
        }
        @rmdir($dir);
    }

    /**
     * Parses a raw HTTP response (headers + body) from the fixture.
     *
     * @param string $out
     * @return array{isUser: bool, id: string, cart: ?string, threw: ?string, cookies: string[], cookieId: ?string}
     */
    private function parseResponse(string $out): array
    {
        $pos     = strpos($out, "\r\n\r\n");
        $headers = $pos === false ? $out : substr($out, 0, $pos);
        $body    = $pos === false ? '' : substr($out, $pos + 4);
        preg_match_all('/^Set-Cookie:\s*(FIXSESS=([^;\r\n]*)[^\r\n]*)/mi', $headers, $m);
        $json = json_decode(substr($body, (int) strpos($body, '{')), true) ?? [];

        return [
            'isUser'   => (bool) ($json['isUser'] ?? false),
            'id'       => (string) ($json['id'] ?? ''),
            'cart'     => $json['cart'] ?? null,
            'threw'    => $json['threw'] ?? null,
            'cookies'  => $m[1],
            'cookieId' => $m[2] ? end($m[2]) : null,
        ];
    }

    /**
     * Sends one request.
     *
     * @param string      $path    e.g. '/login?regen=1'
     * @param string|null $id      session id sent in the Cookie header (null = no cookie)
     * @param string      $agent   User-Agent
     * @return array{isUser: bool, id: string, cart: ?string, threw: ?string, cookies: string[], cookieId: ?string}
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
        return $this->parseResponse((string) shell_exec($cmd));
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

    // ── concurrency helpers ─────────────────────────────────────────────────

    /**
     * Returns a barrier/marker key unique in the whole run.
     *
     * @return string
     */
    private function newKey(): string
    {
        return 'k' . (++$this->barSeq) . '-' . bin2hex(random_bytes(4));
    }

    /**
     * Waits for a file to appear. A timeout is a test ERROR, never a pass.
     *
     * @param string $file
     * @return void
     */
    private function waitForFile(string $file): void
    {
        for ($i = 0; $i < 1000; $i++) {
            clearstatcache();
            if (is_file($file)) {
                return;
            }
            $this->pump();
            usleep(5000);
        }
        $this->fail("barrier timeout: {$file}");
    }

    /** @return void */
    private function pump(): void
    {
        if ($this->multi !== null) {
            curl_multi_exec($this->multi, $running);
        }
    }

    /**
     * Starts a request without waiting for the answer.
     *
     * @param string      $path
     * @param string|null $id
     * @return \CurlHandle
     */
    private function startAsync(string $path, ?string $id): \CurlHandle
    {
        if (!extension_loaded('curl')) {
            $this->markTestSkipped('curl extension not available');
        }
        $this->multi ??= curl_multi_init();
        $h = curl_init("http://127.0.0.1:{$this->port}{$path}");
        curl_setopt_array($h, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 30,
            CURLOPT_USERAGENT => 'IntegrationTest',
        ]);
        if ($id !== null) {
            curl_setopt($h, CURLOPT_COOKIE, "FIXSESS={$id}");
        }
        curl_multi_add_handle($this->multi, $h);
        $this->pump();
        return $h;
    }

    /**
     * Waits for an async request and returns its parsed response.
     *
     * @param \CurlHandle $h
     * @return array{isUser: bool, id: string, cart: ?string, threw: ?string, cookies: string[], cookieId: ?string}
     */
    private function finishAsync(\CurlHandle $h): array
    {
        do {
            curl_multi_exec($this->multi, $running);
            curl_multi_select($this->multi, 0.05);
            $done = false;
            while ($info = curl_multi_info_read($this->multi)) {
                if ($info['handle'] === $h) {
                    $done = true;
                }
            }
        } while (!$done && $running);
        $out = (string) curl_multi_getcontent($h);
        curl_multi_remove_handle($this->multi, $h);
        return $this->parseResponse($out);
    }

    /**
     * Releases a request held by ?sync=<key>, after it reported being in.
     *
     * @param string $key
     * @return void
     */
    private function release(string $key): void
    {
        touch("{$this->bar}/{$key}.go");
    }

    /**
     * Starts a request held at a barrier (it holds the session lock) and waits until it is there.
     *
     * @param string      $path  without the sync switch
     * @param string|null $id
     * @param string      $key   receives the barrier key
     * @return \CurlHandle
     */
    private function startHeld(string $path, ?string $id, ?string &$key): \CurlHandle
    {
        $key = $this->newKey();
        $h = $this->startAsync($path . (str_contains($path, '?') ? '&' : '?') . "sync={$key}", $id);
        $this->waitForFile("{$this->bar}/{$key}.in");
        return $h;
    }

    /**
     * Starts a request that will block in the session handler's read() (flock) and waits until it
     * is really blocked: the marker proves it reached read(), /proc/locks proves the flock waits.
     *
     * @param string $path    must carry the handler switch, e.g. '/whoami?handler=files'
     * @param string $id      session id; its session file must already exist
     * @return \CurlHandle
     */
    private function startQueued(string $path, string $id): \CurlHandle
    {
        $inode = fileinode("{$this->store}/files/sess_{$id}");
        $sig   = $this->newKey();
        $h     = $this->startAsync($path . (str_contains($path, '?') ? '&' : '?') . "sig={$sig}", $id);
        $this->waitForFile("{$this->bar}/{$sig}.reading");
        for ($i = 0; $i < 1000; $i++) {
            $this->pump();
            foreach (file('/proc/locks') ?: [] as $line) {
                if (str_contains($line, '->') && preg_match('/:' . $inode . ' /', $line)) {
                    return $h;
                }
            }
            usleep(5000);
        }
        $this->fail('the request never blocked on the session flock');
    }
}
