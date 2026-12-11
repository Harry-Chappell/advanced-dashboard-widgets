# ADW ⇄ ADD connection protocol (version 1)

This is the contract between **Advanced Dashboard Widgets** (ADW, installed on every client site) and **Advanced Dashboard Dashboard** (ADD, the self-hosted hub). Both sides are built against this document. A change that breaks it means bumping `protocol` and supporting both versions for a while.

## Principles

- **Nothing is connected until an administrator approves it** on the client site (ADW) *and* a 2FA-authenticated user approves it on the hub (ADD).
- **No shared secrets.** Each side has its own Ed25519 key pair and holds only the other side's *public* key. A leaked client-site database cannot be used to control that site.
- **The client site decides what the hub may do.** It holds an access level, `read` or `update`, and enforces it on every request. New connections are `read` unless the approving administrator ticks "Also allow this dashboard to install updates"; an administrator can change it later in the Connections table. The hub can never raise its own access.
- **Request-only data.** The hub pulls data when a user asks for it. Full detail is shown and discarded. Only the *summary* is kept by the hub between requests. Its only personal data is the site's admin email address.
- **HTTPS only.** Plain HTTP is refused unless the site's environment type is `local` or `development`, or `ADVDW_ALLOW_INSECURE_CONNECTIONS` is defined as `true`.

## Encoding

- `b64url` = URL-safe base64 without padding (RFC 4648 §5).
- Keys: Ed25519 public keys are 32 bytes, secret keys 64 bytes, signatures 64 bytes, all sent as `b64url`.
- PKCE: `code_challenge = b64url( SHA-256( code_verifier ) )`. Verifiers are 32 random bytes in `b64url`.
- All REST URLs use the `?rest_route=` form (`https://example.com/?rest_route=/advdw/v1/hello`), which works whatever the permalink setting. Once paired, the hub uses the `api` base URL the site returned.

## Endpoints

### On the client site (ADW, namespace `advdw/v1`)

| Method & route | Auth | Purpose |
|---|---|---|
| `GET /advdw/v1/hello` | none | Discovery: `{ plugin, version, protocol, home, connect_url }`. Lets the hub detect whether ADW is installed, the site's canonical address (`home`, after any redirects such as to `www.`), and where to send the user to approve. |
| `POST /advdw/v1/pair/exchange` | one-time code + PKCE verifier | Hub-started pairing, step 3 (below). |
| `GET /advdw/v1/summary` | signed (hub key) | The summary. Safe for the hub to store. |
| `GET /advdw/v1/detail?sections=a,b` | signed (hub key) | Full live detail. **The hub must not store it.** Sections: `core, plugins, themes, content, server, database, domain, email, errors, health, debug`. Leave out `sections` for all of them. |
| `POST /advdw/v1/update` | signed (hub key) + `update` access | Installs one offered update. Body `{ "type": "plugin" \| "theme" \| "core" \| "translations", "item": "<plugin file \| theme stylesheet \| core version \| empty>" }`. See *Remote updates*. |
| `POST /advdw/v1/disconnect` | signed (hub key) | Hub removes this site. The site deletes the connection. |

Approval screen (browser): `{admin}/options-general.php?page=advanced-dashboard-widgets&advdw-connect=1&hub=…&state=…&challenge=…&return=…`

### On the hub (ADD, namespace `add/v1`)

| Method & route | Auth | Purpose |
|---|---|---|
| `GET /add/v1/hub` | none | `{ protocol, name, url, public_key, authorize_url, exchange_url }`. `authorize_url` and `exchange_url` must have the same origin as `url`. |
| `authorize_url` (browser page) | ADD login + 2FA | Site-started pairing, step 2 (below). |
| `POST exchange_url` | one-time code + PKCE verifier | Site-started pairing, step 3 (below). |
| `POST /add/v1/site/disconnected` | signed (site key) | The site has disconnected. The hub marks it disconnected. |

## Pairing started from ADD (the hub)

1. **Detect.** The hub calls `GET {site}/?rest_route=/advdw/v1/hello`. A 404 or a missing route means ADW isn't installed. The hub then sends the pairing window to `{site}/wp-admin/plugin-install.php?tab=plugin-information&plugin=advanced-dashboard-widgets` and polls `hello` until it answers.
2. **Approve on the site.** The hub creates `state` and `code_verifier`, keeps both server-side against the current user, and sends the browser to `connect_url` with these parameters:
   - `advdw-connect=1`
   - `hub` = the hub's origin, e.g. `https://add.example.com`
   - `state`
   - `challenge` = `code_challenge`
   - `return` = an ADD URL with the same origin as `hub`

   ADW requires a logged-in user with `manage_options`. It fetches `GET {hub}/?rest_route=/add/v1/hub` itself, checks that the hub's `url` matches `hub`, and shows the hub's name, its host and the access level.
   - **Approve**: ADW stores `{ challenge, hub, hub public key, access, user }` under `SHA-256(code)` for **5 minutes**, then redirects to `return?code=…&state=…&site={home_url}`.
   - **Cancel**: ADW redirects to `return?error=access_denied&state=…`.
3. **Exchange.** The hub checks `state`, then calls `POST {site}/?rest_route=/advdw/v1/pair/exchange` with the JSON body `{ code, code_verifier, hub_url }`. ADW checks the code (single use, deleted on any attempt), its expiry, `hub_url`, and that `b64url(SHA-256(code_verifier)) == challenge`. It then generates the site key pair and saves the connection. It responds with:

   ```json
   { "protocol": 1, "connection_id": "uuid", "site_url": "…", "site_name": "…",
     "api": "https://site/wp-json/", "site_public_key": "…", "access": "read", "adw_version": "1.1.0" }
   ```
4. **Confirm.** The hub saves the site, makes a first signed `GET /summary`, and shows the tick.

## Pairing started from ADW (the client site)

1. **Start.** The admin enters the ADD URL under Settings → Dashboard Widgets → Connections. ADW fetches `GET {hub}/?rest_route=/add/v1/hub` and checks it. It stores `{ verifier, hub info, access, user }` under `state` for **15 minutes**, then sends the browser to `authorize_url` with these parameters:
   - `site` = `home_url`
   - `site_name`
   - `state`
   - `challenge`
   - `access`
   - `return` = `{admin}/admin-post.php?action=advdw_connect_return`
2. **Approve on the hub.** The ADD user must be logged in with 2FA, and recently re-authenticated. ADD shows the site and the access level.
   - **Approve**: ADD stores `{ challenge, site, user }` under `SHA-256(code)` for 5 minutes and redirects to `return?code=…&state=…`.
   - **Cancel**: ADD redirects to `return?error=access_denied&state=…`.
3. **Exchange.** ADW checks that `state` belongs to the current user. It generates the site key pair and saves the connection **before** calling the hub, so the hub can verify it straight away. Then it calls `POST exchange_url` with:

   ```json
   { "protocol": 1, "code": "…", "code_verifier": "…", "connection_id": "uuid",
     "site_url": "…", "site_name": "…", "api": "…", "site_public_key": "…", "access": "read", "adw_version": "1.1.0" }
   ```

   ADD checks the code and verifier, saves the site, **makes a signed `GET /summary` to prove the site really is at `site_url`**, and responds with `{ "protocol": 1, "connection_id": "uuid", "hub_name": "…", "hub_public_key": "…" }`. ADW checks that `hub_public_key` matches the key it discovered in step 1. If anything fails, ADW deletes the connection.

## Signed requests

Every request after pairing carries these headers:

```
X-ADVDW-Key-Id:    {connection_id}
X-ADVDW-Timestamp: {unix seconds}
X-ADVDW-Nonce:     {16 random bytes, b64url}
X-ADVDW-Signature: {b64url Ed25519 signature of the canonical string}
```

The canonical string is these lines joined with `\n`:

```
ADVDW-SIG-1
{METHOD, upper case}
{REST route, e.g. /advdw/v1/summary}
{query string: parameters except rest_route, sorted by key, RFC 3986 encoded; empty if none}
{connection_id}
{audience: the receiver's host, lower case, e.g. client.example.com}
{timestamp}
{nonce}
{hex SHA-256 of the raw body; the hash of "" for GET}
```

The receiver rejects a request if any of these is true:
- the key id is unknown or the connection isn't active;
- the timestamp is more than **300 seconds** from its own clock;
- the nonce has been seen for that key in the last 10 minutes;
- the signature doesn't verify against the stored public key.

The hub uses one key pair for every site. The connection id and audience in the canonical string stop a request signed for one site being replayed against another.

## Remote updates

Only for a connection whose access is `update`. The site checks, in order:

1. The connection's **effective access** is `update`: it was granted by an administrator (`update_by`) who still has `manage_options` and at least one update capability, remote updates aren't turned off (`ADVDW_DISABLE_REMOTE_UPDATES`, the `advdw_remote_updates_enabled` filter, or `DISALLOW_FILE_MODS`). Otherwise `403 advdw_no_update_access`, logged as *Update refused*.
2. `type` is known and `item` is a plain file or slug (no `..`, no URL). Otherwise `400 advdw_bad_update`.
3. The granting user has the capability for this type (`update_plugins`, `update_themes`, `update_core`, `update_languages`). Otherwise `403 advdw_no_capability`.
4. No other remote update is running on the site. Otherwise `409 advdw_update_busy`.

It then installs the item **as the granting user**, using WordPress's own upgraders, and only if WordPress.org already offers it in the site's update transients (`update_plugins`, `update_themes`, `get_core_updates()`, `wp_get_translation_updates()`). There is no way to name a package. The response is:

```json
{ "ok": true, "type": "plugin", "item": "akismet/akismet.php", "name": "Akismet", "from": "5.3", "to": "5.4", "error": "", "error_code": "" }
```

A failed install returns `200` with `ok: false` and the upgrader's message. Each result is logged on the site (*Update installed* / *Update failed*, with the item and versions).

`summary` and `detail` responses include `"access": "read" | "update"` (the effective access), so the hub learns about a change on its next request.

The hub drives updates one request per item, so no cron or background job is needed and it can show progress live. It asks the user to confirm first, needs a login within the last 15 minutes to start a run (then a run token valid for 30 minutes), and waits up to 10 minutes per item.

## Summary (schema 1)

The summary carries counts, versions, dates and statuses, plus the site's admin email address and icon URL: no other email addresses, usernames, log contents or credentials. The hub may store it.

```json
{
  "schema": 1,
  "generated": 1765370000,
  "site":    { "url": "…", "name": "…", "adw_version": "1.1.0", "wp_version": "7.2", "php_version": "8.3.14",
               "environment": "production", "multisite": false, "locale": "en_GB", "search_visible": true,
               "admin_email": "admin@example.com", "icon": "https://example.com/…/cropped-icon-64x64.png" },
  "php":     { "status": "recommended", "summary": "8.3.15 available" },
  "theme":   { "name": "Twenty Twenty-Five", "version": "1.2", "parent": "", "screenshot": "https://…/screenshot.png" },
  "updates": { "core": "7.2.1", "core_major": false, "plugins": 3, "themes": 1, "translations": 0,
               "last_checked": 1765368000 },
  "plugins": { "total": 18, "active": 15, "inactive": 3,
               "list": [ { "slug": "akismet", "name": "Akismet", "version": "5.3", "active": true, "update": "5.4" } ] },
  "themes":  { "total": 2,
               "list": [ { "slug": "twentytwentyfive", "name": "Twenty Twenty-Five", "version": "1.5", "active": true, "update": null } ] },
  "backup":  { "plugins": [ "UpdraftPlus" ], "last": 1765300000, "success": true, "source": "UpdraftPlus" },
  "errors":  { "day": 4, "counts": { "fatal": 1, "warning": 2, "notice": 0, "deprecated": 1, "database": 0, "other": 0 },
               "last_fatal": 1765000000, "log_exposed": false, "display_errors": false, "debug": false },
  "health":  { "good": 20, "recommended": 3, "critical": 0, "checked": 1765360000 },
  "ssl":     { "valid_to": 1780000000, "trusted": true },
  "domain":  { "expires": 1790000000 },
  "email":   { "provider": "WP Mail SMTP", "config_error": false, "failures_7d": 0, "last_success": 1765369000, "spf": "good", "dkim": "good", "dmarc": "recommended" },
  "server":  { "php_secure": true, "disk_free_ratio": 0.42 }
}
```

Any value can be `null` when it's unknown. The hub must cope with keys being added in later minor versions.

## Errors

Errors are standard WordPress REST error objects. Codes: `advdw_disabled`, `advdw_insecure`, `advdw_bad_signature`, `advdw_unknown_key`, `advdw_stale`, `advdw_replay`, `advdw_bad_code`, `advdw_forbidden`, `advdw_no_update_access`, `advdw_no_capability`, `advdw_bad_update`, `advdw_update_busy`.


## One-click login (ADW 1.1+)

Off by default per connection. A site administrator turns it on in Settings → Connections and picks an
administrator account. Summary and detail responses then include
`"login": { "user": 1, "login_url": "https://site/wp-admin/admin-post.php?action=advdw_hub_login" }`
(or `null` when off).

The hub opens `login_url&token=TOKEN` in the person's browser. `TOKEN` is `b64url(json) "." b64url(sig)`,
where `sig` is the hub's Ed25519 signature (pairing key) over `"advdw-login-v1\n" + b64url(json)` and the
JSON is `{ "c": connection_id, "u": wp_user_id, "a": site_host, "h": hub_user_id, "n": hub_user_name,
"e": expires (≤ 60 s ahead), "j": random_nonce }`. The site checks the signature against the connection's
hub key, the audience, expiry, that `u` is still the chosen administrator, and that `j` hasn't been used,
then logs the browser in and redirects to wp-admin. The hub asks the person to confirm with 2FA or a
passkey (at most every 15 minutes) before it signs a token, and Viewers can't request one.
