# Changelog

## Unreleased

### Security

- **The IP check did nothing for IPv4 clients reported as IPv6.** On a dual-stack socket (`listen [::]:80`, `php -S [::]:…`) `REMOTE_ADDR` is `::ffff:a.b.c.d`; the prefix was cut from that text and came out as `:` for every client, so a stolen cookie was accepted from any network. Those addresses are now compared as the IPv4 address they carry.

### Fixed

- **Two addresses of the same IPv6 network could end the session.** The prefix was cut from the text, so `2001:db8:1::5` and `2001:db8:1:0:abcd:…` (same /64) differed with `$ipOctetsToCheck = 4`. The prefix is now read from the binary address.

### Changed — check when upgrading

- The stored prefix changes for IPv4-mapped addresses and for IPv6 addresses whose compared groups were written with `::`, leading zeros or upper case. A session opened from one of those before the update ends at its next request (the user logs in again). IPv4 sessions and plain lower-case IPv6 prefixes are not affected.
### Added

- **`$ipOctetsToCheck = 0` turns the IP comparison off** and keeps the User-Agent check. With the IP check on, a person whose browser changes network (a laptop that wakes up in another place, a phone moving between Wi-Fi and mobile data) loses the session at the next request. It lowers protection against a stolen session cookie used from another network, so it is opt-in. The stored `ipPrefix` is `''` in that mode. Only the integer `0` does it: `'0'`, `false`, `null` and any other value outside 2 to 4 still throw `SessionAdminException`, so a typo never disables the check.

## 3.0.6

### Fixed

- **Under Apache (mod_php) the browser also received the replaced session ids.** When the id changes within a request (login, logout, rotation), PHP removes the previous cookie from its header list but not from the server's table, so login answered with two `Set-Cookie` and logout with three. The last one was the good one, so sessions worked, but ids already replaced went over the wire. `headers_list()` and `php -S` do not show it.

### Added

- Protected method `syncSessionCookies()`, called by `activateSession()` and `createUserSession()`. Subclasses must not declare a member with this name unless they intend to override it.

## 3.0.5

### Security

- **`Secure` was set on plain HTTP under IIS and never behind a TLS proxy.** It was decided with `isset($_SERVER['HTTPS'])`: IIS sends `HTTPS=off` on plain HTTP, so the cookie was marked `Secure` (and dropped by the browser); behind a load balancer that terminates TLS, `HTTPS` is not set and the cookie went out without `Secure`. Now `HTTPS` must be set and not `off`, or the last value of `X-Forwarded-Proto` must be `https` and come from an address in the new `$trustedProxies` (`::ffff:` mapped IPv4 addresses match IPv4 entries). The header from anyone else is ignored, as before.
- **The cookie could go out without `SameSite`** when `session.cookie_samesite` was empty, including the refresh cookie of a session started before `activateSession()`. It now defaults to `Lax`.

### Added

- Protected properties `$sameSite` (`'Lax'`, `'Strict'` or `'None'`; `null` = `session.cookie_samesite`, or `'Lax'`) and `$trustedProxies` (IPs or CIDR ranges, IPv4/IPv6), and protected methods `requestIsSecure()`, `resolveSameSite()` and `remoteIsTrustedProxy()`. Subclasses must not declare members with these names unless they intend to override them.

### Changed

- With an empty `session.cookie_samesite`, the cookie now carries `SameSite=Lax`. Apps that need cross-site cookies set `$sameSite = 'None'` (sent only with `Secure`).
- An invalid `$sameSite` value throws `InvalidArgumentException` from `activateSession()`. An invalid `session.cookie_samesite` falls back to `Lax` (it never breaks requests). The new properties are untyped, like the others, so subclasses that already declared them keep working.

## 3.0.4

### Fixed

- **Guest sessions lost their data on every request.** `configureGuestSession()` ran `$_SESSION = []` on each request of a visitor who is not logged in, so anything the app stored for a guest disappeared on the next request: a CSRF token for the login form never matched (exhaust 1.3 `request.csrf` answered 419 to every login), and a guest cart could not move to the new id at login as documented. Now only the `sessionadmin` namespace is rebuilt (unknown keys such as `id_user` are still dropped from it) and the other keys are kept.
- Guest sessions now keep `time_atRequest` and `time_sinceLastRequest`, as documented in "Session data". A guest session idle for longer than `$sessionLifetime` loses its app data (it keeps its `uniqueId`), the same idle limit as user sessions.

### Changed

- Apps that relied on guest data being dropped on every request must clear it themselves. Logout, expiry and hijacking still clear everything (`terminate()`/`destroySession()`).

## 3.0.3

### Security

- **A request queued on the session lock could stay authenticated after logout.** `terminate()` deleted the session record. With PHP's file handler, a request that was already waiting for the lock of that id woke up on the removed record, read the still-authenticated data and carried on as the user; if random rotation was enabled it also rotated, leaving an authenticated id alive after logout. Logout now buries the id: a tombstone (see below) is written under the id's own lock and read back, and only then is a new guest session started. If the store refuses the write the record is deleted, which is the most that store allows. Reproduced on 3.0.2 with the file handler, strict mode 0 and 1; earlier releases delete the record in the same way but were not run. Any handler that serialises requests on the session id is affected. Applications should update.

### Fixed

- **Cookie race at login.** A request that presents the id that login has just replaced (it was in flight, or queued on the lock) was answered with a session cookie that overwrote the new one in the browser, logging the user out. The replaced id now holds a tombstone and such a request is a guest without a session cookie.

### Added

- **Tombstones.** `replaceSessionId()` (login) now writes a record under the old id with only `sessionadmin.replacedUntil` (no user, no data, no pointer to the new id) using `session_regenerate_id(false)`, atomically under the old id's lock, instead of deleting it. `terminate()` does the same for the id being logged out. Expiry and hijacking detection still delete.
- Protected members: `$replacedIdTtl` (default `60`), `tombstone()`, `sessionIsReplaced()`, `queuedSessionCookies()`, `detachSession()`, `buryAndRestart()`. `removeQueuedSessionCookie()` (since 3.0.2), `sessionIsReplaced()`, `detachSession()` and `queuedSessionCookies()` are extension points for code that reopens sessions on its own. No public or existing protected signature changed. Subclasses must not declare members with these names unless they intend to override them.
- `followRotatedSession()` now checks for a tombstone before every hop and after the last one, so a rotation pointer that leads to a replaced id ends as a guest.

### Changed

- The old id of a login now contains the tombstone instead of being absent. The mark is removed from the data that moves to the new session, so a login made from a reopened tombstone does not produce a session that looks replaced.

### Not covered (see README, "Tombstones")

- Handlers without locking: a request that read the session before a login or logout and finishes after it writes its old data back over the tombstone (an authenticated session can come back after logout). This also happened with deletion.
- Applications that release the session before the end of the request (`session_write_close()` early) need their own handling: 3.0.3 closes the races that happen on the session lock; it does not by itself fix a cookie queued early and sent after a later login. Do not treat 3.0.3 as the complete fix for such applications.
- The tombstone lasts `min($replacedIdTtl, session.gc_maxlifetime)`. A request carrying the old id that reaches the server more than that long after the login gets a new guest cookie. If a response with the old id leaves the server before the login but the browser processes it after the login response, the old cookie wins.
- The first request of a visitor without a cookie that is in flight during a login cannot be correlated with it. Two simultaneous logins with the same guest id leave two valid ids.
## 3.0.2

### Security

Three session-fixation / logout-invalidation flaws. **Anyone running ≤ 3.0.1 should update**, and flush the session store on deploy (updating the code does not invalidate sessions that are already authenticated).

- **Session fixation at login.** The id the visitor had before logging in stayed valid and authenticated: `createUserSession()` marked the session as a user *before* rotating the id, and the rotation kept the old session alive. Whoever knew or had planted the pre-login id was logged in as the user. The id is now replaced first, the old session is deleted, and only then the session is marked authenticated.
- **Logout that did not log out.** `terminate()` destroyed the current id, but the following `session_start()` read the browser's cookie again; if that was a different, still valid id (e.g. when the same request had rotated the id), the request ended authenticated. Logout, expiry and hijacking detection now end the request as a guest with a new id, also with `session.use_strict_mode=0`.
- **Previous ids alive after logout.** Random rotation did not delete the replaced session, so an id from before a rotation stayed authenticated after logout. Replaced ids no longer hold authenticated data.

Affected: reproduced on 3.0.1 (strict mode 0 and 1). The same code is present in every release back to v2.0 (login ordering) and v1.1 (rotation that keeps the old session); those releases were not run.

### Changed

- **Random id rotation is now off by default** (it was ~3% of authenticated requests). Opt in with `$rotationChance` (0–100). Rationale: with rotation, requests already in flight with the old cookie (normal in SPAs) ended as guests and their response could overwrite the good cookie. New `$rotationGraceSeconds` (default `30`) keeps the old id as a data-less pointer to the new session for that long; the holder of the old id is not sent the new id, and logout kills the target. `0` deletes the old session at once.
- `createUserSession()` throws `SessionAdminException` (and authenticates nothing) when the id cannot be replaced, e.g. because output was already sent. Before, it authenticated the unrotated session and PHP only raised a warning.
- New protected methods `replaceSessionId()`, `followRotatedSession()` and `removeQueuedSessionCookie()`, plus the protected properties `$rotationChance` and `$rotationGraceSeconds`. No public or existing protected signature changed.

### Notes

- Guests start every request with an empty `$_SESSION` (existing behaviour), so guest data moves to the new session only when written in the same request as the login.
- The hijacking fingerprint (IP prefix + User-Agent) is recorded on the first authenticated request *after* login, not at login (existing behaviour, unchanged).
## 3.0.1

### Security

- **Session cookie was refreshed without `HttpOnly`, `Secure` or `domain`.** On every request
  that carried a session cookie, `activateSession()` re-sent it with
  `setcookie($name, $value, $expires, '/')` — no `HttpOnly`, no `Secure`, no `domain`,
  no `SameSite`. That cookie could be read by JavaScript (session theft through XSS) and sent over
  plain HTTP, and it overrode the hardened cookie PHP had set. On login and logout it was also
  sent in addition to PHP's own cookie, so the browser could store two cookies with the same name
  and different `domain`. Affects 3.0.0 and earlier. **Apps should update to 3.0.1.**
  Sessions issued by older versions need no migration: the next request replaces the cookie.

### Fixed

- Exactly **one** session `Set-Cookie` is sent per request (guest first request, normal request,
  login, logout), always with `HttpOnly`, and with `Secure` when the request is HTTPS.
- Every cookie the library emits now uses the attributes of `session_get_cookie_params()`
  (`path`, `domain`, `secure`, `samesite`) plus `HttpOnly`.
- The sliding-expiration refresh is sent only when PHP does not send the cookie itself. PHP 8.4
  does not re-send the cookie in `session_start()` when the browser already holds the id, so the
  library sends one refresh cookie in that case; after a new, regenerated or rejected
  (`session.use_strict_mode`) id PHP's own cookie is the only one.

### Changed

- `Session::setCookie()` forwards the options-array form (`['expires' => …, 'httponly' => …, …]`)
  to `setcookie()`. The signature is unchanged; existing overrides keep working.
- New protected method `Session::refreshSessionCookie()`. `setSessionTime()` now only configures
  cookie parameters (and delegates to it when the session is already active).

### Recommended

- Set `session.use_strict_mode=1` (see README, "Session cookie").
