# NexoForge MVP — WordPress plugin (MCP connector + design system for Divi 5)

Objective: own implementation of an AI/MCP connector plugin for Divi 5 (free core, Pro add-on later). Branch: `feat/nexoforge-mvp`. Delivery: `ask-on-risk`.
Test runner: PHPUnit inside the local Docker (OrbStack) stack; exact command recorded in T3.

## Specs

- S1 — Product: "quiero desarrollar un proyecto como plugin de WordPress pero que funcione con Divi" … "quiero crear mi propia versión llamada NexoForge". Reference product (features only, no code reuse): https://wordpress.org/plugins/wiplink-mcp-for-divi-5/
- S2 — Approach: "1. Implementación propia". No fork, no copied code or assets, no "Wiplink"/"Divi Connect" naming. "Divi" only used descriptively with a non-affiliation notice.
- S3 — Local environment: "Habría que crear un entorno local con overlap stack y además tengo divi en la carpeta de descargas". Assumption: "overlap stack" = OrbStack (installed, Docker 29.8.2). Divi source: `~/Downloads/Divi.zip` (Divi 5.19.1); the theme zip is never committed.
- S4 — Scope order: "3Y arranquemos como le indica" → Phase 0 (spike) + Phase 1 (free MVP) first; Pro later.
- S5 — MVP (free) capabilities, as proposed and accepted:
  - S5.1 AI connection over MCP authenticated by a per-site connector key that can be regenerated (old key invalid immediately).
  - S5.2 A dedicated AI WordPress user with a limited role (never administrator) and an "AI access" on/off switch.
    - S5.2a Pages the AI may modify: "Todas las páginas (Recomendado)" — including pages created by humans (always with snapshot + rollback, S5.6).
    - S5.2b Publishing: "Sí, con un ajuste para exigir borrador" — publishes by default; an admin setting restricts the AI to drafts (base of the future "modo propuesta", S6).
    - S5.2c Content types in the MVP: "Páginas, Entradas (posts), Proyectos de Divi, Subir imágenes a medios".
    - S5.2d Design (assumption): role `nexoforge_ai` with read + edit/publish/delete (own, others, published) for pages and posts (Divi `project` uses post capabilities) + `upload_files`; no `unfiltered_html`, no option/plugin/theme/user/file capabilities. Switch off → the AI user has no capabilities at all. Draft-only → publish_*, edit_published_* and delete_published_* removed for the AI user (strict reading of "exigir borrador": it only works on unpublished content). Switches fail closed. The AI user is never adopted from an account the plugin did not create; deleting it reassigns its content.
  - S5.3 Read the site design system: global colors, variables (font/color/gradient/number), module presets.
  - S5.4 Read the Divi module schema of the site.
  - S5.5 Create, read, update, list and delete Divi 5 pages; output must be valid Divi 5 content.
  - S5.6 Snapshot of a page before every AI change, and rollback.
  - S5.7 A built-in Divi 5 skill (instructions for the AI) served through the connector.
  - S5.8 Minimal admin screen: connector URL, key regeneration, AI access switch.
  - S5.9 Sign in with WordPress (OAuth) — after S5.1 works.
- S6 — Differentiators chosen by the user (roadmap, phases 2–4; no MVP task yet): "Español de primera + mercado LATAM", "Modo 'propuesta' con aprobación humana", "Auditoría SEO + accesibilidad + performance", "Modo agencia multi-sitio". MVP impact only: admin UI translatable with Spanish shipped (assumption).
- S7 — Pro (later, separate add-on): write design system, size scale, Theme Builder, menus/site settings, WooCommerce, Figma import, project memory, multisite.

## Tasks

- T1 — S3 — inline — Docker (OrbStack) stack: WordPress + DB + wp-cli, Divi 5.19.1 installed from the local zip, plugin dir mounted. — done (b563a81; WP 7.1.5 + Divi 5.19.1 active, home/REST/permalink 200)
- T2 — S5.3, S5.4, S5.5 — inline — Spike: document Divi 5 storage (page content format, global colors/variables/presets, module schema source) and validate WordPress Abilities API + MCP Adapter availability → `docs/spike-divi5.md`. — done (4befb8e)
- T3 — S1, S2, S6 — inline — Plugin skeleton: `nexoforge.php`, Composer PSR-4, PHPUnit in container, i18n (es). — done (500f271, 542ced0; RED: missing plugin fatal + es_ES string untranslated → GREEN 6/6)
- T4 — S5.2, S5.2a-d — worker — AI user, role/capabilities, AI access switch. Risk: item 2. — done (0e4165b, ccfb2e3; RED 11 errors → GREEN 33/33)
- T5 — S5.1 — worker — MCP endpoint + connector key auth. Risk: item 2. — done (73ff585, 530b2e2; RED 12 errors → GREEN 52/52)
- T6 — S5.3, S5.4 — worker — Read tools: design system + module schema. — done (33fa2e9; RED 2 errors/7 failures → GREEN 66/66)
- T7 — S5.5, S5.2b, S5.2c — worker (with T8) — Page tools + Divi 5 content validator. — pending
- T8 — S5.6, S5.2a — worker (with T7) — Snapshots + rollback. — pending
- T9 — S5.7 — inline — NexoForge Divi 5 skill served via MCP. — pending
- T10 — S5.8 — inline — Admin screen. — pending
- T11 — S5.9 — inline — OAuth sign-in. Risk: item 2. — pending

Forecast: ~3,000–4,500 authored lines → multiple slices; boundaries recorded at commits.

## Log

- L1 (2026-12-02) — User request verbatim: "Ahora comenzaremos el proyecto bueno quiero desarrollar un proyecto como plugin de WordPress pero que funcione con Divi y quiero basarme en un proyecto que actualmente se encuentra que tiene características free y a la vez otras características que son profesionales que por eso hay que pagarlos pero quiero crear mi propia versión llamada NexoForge este es el proyecto https://wordpress.org/plugins/wiplink-mcp-for-divi-5/. Analiza primero y muestrame tu propuesta"
- L2 (2026-12-02) — User decisions verbatim: "1. Implementación propia 2. Habría que crear un entorno local con overlap stack y además tengo divi en la carpeta de descargas 3Y arranquemos como le indica 4Por el momento no tengo algo diferenciador, no sé si tú tienes algo diferenciador que podamos agregarle." Then selected all four proposed differentiators (S6).
- L3 — Analysis evidence: reference plugin v2.6.2, GPLv2, ~70k PHP lines / 89 files, ~60 `divi_*` MCP tools, OAuth+CIMD, AI user, snapshots, 19-file Divi 5 skill. Environment: OrbStack + Docker available; no host PHP/Composer → everything runs in containers. `~/Downloads/Divi.zip` = Divi 5.19.1.
- L4 — T1 done: `bin/setup.sh` → WordPress 7.1.5, Divi 5.19.1, http://localhost:8088 200, REST 200, pretty permalinks 200, .htaccess forwards Authorization header.
- L5 — T2 part A (explorer): mcp-adapter 0.7.2, Composer `wordpress/mcp-adapter` (needs jetpack-autoloader), docs say bundling "is not recommended" (conflicts) — use Jetpack Autoloader; hook `mcp_adapter_init`, `create_server(...)` with permission callback receiving WP_REST_Request; abilities need registered category, `meta.mcp.public`. Gap: whether permission callback may `wp_set_current_user()`. Explorer had no shell → part B (Divi source) done inline.
- L6 — T2 done: Divi 5 block markup verified by render (page id 4 `/spike-d5/` shows et_pb_section_0/row_0/text_0); module schema via `ModuleRegistration::get_module_settings()` (WP_Block_Type) verified in WP-CLI; colors/variables/presets via `GlobalData`/`GlobalPreset` (options `et_global_data`, `global_variables`, `builder_global_presets_d5`). Open: `_et_pb_use_divi_5` necessity (T7); `wp_set_current_user` in transport permission callback (T5). Next: T3.
- L7 — T3 done. Runner: `bin/test.sh` (PHPUnit 9.6 in the wordpress container, DB `wordpress_test`, Divi active) → 6 tests OK. Native review lineage review-c16e4500b521f6a3 over b563a81..500f271: tier high (escalated item 5), approved, acknowledged (authority burned). Independent verify: S1–S4, S6-i18n met. Applied advisories in 542ced0 (Divi detected by theme Name; dependency notice gated by capability; test asserts twentytwentyfive exists). Follow-ups (not done): version-floor + child-theme tests (R3-001); release build with `--no-dev` and without tests/ (R1-001/R1-002); vendor guard should detect partial installs (R3-003); missing-deps path test (R3-004); WP_TESTS_DB_NAME guard (R3-005); i18n date churn (R3-006); ship es_MX/es_AR/etc. locales for LATAM (S6). Reviewed boundary now 500f271. Next: T4.
- L8 (2026-12-02) — User decisions verbatim: "1. ¿Qué páginas puede modificar el usuario de IA? — Todas las páginas (Recomendado) 2. ¿La IA puede publicar directamente? — Sí, con un ajuste para exigir borrador 3. ¿Qué tipos de contenido entran en el MVP? — selected: Páginas, Entradas (posts), Proyectos de Divi, Subir imágenes a medios". Added S5.2a-d. T4 routed to a worker (context backstop).
- L9 — T4 done. Native review review-14a3c07692a3b35b over 500f271..0e4165b: high (item 2), approved/acknowledged; its advisories fixed in ccfb2e3 (adoption hijack, delete data loss, fail-open switches, draft-only strictness, role label). Independent verify: S5.2, S5.2a-d met (live probe with cleanup: sensitive caps denied even with administrator role/add_cap; access off → no caps; draft-only blocks edit_post on published page; Divi `project` uses post caps). Suggested extra tests (project caps, add_cap escalation) → fold into T5 worker. Pending review boundary: ccfb2e3 (hardening, not reviewed yet; review with T5). Follow-up: multisite super-admin bypass (single-site only for MVP). Next: T5.
- L10 — T5 done. Endpoint `/wp-json/nexoforge/mcp` (adapter 0.7.2, own `Transport` subclass to keep 401 vs 403), key via Bearer / `X-NexoForge-Key` / `?key=`; sha256-only storage; admin cookie without key → 401; abilities not public (default adapter server cannot see them — rule for T6–T9). Native review review-9ed85739869ba030 over 0e4165b..73ff585 (incl. T4 hardening): high (item 2), approved/acknowledged; R4-001 fixed in 530b2e2 (log internal auth failures). Independent verify: S5.1, S5.2 met with live probes (cleanup done). Follow-ups: T10 must warn that `?key=` leaks into logs and may make it opt-in (R1-001); extra regression tests suggested by verify (session id without key, wrong key with access off → 401, revoke, admin cookie + key runs as AI) → fold into next MCP worker; deprecation-muting path untested (R3-001). Reviewed boundary: 73ff585. Next: T6.
- L11 — T6 done: abilities get-design-system, list-modules (115, `{modules:[...]}`), get-module-schema (compact ≈1.5–1.8 KB); `NexoForge\Divi\Gateway` is the only ET\Builder consumer. Live smoke OK, cleanup done. Assess 73ff585..33fa2e9: medium, reviewDue false (under_budget), no independent verifier → pending slice, boundary stays 73ff585. T7+T8 routed to one worker (dependent: every AI write snapshots first).
