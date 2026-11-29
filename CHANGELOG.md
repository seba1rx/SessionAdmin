# Changelog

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
