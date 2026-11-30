<?php
/**
 * Fixture front controller for the session-security integration tests (php -S).
 *
 * Routes: /whoami, /cart (stores guest data), /cart-login (guest data + login in one request), /login, /logout.
 * Query switches (all optional):
 *   regen=1        force the random regeneration branch (never left to chance)
 *   lifetime=N     session lifetime in seconds
 *   handler=custom use a SessionHandlerInterface implementation (dir in env SA_STORE)
 *   flow=exhaust   mimic Exhaust: session_write_close() after activateSession(), reopen
 *                  with session_id()/session_start(['cache_limiter' => '']) before login/logout
 * Hijack tests send a different User-Agent header.
 */
require __DIR__ . '/../../../vendor/autoload.php';

/** Minimal file-backed handler; proves nothing here depends on PHP's own file store. */
class FixtureHandler implements SessionHandlerInterface
{
    public function __construct(private string $dir) {}
    public function open(string $path, string $name): bool { return true; }
    public function close(): bool { return true; }
    public function read(string $id): string|false { return (string) @file_get_contents("{$this->dir}/$id"); }
    public function write(string $id, string $data): bool { return file_put_contents("{$this->dir}/$id", $data) !== false; }
    public function destroy(string $id): bool { @unlink("{$this->dir}/$id"); return true; }
    public function gc(int $max): int|false { return 0; }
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
    $session->setSessionHandler(new FixtureHandler(getenv('SA_STORE')));
}

$session->activateSession();
$exhaust = ($_GET['flow'] ?? '') === 'exhaust';
if ($exhaust) {
    $id = session_id();
    session_write_close();
}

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

header('Content-Type: application/json');
echo json_encode([
    'isUser' => !empty($_SESSION['sessionadmin']['isUser']),
    'id'     => session_id(),
    'cart'   => $_SESSION['cart'] ?? null,
]);
