<?php
/**
 * Fixture front controller for the cookie integration test (served by `php -S`).
 * Routes: /  (normal request), /login, /logout.
 */
require __DIR__ . '/../../../vendor/autoload.php';

class FixtureSession extends Seba1rx\SessionAdmin\SessionAdmin
{
    public function __construct()
    {
        $this->sessionName     = 'FIXSESS';
        $this->sessionLifetime = 1800;
        $this->terminateRedirects = false;
    }
}

$path    = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$session = new FixtureSession();
$session->activateSession();

if ($path === '/login') {
    $session->createUserSession(7);
} elseif ($path === '/logout') {
    $session->terminate();
}
echo $path;
