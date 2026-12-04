# NexoForge

WordPress plugin that connects AI assistants (over MCP) to Divi 5 sites so they can read the
design system and build Divi 5 pages. Free core; Pro add-on planned.

Divi is a registered trademark of Elegant Themes, Inc. NexoForge is not affiliated with nor
endorsed by Elegant Themes.

## Repository layout

| Path | Contents |
| --- | --- |
| `plugin/` | The WordPress plugin (mounted as `wp-content/plugins/nexoforge`) |
| `docker-compose.yml`, `bin/` | Local development stack |
| `docs/` | Technical notes (spikes, architecture) |
| `odd/tasks/` | Feature specifications and task tracking |

Shipped locales (admin UI and MCP messages): English plus Spanish — `es_ES`, and LATAM `es_MX`, `es_AR`, `es_CO`, `es_CL`, `es_PE`, `es_VE`, `es_UY`, `es_EC` (neutral *tú*; voseo in `es_AR` and `es_UY`).

## Connecting an AI app

In wp-admin open **NexoForge**:

1. **AI access** tab → *Create AI user* (a limited `nexoforge_ai` user, never an administrator). Whichever way an app connects, it acts as this user, so it only works while the user exists and *AI access* is on.
2. **Connection** tab → copy the endpoint (`/wp-json/nexoforge/mcp`) and follow the guide for your app (Claude Code, Claude Desktop / claude.ai, ChatGPT, Codex, Cursor / generic MCP, Gemini CLI).

**Sign in with WordPress (OAuth) — recommended.** Paste only the endpoint URL in your app; it opens a WordPress consent page where an administrator approves the connection. No key is copied around, and access can be revoked per app:

| App | How |
| --- | --- |
| Claude (claude.ai / Desktop) | Customize → Connectors → + Add → *Add custom connector* → paste the URL, sign in with WordPress. Claude registers itself (CIMD or "Register automatically"); the callback `https://claude.ai/api/mcp/auth_callback` needs no setup. |
| Claude Code | `claude mcp add --transport http nexoforge <endpoint>`, then `/mcp` inside Claude Code to sign in. |
| ChatGPT | Plugins → + → *Add custom MCP server* (older: Settings → Apps → Create) → URL, authentication OAuth (template: not yet tried in the real ChatGPT UI, so the guide is marked "not verified"). |
| Codex | `[mcp_servers.nexoforge] url = "<endpoint>"` in `~/.codex/config.toml`, then `codex mcp login nexoforge`. |
| Gemini CLI | `"nexoforge": { "httpUrl": "<endpoint>" }` in `~/.gemini/settings.json`, then `/mcp auth nexoforge`. |
| Cursor / generic | `"nexoforge": { "url": "<endpoint>" }`; the client signs in if it supports OAuth for remote servers. |

The **Connected apps** section of the Connection tab lists the apps with a live sign-in (name, source — the domain of its client metadata document or "registered automatically" — who approved it, since when, last used). *Disconnect* revokes every token of one app at once (and removes the app if it registered itself); *Disconnect all apps* does it for all of them and also revokes any other live token (for example of an app whose record was deleted). They have to sign in again.

**Connector key — alternative** for apps without OAuth. **Connection** tab → *Generate key*; the key is shown once, copy it. *Regenerate* invalidates the old key immediately, *Revoke* removes it. The key is sent as `Authorization: Bearer <key>` (or `X-NexoForge-Key: <key>`; claude.ai custom connectors cannot send it, use OAuth there). Apps that only accept a URL can use `?key=<key>`, but that is **off by default** (setting *Allow the key in the URL*): URLs end up in server and proxy logs, so prefer OAuth or headers. The **Activity** tab lists the latest snapshots taken before every AI change, with a *Restore* button.

**What the AI may do** (AI access tab, option `nexoforge_ai_write_mode`): *Apply changes directly* (default), *Drafts only* (the AI cannot publish nor touch published content; it replaces the old *Require drafts* checkbox, whose value is migrated to this option on load) or *Everything as a proposal*: `create-content`, `update-content`, `delete-content` and `rollback` run the same validation and trial render but store a private `nexoforge_proposal` (no UI, no REST) instead of writing, and answer `{proposal_id, status: "pending", …}`. The AI reads its own proposals and the reviewer's comments with `list-proposals` / `get-proposal`. A value of the option that is not one of the three levels is treated as proposals. Every receipt (and `get-proposal` / `list-proposals`) carries `review_url` (the Proposals screen, on the row of that proposal) next to `preview_url`; the AI tells the user the change is waiting and gives them that link.

**Who decides, and the email.** Whoever can `edit_post` the target (plus `delete_post` for a deletion; `publish_posts` of the type for a new page) approves or rejects on the **Proposals** screen (a submenu of NexoForge for administrators, a top-level item for editors and authors, with a counter of what waits for them). When the AI stores a proposal, those people also get a plain-text email (in their own language) with the review link and the preview link first, and then, after the links, everything the AI wrote (what it proposes, with its titles, and its reason) on quoted, attributed lines (`The AI proposed: "…"`, `The AI wrote: "…"`, so text written by the AI cannot pass for the site's own); if another plugin switches site mail to HTML through the `wp_mail_content_type` filter, that text is escaped (HTML set another way, e.g. from `phpmailer_init`, is not detected). **Mails are sent in the background**: the AI's tool call only queues the proposal and a WP-Cron event (`nexoforge_send_proposal_mail`) sends it, so it never waits for mail and a mail problem never fails a proposal (the queue holds at most 100 proposals; an unsent mail is not retried; a run attempts at most 50 mails, sent or failed, and the rest waits for the next event; the filter `nexoforge_proposal_mail_per_run( int $max )` changes that number; progress is saved after every mail, so a run cut short repeats at most the one mail that was going out when it stopped. The options have no atomic update, so two proposals stored in the same few milliseconds can, rarely, lose one mail; the proposal itself is never lost). **A person gets at most one mail per page per hour** (for a new page, per post type): proposals that arrive in that hour are gathered into the next mail, which lists every one of them that person has not been mailed about yet. Who may decide is checked again when the mail is sent, and proposals already decided by then are skipped. Candidates are the target's author, the administrators and the editors (the first 100 users by ID of each role; use the filter for more); the AI user is never mailed; nobody gets two copies; at most 20 people are mailed per proposal. The filter `nexoforge_proposal_recipients( int[] $user_ids, int $proposal_id )` returns the user IDs to mail: return `array()` to send nothing, or add the IDs of people with a custom role (only people who may decide the proposal are kept, and the cap and the AI-user exclusion still apply afterwards). There is no per-user opt-out. The queue and throttle state are two non-autoloaded options and one cron event, all removed when the plugin is deleted (the event also when it is deactivated).

**Statuses:** `pending` (waiting), `approved`, `rejected`, `stale` (the page changed after the proposal was made; it is never applied: the AI must build a new one) and `applying` (an earlier approval did not finish: the page may already show the change; approving it again settles it from what the page shows, applying it only when it is certain nothing was written, and refusing when it cannot tell, in which case a person checks the page and rejects it).

## OAuth discovery (sign in with WordPress)

NexoForge publishes the standard discovery documents so AI apps can find the sign-in flow on their own. The connector key keeps working unchanged.

| Document | URL |
| --- | --- |
| Protected resource metadata (RFC 9728) | `/.well-known/oauth-protected-resource/wp-json/nexoforge/mcp` (also `/.well-known/oauth-protected-resource`) |
| Authorization server metadata (RFC 8414) | `/.well-known/oauth-authorization-server` (plus `/.well-known/oauth-authorization-server/<path>` if WordPress lives in a subdirectory) |

Every `401` from the MCP endpoint carries `WWW-Authenticate: Bearer resource_metadata="<protected resource metadata URL>"` (plus `error="invalid_token"` when a credential was sent but is wrong). `403` (AI access off) is unchanged.

Advertised endpoint URLs (owned by `plugin/src/OAuth/Endpoints.php`): authorize `/?nexoforge_oauth=authorize` (browser page), token / register / revoke at `/wp-json/nexoforge/oauth/token|register|revoke`.

### Sign-in flow (authorize, token, revoke)

- **Authorize** (browser): `/?nexoforge_oauth=authorize`. Requires `response_type=code`, a known `client_id`, an exactly registered `redirect_uri` (loopback `http://localhost`, `127.0.0.1`, `[::1]` match ignoring the port), PKCE `code_challenge` with `S256` only, `scope` ⊆ `nexoforge offline_access`, and `resource` (if sent) equal to the MCP URL. An unknown client or unregistered redirect URI shows an error page and never redirects; other errors redirect with RFC 6749 parameters (+ `iss`, RFC 9207). Not signed in → WordPress login and back. Only users with `manage_options` can approve; the consent page shows the app, where you return to, and what it can do. Nothing is issued while the AI user is missing or AI access is off. The code lives 60 s and works once.
- **Token** (`POST /wp-json/nexoforge/oauth/token`, form or JSON, public clients): `authorization_code` (PKCE verifier 43–128 characters, `redirect_uri` and `resource` must match) and `refresh_token`. Access tokens last 1 hour; a refresh token is issued only with `offline_access`, is rotated on every use (the old one dies at once) and idles out after 30 days. Reusing a code revokes every token issued from it (codes are strictly single-use, no grace). **One retry for refresh tokens:** if a rotated refresh token is presented again by the same client within 30 seconds of its rotation (typically a lost response) and the refresh token issued in exchange has not been used yet, NexoForge revokes those unused successors and issues a fresh pair instead of punishing the retry. That retry is **one-time per rotated token**, claimed atomically in the database: a second retry of the same token, a retry outside the 30 seconds, or a retry after the successor was used revokes the whole token family. Presenting a successor that a retry replaced (the app never received it) also revokes the family. Two simultaneous requests with the same unused refresh token behave the same way: the one that loses the race is treated as that one retry (so only the loser's pair stays valid, and a client that keeps the other response will be asked to sign in again). Reusing a code revokes every token issued from it (codes are strictly single-use, no grace). A client only gets a refresh token (and may use the `refresh_token` grant, otherwise `unauthorized_client`) if it registered that grant type. Exchanging a code or refresh token and storing the new tokens is one database transaction (a failed issue or commit does not burn the code or the refresh token). Access tokens are re-checked on every MCP request: if the approving user was deleted or lost `manage_options`, the token is rejected with `401 invalid_token` and its family is revoked.
- **Revoke** (`POST /wp-json/nexoforge/oauth/revoke`, RFC 7009): always `200` for unknown tokens; revoking a refresh token revokes its family.
- **MCP**: `Authorization: Bearer <access token>` runs the request as the AI user, with the same AI-access switch (`403`) and draft-only rules as the connector key. A bad, expired or revoked token gets `401` with the `WWW-Authenticate` challenge (`error="invalid_token"`).
- **Storage**: tables `{prefix}nexoforge_oauth_clients` (apps) and `{prefix}nexoforge_oauth_tokens` (codes, access and refresh tokens as SHA-256 hashes only, plus family, client, scope, resource, approving admin, expiry), created with dbDelta on activation and whenever the schema version changes. A daily cron removes expired rows; deleting the plugin drops both tables and removes the CIMD cache and the rate-limit counters.
- **Client ID Metadata Documents (CIMD, preferred)**: an app can use an `https://…/path` URL as its `client_id`; NexoForge fetches the JSON document behind it (`client_id` must equal the URL exactly, `redirect_uris` required, `client_name` optional, `token_endpoint_auth_method` absent or `none`) and registers or refreshes the app (`source` = `cimd`). The consent page states that the app's name and identity come from the domain of that URL. Safeguards: https only, no fragment, userinfo or dot segments; the host is resolved and every address must be public (loopback, private, link-local such as `169.254.169.254`, CGNAT, multicast, reserved, documentation, NAT64/6to4/Teredo, IPv6 ULA and IPv4-mapped addresses are refused; IP literals and `localhost` too), on top of WordPress' `wp_safe_remote_get`; no redirects, 5 s timeout, 5 KB body cap, `application/json` only; hosts written with a trailing dot are refused; the connection is pinned to the addresses that were checked (`CURLOPT_RESOLVE` via `http_api_curl`), so the fetch is refused when WordPress will not use cURL; at most 10 fetches per host and 60 for new apps overall per 10 minutes (failed fetches count; refreshing an app that is already stored only spends the per-host budget). **Only the authorize page fetches, and only for a logged-in user who can manage options**: the token endpoint and anonymous requests use stored apps only and never trigger a fetch. `grant_types` and `response_types` must be lists of strings that include `authorization_code` and `code` when present (a list with any non-string entry makes the document invalid, exactly as in DCR); other values (Claude declares the jwt-bearer grant, for example) are ignored, and only `authorization_code`/`refresh_token` are stored (absent means both). A resolved app is cached for the document's `Cache-Control: max-age`, clamped to 5 minutes – 24 hours (1 hour without it). If a refresh cannot reach the document (network error, 5xx, rate limit) the cached copy keeps working for at most 24 hours since it was fetched, then the app is refused; the token endpoint never fetches for an authorization-code exchange, and refuses it (`invalid_client`) once the stored app is past that 24-hour bound until an administrator's authorize page refreshes it. A refresh-token grant is different: when the presented refresh token is valid and belongs to that app, the token endpoint re-fetches the document itself (same SSRF rules and per-host budget, no global budget), so a connected app keeps refreshing past the 24-hour bound without re-consent. The re-fetched document applies to that same request: if it no longer lists `refresh_token` the request is refused with `unauthorized_client` and the app's token family is revoked (it can no longer refresh); only the grant types matter there (a refresh carries no redirect URI, the name is display-only). If the document is now invalid or missing, the app is removed and its tokens revoked (`invalid_client`); if it cannot be reached (network error, 5xx, rate limit) the request is refused with `503 temporarily_unavailable` (`Retry-After: 60`, `Cache-Control: no-store`) and the tokens stay valid, so the same refresh token works once the document is reachable again. Unknown or forged refresh tokens never trigger a fetch. A refresh that returns an invalid or missing document removes the app. For tests and local development only, the filter `nexoforge_oauth_cimd_allow_private` (default `false`) lets private hosts through; it never relaxes the URL or document rules.
- **Dynamic Client Registration (DCR, RFC 7591)**: `POST /wp-json/nexoforge/oauth/register` with a JSON body. Public clients only: `token_endpoint_auth_method` `none` (the default; anything else is `invalid_client_metadata`), `grant_types` must be a list of strings that includes `authorization_code` (a non-string entry is `invalid_client_metadata`; unsupported extras are dropped, not refused; `authorization_code`/`refresh_token` are stored and enforced; default `authorization_code`, RFC 7591), `response_types` must be a list of strings that includes `code` (extras dropped, non-string entries refused); the 201 lists only what was accepted, 1–10 `redirect_uris` (redirect URI allow-list, the same everywhere: `https` on any host, `http` only on loopback, and private-use schemes only in reverse-DNS form with a dot such as `com.example.app:/cb`, or listed in the filter `nexoforge_oauth_allowed_redirect_schemes` (default: `cursor`); `search-ms`, `ms-msdt`, `intent`, `javascript`… are never accepted; otherwise `invalid_redirect_uri`), `client_name` sanitised and cut to 100 characters. Answers `201` with `client_id` (random, unguessable), `client_id_issued_at`, `client_name`, `redirect_uris`, `grant_types`, `response_types`, `token_endpoint_auth_method`; errors are RFC 7591 JSON with `400`. Abuse limits: 10 attempts per hour per IPv4 address or per IPv6 /64 prefix (IPv4-mapped IPv6 addresses such as `::ffff:203.0.113.7` count as the IPv4 address; a subscriber usually owns a whole /64, so rotating addresses inside it shares one budget) (`429` + `Retry-After`), at most 200 registered apps that never got a token (when the cap is reached the oldest never-used one is evicted to make room, but never one younger than 15 minutes or with an outstanding authorization code; if none can be evicted the answer is `503 temporarily_unavailable` with `Retry-After`) and the daily cron removes DCR apps that never got a token within 24 hours. **Client address:** `REMOTE_ADDR`, or `CF-Connecting-IP` when the request comes from one of Cloudflare's published edge ranges (bundled list, copied 2026-12-03; override with the filter `nexoforge_trusted_proxy_ranges`). `X-Forwarded-For` and other headers are never trusted; behind any other proxy that does not restore the client address everyone shares one budget unless you return the address from the filter `nexoforge_oauth_client_ip` (`$ip`, `$remote_addr`). CORS is open like the token endpoint and responses are `Cache-Control: no-store`.
- **DCR is deprecated** in the MCP authorization spec as of 2026-07-28 in favour of CIMD. NexoForge keeps it for clients that do not support CIMD yet (decision S5.9b: CIMD + DCR).
- **Connected apps (admin)**: the Connection tab lists the apps with a live token family (unrevoked, unexpired access token or unrotated refresh token) and offers *Disconnect* per app and *Disconnect all apps* (capability `manage_options`, nonce per action; the per-app nonce is bound to the client id). Disconnecting revokes all token families of the app and deletes DCR apps; CIMD apps keep their cached record. *Disconnect all apps* revokes every live token row, listed or not. Deleting an app record anywhere (disconnect, CIMD removal or expiry, DCR purge or eviction) revokes its tokens in the same operation, and a token whose app record no longer exists is refused (`401 invalid_token` on MCP, `invalid_grant` at the token endpoint) and revoked. "Last used" is the last time the app got tokens (sign-in or refresh), not the last MCP call.

Requirements and limits: the `/.well-known/*` request must reach WordPress (the default `.htaccess` / nginx `try_files` of pretty permalinks does this). Without pretty permalinks the web server usually answers `/.well-known/*` itself with a 404, and the MCP URL (`/?rest_route=/nexoforge/mcp`) has no path, so the `401` points to the root-form document; enable pretty permalinks (or route `/.well-known/` to `index.php`) for OAuth discovery. If WordPress is installed in a subdirectory, `/.well-known/` must be routed from the host root to WordPress. No rewrite rules are used, so nothing needs flushing.

## Local development

Requirements: Docker (OrbStack on macOS) and a Divi 5 theme zip.

```bash
bin/setup.sh                          # WordPress + Divi + plugin, first run
DIVI_ZIP=/path/to/Divi.zip bin/setup.sh   # if the zip is not in ~/Downloads
NEXOFORGE_PORT=8090 bin/setup.sh      # other port (default 8088)
```

- Site: http://localhost:8088 — admin user `admin` / `admin` (local only).
- WP-CLI: `docker compose run --rm cli wp <command>`
- Stop: `docker compose down` (add `-v` to wipe the database and WordPress files).

The Divi zip is mounted read-only and never committed.

## Development commands

| Command | What it does |
| --- | --- |
| `bin/composer.sh <args>` | Composer for `plugin/` in a container (no host PHP needed) |
| `bin/test.sh [phpunit args]` | PHPUnit integration suite inside the WordPress container, against a separate `wordpress_test` database with Divi 5 active |
| `bin/i18n.sh` | Regenerate `languages/nexoforge.pot`, update `.po` files, compile `.mo` |

Requirements of the plugin: WordPress 6.9+ (Abilities API), PHP 8.1+, Divi 5 theme or child theme.
The WordPress MCP Adapter is bundled through Composer with the Jetpack Autoloader.

## CI

GitHub Actions (`.github/workflows/ci.yml`) runs on pushes to `main` and `feat/**` and on pull requests:

- **tests**: builds the same Docker stack as local (`bin/setup.sh`, without Divi) and runs `bin/test.sh --exclude-group divi`. Always runs.
- **tests-divi**: installs Divi from a private zip and runs the full `bin/test.sh`. Runs only when the `DIVI_ZIP_URL` secret is available; on fork PRs (no secrets) it is skipped, not failed.
- **build**: runs `bin/build.sh` and checks that the release zip has no `tests/` or dev packages.

Tests that need Divi are tagged `@group divi`. To simulate a Divi-less stack locally: `NEXOFORGE_TESTS_WITHOUT_DIVI=1 bin/test.sh --exclude-group divi`.

To enable the Divi job, add the repository secret `DIVI_ZIP_URL` (Settings → Secrets and variables → Actions): a private, direct-download URL to the Divi zip. The workflow masks it, downloads the zip to a temporary path and never uploads or caches it. Never commit Divi to the repository.
