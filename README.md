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

## Connecting an AI app

In wp-admin open **NexoForge**:

1. **AI access** tab → *Create AI user* (a limited `nexoforge_ai` user, never an administrator).
2. **Connection** tab → *Generate key*. The key is shown once; copy it. *Regenerate* invalidates the old key immediately, *Revoke* removes it.
3. Copy the endpoint (`/wp-json/nexoforge/mcp`) and follow the guide for your app (Claude Code, Claude Desktop / claude.ai, ChatGPT / Codex, Cursor / generic MCP, Gemini CLI).

The key is sent as `Authorization: Bearer <key>` (or `X-NexoForge-Key: <key>`). Apps that only accept a URL can use `?key=<key>`, but that is **off by default** (setting *Allow the key in the URL*): URLs end up in server and proxy logs, so prefer headers. The **Activity** tab lists the latest snapshots taken before every AI change, with a *Restore* button.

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
