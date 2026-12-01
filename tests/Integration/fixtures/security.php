<?php
/**
 * Fixture front controller for the session-security integration tests (php -S).
 *
 * Routes: /whoami, /cart (stores guest data), /cart-login (guest data + login in one request),
 *         /login, /logout.
 * Query switches (all optional):
 *   regen=1        force the random regeneration branch (never left to chance; fires once)
 *   lifetime=N     session lifetime in seconds
 *   grace=N        $rotationGraceSeconds
 *   ttl=N          $replacedIdTtl (tombstone lifetime)
 *   handler=custom lock-less SessionHandlerInterface (dir in env SA_STORE)
 *   handler=files  PHP's file handler (with flock) behind a thin subclass
 *   flow=exhaust   mimic Exhaust: session_write_close() after activateSession(), reopen
 *                  with session_id()/session_start(['cache_limiter' => '']) before login/logout
 *   sync=K         after activateSession(): touch BAR/K.in and wait for BAR/K.go (holds the session lock)
 *   sig=K          the handler touches BAR/K.reading right before read() (a flock may block there)
 *   failwrite=1    lock-less handler: write() fails
 *   early=1        send output before the action (session id can no longer be replaced)
 *   die=1          kill the process right after the action (nothing is written afterwards)
 * Hijack tests send a different User-Agent header.
 */
require __DIR__ . '/../../../vendor/autoload.php';

define('BAR', (string) getenv('BAR'));

/** Touches the "about to read" marker used by tests to know a request reached the (possibly blocking) read. */
function fixtureMarkReading(): void
{
    if (isset($_GET['sig'])) {
        touch(BAR . '/' . $_GET['sig'] . '.reading');
    }
}

/** Minimal file-backed handler without locking; proves nothing here depends on PHP's own file store. */
class FixtureHandler implements SessionHandlerInterface
{
    public function __construct(private string $dir) {}
    public function open(string $path, string $name): bool { return true; }
    public function close(): bool { return true; }
    public function read(string $id): string|false { fixtureMarkReading(); return (string) @file_get_contents("{$this->dir}/$id"); }
    public function write(string $id, string $data): bool
    {
        if (isset($_GET['failwrite'])) { return false; }
        return file_put_contents("{$this->dir}/$id", $data) !== false;
    }
    public function destroy(string $id): bool { @unlink("{$this->dir}/$id"); return true; }
    public function gc(int $max): int|false { return 0; }
}

/** PHP's own file handler (flock) with a marker before read(); validateId makes strict mode work. */
class LockingHandler extends SessionHandler
{
    public function read(string $id): string|false { fixtureMarkReading(); return parent::read($id); }
    public function validateId(string $id): bool { return is_file(session_save_path() . '/sess_' . $id); }
}

class SecuritySession extends Seba1rx\SessionAdmin\SessionAdmin
{
    public bool $forceRegen = false;

    public function __construct(int $lifetime)
    {
        $this->sessionName        = 'FIXSESS';
        $this->sessionLifetime    = $lifetime;
        $this->terminateRedirects = false;
        if (isset($_GET['grace'])) {
            $this->rotationGraceSeconds = (int) $_GET['grace']; // otherwise the library default
        }
        if (isset($_GET['ttl']) && property_exists($this, 'replacedIdTtl')) {
            $this->replacedIdTtl = (int) $_GET['ttl'];
        }
    }

    /** Fires once per request (like a 3% roll that came up), never twice. */
    protected function shouldRandomlyRegenerate(): bool
    {
        $fire = $this->forceRegen;
        $this->forceRegen = false;
        return $fire;
    }

    public function reopen(string $id): void
    {
        session_id($id);
        session_start(['cache_limiter' => '']);
    }
}

$path    = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$session = new SecuritySession((int) ($_GET['lifetime'] ?? 1800));
$session->forceRegen = ($_GET['regen'] ?? '0') === '1';

if (($_GET['handler'] ?? '') === 'custom') {
    $session->setSessionHandler(new FixtureHandler((string) getenv('SA_STORE')));
} elseif (($_GET['handler'] ?? '') === 'files') {
    $dir = getenv('SA_STORE') . '/files';
    @mkdir($dir);
    session_save_path($dir);
    $session->setSessionHandler(new LockingHandler());
}

$session->activateSession();

if (isset($_GET['sync'])) { // hold the request (and the session lock) until the test says go
    touch(BAR . '/' . $_GET['sync'] . '.in');
    for ($i = 0; $i < 1500 && !is_file(BAR . '/' . $_GET['sync'] . '.go'); $i++) {
        usleep(10000);
        clearstatcache();
    }
    if (!is_file(BAR . '/' . $_GET['sync'] . '.go')) {
        http_response_code(504);
        echo json_encode(['barrierTimeout' => true]);
        exit;
    }
}

$exhaust = ($_GET['flow'] ?? '') === 'exhaust';
if ($exhaust) {
    $id = session_id();
    session_write_close();
}
if (isset($_GET['early'])) {
    echo 'early output'; // headers are sent from here on
    flush();
}

$threw = null;
try {
    switch ($path) {
        case '/cart':
            if ($exhaust) { $session->reopen($id); }
            $_SESSION['cart'] = 'apple';
            break;
        case '/cart-login': // guest data written in the SAME request as the login
            if ($exhaust) { $session->reopen($id); }
            $_SESSION['cart'] = 'apple';
            $session->createUserSession(5);
            break;
        case '/login':
            if ($exhaust) { $session->reopen($id); }
            $session->createUserSession(5);
            break;
        case '/logout':
            if ($exhaust) { $session->reopen($id); }
            $session->terminate();
            break;
    }
} catch (Seba1rx\SessionAdmin\Exceptions\SessionAdminException $e) {
    $threw = get_class($e);
}

if (isset($_GET['die'])) {
    posix_kill(getmypid(), SIGKILL); // simulates a crash: no shutdown, no session write
}

header('Content-Type: application/json');
echo json_encode([
    'isUser' => !empty($_SESSION['sessionadmin']['isUser']),
    'id'     => session_id(),
    'cart'   => $_SESSION['cart'] ?? null,
    'threw'  => $threw,
]);
