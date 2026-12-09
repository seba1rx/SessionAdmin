<?php

namespace Seba1rx\SessionAdmin;

use Seba1rx\SessionAdmin\Exceptions\SessionAdminException;

abstract class Session{

    /**
     * array list containing the file names that will be checked in the authorization process
     *
     * @var array
     */
    protected $allowedUrls = [];

    /**
     * assoc array that you can pass to load into the session
     *
     * @var array
     */
    protected $keys = [];

    /**
     * will hold a unique ID to identify the session (it could be handy to have)
     *
     * @var string
     */
    protected $uniqueId;

    /**
     * if true, will check against $allowedUrls
     *
     * @var boolean
     */
    public $useAuthorization = false;

    /**
     * if true will override all authorization since it only makes sense in MPA applications,
     * allowing you to implement your own way to authorize in a SPA app like using middlewares.
     *
     * @var boolean
     */
    public $appIsSpa = true;

    /**
     * if true the IP detection will consider $ipOctetsToCheck
     *
     * @var boolean
     */
    public $proxyAwareIpDetection = true;

    /**
     * The number of IP octets (groups, for IPv6) compared to detect hijacking: 2 to 4.
     *
     * Use the integer `0` to stop comparing the IP and check only the User-Agent. Do it when users change networks
     * with the same browser (a laptop that wakes up elsewhere, a phone moving between Wi-Fi and mobile data): with
     * the IP check on, the session ends at the first request from the new network. It also lowers protection
     * against a stolen session cookie used from another network. Any other value outside 2 to 4, including
     * `'0'`, `false` or `null`, throws, so a typo never turns the check off.
     *
     * @var integer
     */
    public $ipOctetsToCheck = 2;

    /**
     * array list containing the file names that are excluded in the authorization process
     *
     * @var array
     */
    public $ignoreInAuthorization = [];

    /**
     * If true, when terminate() function is called, the request will be redirected to index
     * @var boolean
     */
    public $terminateRedirects = true;

    /**
     * The seconds the session will be alive between requests
     *
     * @var integer
     */
    protected $sessionLifetime = 2400;

    /**
     * The session name that will be used
     *
     * @var string
     */
    protected $sessionName = 'SESSION';

    /**
     * Path on the domain where the cookie will work. Use a single slash ('/') for all paths on the domain.
     * used in session_set_cookie_params()
     * it is set to protected in case you want to change the value in your implementation
    *
    * @var string
    */
    protected $path = '/';

    /**
     * Cookie domain, for example 'www.php.net'. To make cookies visible on all subdomains then the domain must be prefixed with a dot like '.php.net'.
     * used in session_set_cookie_params()
     * it is set to protected in case you want to change the value in your implementation
    *
    * @var string|null
    */
    protected $domain = NULL;

    /**
     * If true cookie will only be sent over secure connections.
     * used in session_set_cookie_params()
     * it is set to protected in case you want to change the value in your implementation
     *
     * @var bool|null
     */
    protected $secure = NULL;

    /**
     * SameSite attribute of the session cookie: 'Lax', 'Strict' or 'None'.
     * Null (default) uses PHP's session.cookie_samesite, or 'Lax' when that is empty,
     * so the cookie never goes out without SameSite. 'None' is only sent on a secure
     * cookie (browsers reject it otherwise); without Secure it falls back to 'Lax'.
     *
     * @var string|null
     */
    protected $sameSite = null;

    /**
     * Reverse proxies / load balancers whose X-Forwarded-Proto is trusted to decide
     * Secure (IPs or CIDR ranges, IPv4 or IPv6). Empty (default) trusts no header: only
     * $_SERVER['HTTPS'] counts. Behind a proxy that terminates TLS, list it here, or set
     * $secure = true yourself.
     *
     * @var array<int, string>
     */
    protected $trustedProxies = [];


    /**
     * Returns true if the Session has the key isUser and the value is true
    *
    * @return bool
    */
    protected function currentStateIsUser(): bool
    {
        return !empty($_SESSION['sessionadmin']['isUser']);
    }

    /**
     * Configure $_SESSION with guest data which is the minimum data to use the website.
     *
     * URL authorization keys (allowedUrl, urlIsAllowedToLoad) are only written for
     * MPA apps — they are meaningless and confusing when $appIsSpa is true.
     *
     * Only the 'sessionadmin' namespace is rebuilt: the data the app keeps for a guest (a CSRF
     * token for the login form, a cart...) survives from one guest request to the next. uniqueId
     * and the request timestamps are preserved too, so a guest session idle for longer than
     * $sessionLifetime loses its app data, as an idle user session does.
     *
     * @return void
     */
    protected function configureGuestSession(): void
    {
        $previous = is_array($_SESSION['sessionadmin'] ?? null) ? $_SESSION['sessionadmin'] : [];

        if ((int) ($previous['time_sinceLastRequest'] ?? 0) > $this->sessionLifetime) {
            $_SESSION = [];
        }

        $_SESSION['sessionadmin'] = array_intersect_key(
            $previous,
            array_flip(['uniqueId', 'time_atRequest', 'time_sinceLastRequest'])
        );
        $_SESSION['sessionadmin']['isUser'] = false;
        $_SESSION['sessionadmin']['msg'] = 'you are a guest';

        if (!$this->appIsSpa) {
            $_SESSION['sessionadmin']['allowedUrl'] = $this->allowedUrls;
            $_SESSION['sessionadmin']['urlIsAllowedToLoad'] = false;
        }
    }

    /**
     * Set the domain to current domain if not set
     * Set the secure value to whether the site is being accessed with SSL
     * Set the SameSite value (see $sameSite)
     *
     * @return void
     * @throws \InvalidArgumentException when $sameSite is not Lax, Strict or None
     */
    protected function preparesDomainAndSecureVars(): void
    {
        $this->domain ??= $_SERVER['SERVER_NAME'];
        $this->secure ??= $this->requestIsSecure();
        $this->sameSite = $this->resolveSameSite();
    }

    /**
     * Whether the request reached the app over HTTPS: $_SERVER['HTTPS'] set and not 'off'
     * (IIS sends 'off'), or X-Forwarded-Proto 'https' sent by a proxy listed in $trustedProxies.
     *
     * @return bool
     */
    protected function requestIsSecure(): bool
    {
        $https = $_SERVER['HTTPS'] ?? '';
        if (is_string($https) && $https !== '' && strtolower($https) !== 'off') {
            return true;
        }

        $proto = $_SERVER['HTTP_X_FORWARDED_PROTO'] ?? null;
        if (!is_string($proto) || !$this->remoteIsTrustedProxy()) {
            return false;
        }
        // with a chain the trusted proxy appends its own value: the last one is the one it
        // vouches for (earlier values may come from the client)
        $values = explode(',', $proto);
        return strtolower(trim((string) end($values))) === 'https';
    }

    /**
     * The SameSite value to send (see $sameSite).
     *
     * An invalid $sameSite (set by the developer) throws; an invalid or empty
     * session.cookie_samesite falls back to 'Lax', so a php.ini typo never breaks requests.
     *
     * @return string Lax, Strict or None
     * @throws \InvalidArgumentException when $sameSite is not Lax, Strict or None
     */
    protected function resolveSameSite(): string
    {
        $fromProperty = $this->sameSite !== null;
        $value = ucfirst(strtolower(trim((string) ($fromProperty ? $this->sameSite : ini_get('session.cookie_samesite')))));

        if (!in_array($value, ['Lax', 'Strict', 'None'], true)) {
            if ($fromProperty) {
                throw new \InvalidArgumentException("sameSite must be Lax, Strict or None, '{$this->sameSite}' given");
            }
            return 'Lax';
        }

        return $value === 'None' && !$this->secure ? 'Lax' : $value;
    }

    /**
     * Whether REMOTE_ADDR is one of $trustedProxies (exact IP or CIDR range).
     *
     * @return bool
     */
    protected function remoteIsTrustedProxy(): bool
    {
        $remote = $_SERVER['REMOTE_ADDR'] ?? '';
        if (!is_string($remote) || filter_var($remote, FILTER_VALIDATE_IP) === false) {
            return false;
        }
        // dual-stack sockets report IPv4 clients as ::ffff:a.b.c.d
        if (stripos($remote, '::ffff:') === 0 && filter_var(substr($remote, 7), FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            $remote = substr($remote, 7);
        }
        foreach ($this->trustedProxies as $proxy) {
            if (self::ipMatches($remote, (string) $proxy)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether $ip equals $range, or falls inside it when $range is a CIDR block.
     *
     * @param string $ip valid IPv4 or IPv6 address
     * @param string $range IP or CIDR (e.g. 10.0.0.0/8, 2001:db8::/32)
     * @return bool
     */
    private static function ipMatches(string $ip, string $range): bool
    {
        if (!str_contains($range, '/')) {
            return inet_pton($ip) !== false && inet_pton($ip) === @inet_pton(trim($range));
        }

        [$subnet, $bits] = explode('/', trim($range), 2);
        $ipBin = inet_pton($ip);
        $subnetBin = @inet_pton($subnet);
        if ($ipBin === false || $subnetBin === false || strlen($ipBin) !== strlen($subnetBin) || !ctype_digit($bits)) {
            return false;
        }
        $bits = (int) $bits;
        if ($bits > strlen($ipBin) * 8) {
            return false;
        }

        $bytes = intdiv($bits, 8);
        if (strncmp($ipBin, $subnetBin, $bytes) !== 0) {
            return false;
        }
        $rest = $bits % 8;
        if ($rest === 0) {
            return true;
        }
        $mask = (0xFF << (8 - $rest)) & 0xFF;
        return (ord($ipBin[$bytes]) & $mask) === (ord($subnetBin[$bytes]) & $mask);
    }

    /**
     * Session id for which this instance already handled the refresh cookie during the
     * current request. Prevents emitting a second Set-Cookie when the boot sequence
     * runs more than once in a request (e.g. terminate() re-activates the session).
     *
     * @var string|null
     */
    private ?string $refreshedSessionId = null;

    /**
     * Configures the session cookie parameters and, when the session is already
     * active, refreshes the session cookie.
     *
     * session_set_cookie_params() is only effective before session_start(); calling it
     * on an already-active session has no effect, so it is guarded accordingly.
     * The cookie refresh itself is delegated to refreshSessionCookie().
     *
     * @return void
     */
    protected function setSessionTime(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            $this->preparesDomainAndSecureVars();
            session_set_cookie_params([
                'lifetime' => $this->sessionLifetime,
                'path'     => $this->path,
                'domain'   => $this->domain,
                'secure'   => (bool) $this->secure,
                'httponly' => true,
                'samesite' => $this->sameSite,
            ]);
            ini_set('session.gc_maxlifetime', (string)$this->sessionLifetime);
            return;
        }

        $this->refreshSessionCookie();
    }

    /**
     * Slides the session cookie expiration by queuing exactly one Set-Cookie per request.
     *
     * PHP (verified on 8.4) does not re-send the session cookie on session_start() when
     * the browser already holds a valid id, so the expiration would never slide. This
     * method sends that refresh itself, always with the same attributes PHP uses
     * (session_get_cookie_params(): path, domain, secure, samesite) and forcing HttpOnly.
     *
     * No cookie is emitted when PHP already queued its own: whenever the active session
     * id differs from the id the browser sent (new session, session_regenerate_id(), or an
     * id rejected by session.use_strict_mode), PHP sends the cookie itself, and PHP also
     * replaces any earlier Set-Cookie for the same session name.
     *
     * Must be called after session_start(); it is a no-op otherwise.
     *
     * @return void
     */
    protected function refreshSessionCookie(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return;
        }

        $id = session_id();
        if ($id === '' || $id === false || $this->refreshedSessionId === $id) {
            return;
        }

        $this->refreshedSessionId = $id;

        if ($this->getCookie($this->sessionName) !== $id) {
            return; // PHP already sends the cookie for this id
        }

        $this->emitSessionCookie($id);
    }

    /**
     * Queues the session cookie for the given id with the attributes PHP uses
     * (session_get_cookie_params()) plus HttpOnly.
     *
     * @param string $id session id the cookie must carry
     * @return void
     */
    protected function emitSessionCookie(string $id): void
    {
        $this->refreshedSessionId = $id;
        $params = session_get_cookie_params();
        $this->setCookie($this->sessionName, $id, [
            'expires'  => time() + $this->sessionLifetime,
            'path'     => $params['path'],
            'domain'   => $params['domain'],
            'secure'   => $params['secure'],
            'httponly' => true,
            // the session may have been started before activateSession() (no params set by us)
            // and an invalid session.cookie_samesite falls back to Lax, as on the normal path
            'samesite' => in_array(ucfirst(strtolower(trim((string) ($params['samesite'] ?? '')))), ['Lax', 'Strict', 'None'], true)
                ? ucfirst(strtolower(trim((string) $params['samesite'])))
                : $this->resolveSameSite(),
        ]);
    }

    /**
     * Sets session time vars used to calculate whether request is obsolete
     * session always exists when this function is called
     *
     * @return void
     */
    protected function setSessionTimeStamps(): void
    {
        $time     = time();
        $previous = $_SESSION['sessionadmin']['time_atRequest'] ?? $time;
        $_SESSION['sessionadmin']['time_atRequest']        = $time;
        $_SESSION['sessionadmin']['time_sinceLastRequest'] = $time - $previous;
    }

    /**
     * Checks if the request was received within session time or it was obsolete
     *
     * @return bool true if request is obsolete
     */
    protected function requestIsObsolete(): bool
    {
        return $_SESSION['sessionadmin']['time_sinceLastRequest'] > $this->sessionLifetime;
    }

    /**
     * Checks if url that originated the request is in allowed URL array.
     * Uses SCRIPT_NAME (not PHP_SELF) to avoid PATH_INFO manipulation.
     *
     * @return void
     * @throws SessionAdminException
     */
    protected function checkIfUrlIsAllowed(): void
    {
        if(empty($_SESSION['sessionadmin']['allowedUrl'])) throw new SessionAdminException("the allowedUrl key is empty");
        $_SESSION['sessionadmin']['urlIsAllowedToLoad'] = FALSE;
        $url_to_check = basename($_SERVER['SCRIPT_NAME'] ?? $_SERVER['PHP_SELF'] ?? '');

        if(\in_array($url_to_check, $this->ignoreInAuthorization)){
            return;
        }

        foreach($_SESSION['sessionadmin']['allowedUrl'] AS $allowed){
            $url_to_compare_against = $this->getSubStrAfterLast($allowed, '/');
            if($url_to_check == $url_to_compare_against){
                $_SESSION['sessionadmin']['urlIsAllowedToLoad'] = TRUE;
                break;
            }
        }
        if(!$_SESSION['sessionadmin']['urlIsAllowedToLoad'] && $this->useAuthorization){
            $this->redirectToIndex();
        }
    }

    /**
     * Checks if request is valid or a hijacking attempt
     *
     * @return bool true if hijacking detected, false for a valid request
     */
    protected function requestIsHijackingAttempt(): bool
    {
        $checkIp = $this->ipOctetsToCheck !== 0;
        if ($checkIp && (!is_int($this->ipOctetsToCheck) || $this->ipOctetsToCheck < 2 || $this->ipOctetsToCheck > 4)) {
            throw new SessionAdminException("Ip octets to check must be 0 (no IP check) or in the 2 to 4 range");
        }

        $ipPrefix = '';
        if ($checkIp) {
            $ipAddress = $this->proxyAwareIpDetection
                ? $this->getIpAddressProxyAware()
                : $this->getIpAddressNoProxies();
            $ipPrefix = $this->getIpPrefix($ipAddress, $this->ipOctetsToCheck);
        }
        $userAgent = $this->getUserAgent();

        if (!isset($_SESSION['sessionadmin']['ipPrefix'], $_SESSION['sessionadmin']['userAgent'])) {
            $_SESSION['sessionadmin']['ipPrefix'] = $ipPrefix;
            $_SESSION['sessionadmin']['userAgent'] = $userAgent;
            return false;
        }

        if ($checkIp && $_SESSION['sessionadmin']['ipPrefix'] !== $ipPrefix) {
            return true;
        }

        if ($_SESSION['sessionadmin']['userAgent'] !== $userAgent) {
            return true;
        }

        return false;
    }

    /**
     * Obtains the client IP in a web server behind a proxy.
     * Use this if your app is behind Cloudflare, Nginx, Apache mod_proxy,
     * AWS ELB, etc. and you want the real client IP.
     *
     * Checks common proxy headers in order and handles comma-separated lists (X-Forwarded-For).
     * Validates IP format only — does NOT filter private/reserved ranges.
     * Falls back to REMOTE_ADDR if no valid IP is found in proxy headers.
     *
     * @return string
     */
    protected function getIpAddressProxyAware(): string
    {
        $keys = [
            'HTTP_CLIENT_IP',
            'HTTP_X_FORWARDED_FOR',
            'HTTP_X_FORWARDED',
            'HTTP_X_CLUSTER_CLIENT_IP',
            'HTTP_FORWARDED_FOR',
            'HTTP_FORWARDED',
            'REMOTE_ADDR',
        ];

        foreach ($keys as $key) {
            if (!empty($_SERVER[$key])) {
                $ipList = explode(',', $_SERVER[$key]);
                foreach ($ipList as $ip) {
                    $ip = trim($ip);
                    if (filter_var($ip, FILTER_VALIDATE_IP)) {
                        return $ip;
                    }
                }
            }
        }

        return '0.0.0.0';
    }

    /**
     * Obtains the ip address in a web server that does not use a proxy/load balancer.
     *
     * Use this if your app runs directly on a server and you don't trust
     * proxy headers (e.g., a VPS without Cloudflare or load balancer).
     *
     * @return string
     */
    protected function getIpAddressNoProxies(): string
    {
        return $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    }

    /**
     * Obtains the first 2, 3 or 4 octets (16-bit groups for IPv6) of the IP according to ipOctetsToCheck.
     *
     * IPv6 is read from its binary form, so the prefix does not depend on how the address is written (`::`,
     * leading zeros, upper case). An IPv4-mapped address (`::ffff:a.b.c.d`, what a dual-stack socket reports
     * for an IPv4 client) is treated as the IPv4 address it carries.
     *
     * @param string $ip
     * @param integer $parts
     * @return string the prefix, or the input unchanged when it is not an IP address
     */
    protected function getIpPrefix(string $ip, int $parts = 2): string
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            $binary = inet_pton($ip);
            if (!str_starts_with($binary, str_repeat("\0", 10) . "\xff\xff")) {
                $groups = \array_slice(array_values(unpack('n8', $binary)), 0, $parts);
                return implode(':', array_map('dechex', $groups));
            }
            $ip = inet_ntop(substr($binary, 12));
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $chunks = explode('.', $ip);
            return implode('.', \array_slice($chunks, 0, $parts));
        }

        return $ip;
    }

    /**
     * Gets the user agent
     *
     * @return string
     */
    protected function getUserAgent(): string
    {
        return $_SERVER['HTTP_USER_AGENT'] ?? 'unknown';
    }

    /**
     * Percentage (0–100) of authenticated requests whose session id is rotated at random.
     *
     * 0 (default) disables random rotation. The id is always replaced on login
     * (createUserSession()), which is what prevents session fixation; random rotation only
     * limits how long a stolen id stays useful and, in apps that fire parallel requests
     * (SPAs), needs $rotationGraceSeconds > 0 so in-flight requests keep their session.
     *
     * @var int
     */
    protected int $rotationChance = 0;

    /**
     * Seconds an id replaced by random rotation keeps forwarding requests to its successor.
     *
     * Requests that were already in flight with the old cookie then still land in the
     * user's session instead of ending as a guest (and overwriting the good cookie).
     * The old id holds no session data, only the pointer, and it dies at logout. With 0
     * the old session is deleted immediately and parallel requests carrying the old id can
     * log the user out. Only used when $rotationChance > 0.
     *
     * @var int
     */
    protected int $rotationGraceSeconds = 30;

    /**
     * Rotates the session id of an established session (random rotation).
     *
     * The old id never keeps the user's data: with $rotationGraceSeconds = 0 it is deleted
     * at once; otherwise it is overwritten with a stub that only points to the new id for
     * that many seconds (see SessionAdmin::followRotatedSession()), so requests that were
     * already in flight with the old cookie still land in the user's session.
     *
     * @return void
     */
    protected function regenerateSession(): void
    {
        if ($this->rotationGraceSeconds <= 0) {
            session_regenerate_id(true);
            return;
        }

        $old = session_id();
        session_regenerate_id(false);
        $new = session_id();
        session_write_close();

        // overwrite the old session with a data-less pointer to the new id
        session_id($old);
        session_start();
        $_SESSION = ['sessionadmin' => [
            'rotatedTo'    => $new,
            'rotatedUntil' => time() + $this->rotationGraceSeconds,
        ]];
        session_write_close();

        session_id($new);
        session_start();
    }

    /**
     * Seconds a tombstone (the record an id replaced by login or buried by logout leaves behind)
     * stays valid.
     *
     * While it is valid, a request that still presents that id is a guest and is NOT sent a
     * session cookie (it would overwrite the good cookie in the browser). Once it expires the
     * tombstone is destroyed and the visitor gets a fresh id with a cookie. The effective time is
     * the lower of this value and the store's own expiry (session.gc_maxlifetime, which is
     * $sessionLifetime here): a store that drops the record earlier simply behaves as it did before
     * 3.0.3 for that id. 0 means the tombstone is born expired.
     *
     * @var int
     */
    protected int $replacedIdTtl = 60;

    /**
     * Builds the tombstone: the ONLY thing stored under a replaced id.
     *
     * It holds just the expiry mark: no user, no guest data, no pointer to the new id. A tombstone
     * can therefore never authenticate anybody nor tell the holder of the old id where the session
     * went.
     *
     * @return array{sessionadmin: array{replacedUntil: int}}
     */
    protected function tombstone(): array
    {
        return ['sessionadmin' => ['replacedUntil' => time() + $this->replacedIdTtl]];
    }

    /**
     * Whether the session just opened is a tombstone: its id was replaced by login or buried by
     * logout. Extension point: consumers that open sessions by themselves (e.g. a released
     * session that is reopened with session_start()) must call it right after session_start()
     * and treat a replaced session as a guest (see detachSession()).
     *
     * @return bool
     */
    protected function sessionIsReplaced(): bool
    {
        return isset($_SESSION['sessionadmin']['replacedUntil']);
    }

    /**
     * The session Set-Cookie headers already queued in this response (raw header lines). Extension
     * point for consumers that need to save and restore them around their own session_start().
     *
     * @return list<string>
     */
    protected function queuedSessionCookies(): array
    {
        return array_values(array_filter(
            headers_list(),
            fn (string $h): bool => stripos($h, 'Set-Cookie:') === 0
                && str_starts_with(ltrim(substr($h, 11)), $this->sessionName . '=')
        ));
    }

    /**
     * Makes the web server send exactly the Set-Cookie headers PHP has queued.
     *
     * When the session id changes within a request (session_regenerate_id(), a second
     * session_start()), PHP drops the previous session cookie from its own header list but,
     * under Apache's mod_php, not from the server's table: the browser then receives the
     * replaced id too, even though headers_list() shows a single cookie. Removing the header
     * and queueing the list again aligns both. Cookies set by the app are kept, in order.
     * Extension point: call it after opening or rotating a session by yourself.
     *
     * @return void
     */
    protected function syncSessionCookies(): void
    {
        if (headers_sent()) {
            return;
        }

        $queued = array_filter(headers_list(), fn (string $h): bool => stripos($h, 'Set-Cookie:') === 0);
        if ($queued === []) {
            return;
        }

        header_remove('Set-Cookie');
        foreach ($queued as $header) {
            header($header, false);
        }
    }

    /**
     * Gives the active session a new id and leaves a tombstone under the old one.
     *
     * Used on login: the id the visitor had before authenticating must not stay valid. The data
     * of the current request ($_SESSION, e.g. a guest cart) moves to the new id; the old id keeps
     * only a tombstone. The tombstone is written by session_regenerate_id(false) under the old
     * id's own lock, so no request can read the old id between "it has data" and "it is replaced"
     * (a delete would let a request queued on the lock read the removed record and stay
     * authenticated). The old id is never authenticated, not even for a moment.
     *
     * If the id cannot be replaced (output already sent, no active session, the store refuses the
     * write) an exception is thrown and $_SESSION is left as it was: nothing gets authenticated.
     *
     * @return void
     * @throws SessionAdminException when the id cannot be replaced (fail closed)
     */
    protected function replaceSessionId(): void
    {
        $data = $_SESSION ?? [];
        // a mark carried over would make the NEW session look replaced (e.g. a reopened tombstone)
        if (isset($data['sessionadmin']) && is_array($data['sessionadmin'])) {
            unset($data['sessionadmin']['replacedUntil']);
        }

        $_SESSION = $this->tombstone();
        try {
            $replaced = session_regenerate_id(false);
        } finally {
            $_SESSION = $data;
        }

        if (!$replaced) {
            throw new SessionAdminException(
                'The session id could not be replaced (output already sent, no active session or the store refused the write); refusing to authenticate an unrotated session'
            );
        }
    }

    /**
     * Rolls the dice for a random id rotation: true with a probability of $rotationChance percent
     * (never when it is 0, the default).
     *
     * @return bool
     */
    protected function shouldRandomlyRegenerate(): bool
    {
        return $this->rotationChance > 0 && rand(1, 100) <= $this->rotationChance;
    }

    /**
     * Returns the substring after the last occurrence of needle in haystack.
     *
     * e.g., getSubStrAfterLast('dot.separated.string.parts', '.') → 'parts'
     * Returns the original string unchanged if needle is not found.
     *
     * @param string $haystack
     * @param string $needle
     * @return string
     */
    protected function getSubStrAfterLast(string $haystack, string $needle): string
    {
        $pos = strrpos($haystack, $needle);
        return $pos !== false ? substr($haystack, $pos + \strlen($needle)) : $haystack;
    }

    /**
     * Redirects the current request to index.php.
     * Handles normal browser requests, XHR/fetch calls, and preserves original URI.
     *
     * Override this method in subclasses (e.g., test fixtures) to intercept the redirect
     * without triggering headers or exit().
     *
     * @return void
     */
    protected function redirectToIndex(): void
    {
        $url = '/index.php';

        $requestedWith = $_SERVER['HTTP_X_REQUESTED_WITH'] ?? '';
        $accept = $_SERVER['HTTP_ACCEPT'] ?? '';
        $isXhrOrFetch = false;

        if (strtolower($requestedWith) === 'xmlhttprequest') {
            $isXhrOrFetch = true;
        } elseif (stripos($accept, 'application/json') !== false || stripos($accept, 'text/javascript') !== false) {
            $isXhrOrFetch = true;
        } elseif (!empty($_SERVER['HTTP_X_FETCH_REQUEST']) || !empty($_SERVER['HTTP_SEC_FETCH_MODE'])) {
            $isXhrOrFetch = true;
        }

        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        $status = ($method === 'POST' || $method === 'PUT' || $method === 'DELETE') ? 307 : 303;

        if (!headers_sent()) {
            header("Location: {$url}", true, $status);
        }

        if ($isXhrOrFetch) {
            if (!headers_sent()) {
                header('Content-Type: application/json; charset=utf-8', true, $status);
                header("X-Redirect-URL: {$url}");
            }
            echo json_encode(['redirect' => $url]);
            exit;
        }

        if (!headers_sent()) {
            header('Content-Type: text/html; charset=utf-8', true, $status);
        }
        echo '<!doctype html><html><head><meta charset="utf-8"><title>Redirecting…</title>';
        echo "<meta http-equiv=\"refresh\" content=\"0;url={$url}\">";
        echo '</head><body>';
        echo "Redirecting to <a href=\"{$url}\">index.php</a>.";
        echo '</body></html>';
        exit;
    }

    /**
     * Wrapper for PHP's native setcookie() function.
     *
     * Override this method in test subclasses to intercept cookie writes
     * without sending real HTTP headers.
     *
     * @param string $name
     * @param string $value
     * @param int|string|array $expiresOrOptions Expiry timestamp, or an options array
     *        (expires, path, domain, secure, httponly, samesite). With an array the
     *        remaining parameters are ignored, as in PHP's setcookie().
     * @param string $path
     * @param string $domain
     * @param bool   $secure
     * @param bool   $httponly
     *
     * @return bool
     */
    protected function setCookie(
        string $name,
        string $value = "",
        int|string|array $expiresOrOptions = 0,
        string $path = "",
        string $domain = "",
        bool $secure = false,
        bool $httponly = false
    ): bool {
        if (is_array($expiresOrOptions)) {
            return setcookie($name, $value, $expiresOrOptions);
        }

        return setcookie(
            $name,
            $value,
            $expiresOrOptions,
            $path,
            $domain,
            $secure,
            $httponly
        );
    }

    /**
     * Wrapper for accessing cookie values from the $_COOKIE superglobal.
     *
     * Override this method in test subclasses to read from an in-memory
     * cookie store instead of the real superglobal.
     *
     * @param string $name
     * @param mixed  $default
     *
     * @return mixed
     */
    protected function getCookie(string $name, mixed $default = null): mixed
    {
        return $_COOKIE[$name] ?? $default;
    }
}
