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
