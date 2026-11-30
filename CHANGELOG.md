# Changelog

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
