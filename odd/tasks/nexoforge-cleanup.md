# NexoForge post-proposals cleanup

Close the proposal-mode feature administratively and harden small leftovers before a possible v0.1.0 release (B15).
Branch: chore/post-proposals-cleanup (from main 37a6fc6). Origin: L1.

## Specs

- S1 — Administrative close: "registrar en el feature doc los merges del #7 y el #8 y el CI verde en `main`"; "borrar las ramas remotas ya mergeadas"; "marcar B16 / fase 2a como hecho en el backlog del MVP".
- S2 — A4: "los registros de lock (`nexoforge_lock_*`) no se borran al desinstalar el plugin" → deleting the plugin removes every `nexoforge_lock_*` option.
- S3 — CI: "actualizar `actions/checkout@v4` (usa Node 20, que está deprecado)".
- S4 — B10 (odd/tasks/nexoforge-mvp.md B10, L18, L19): "Una instalación rota re-ejecuta la creación de tablas en cada carga de página, y la migración de esquema 1→2→3 no tiene test".

## Tasks

- T1 — S1 — inline — Proposals log L30, MVP backlog B16 phase 2a done, remote merged branches deleted. — done
- T2 — S2 — inline — uninstall.php removes `nexoforge_lock_*` options; test. Risk: none (lock rows are ephemeral, not user data; look-alike names pinned) — done (d3b673c)
- T3 — S3 — inline — actions/checkout to a Node 24 major in .github/workflows/ci.yml. Risk: item 5 (CI) — done (ee7d9ab; CI run on the PR proves it)
- T4 — S4 — worker — Stop re-running dbDelta on every request for a broken install (bounded retry + admin notice kept) and add an automated 1→2→3 schema upgrade test. Risk: item 1 (schema) — done (6243750, 2fdcbb9, e87be34, f2171ea, af0f131)

## Log

- L1 (2026-12-04) — User verbatim: "Comencemos con la recomendación, con la recomendación de la opción 1." Option 1 as proposed: "el cierre administrativo del grupo 1, más una limpieza corta con A4, la actualización del CI y B10". The 8 merged remote branches (docs/post-merge-backlog, feat/nexoforge-mvp, feat/proposal-mode, feat/proposal-notify, feat/proposal-preview, feat/proposal-review, fix/backlog-b1-b5-b8, fix/backlog-round-2) were verified as ancestors of origin/main and deleted.
- L2 (2026-12-04) — T2: LifecycleTest seeds lock rows and look-alikes (nexoforge_lockdown, nexoforgeXlockXkeep); RED on both uninstall paths; a plain DELETE stayed RED because non-autoloaded options live in the object cache, so uninstall lists `nexoforge\_lock\_%` names and calls delete_option() for each → GREEN 6/6. README notes it. T3: actions/checkout v4 → v5 (node24; v6/v7 exist but add unrelated behaviour changes, the deprecation only needs v5).
- L3 (2026-12-04) — T4 done. Worker 6243750: failed install sets a one-hour transient; maybe_upgrade skips dbDelta while it exists; notice kept; activation retries at once; RED 'dbDelta ran 6 times, expected 1' → GREEN; schema 1→2→3 upgrade tests with rows (characterisation, passed at once). Parent: notice text no longer claims 'next page load' (2fdcbb9) + 9 locales (e87be34). review-f86a1d314f17a8e5 (risk, resilience, reliability) approved; advisory R3-backoff-needs-writable-store: (b) marker not tied to the schema version would delay an upgrade after a plugin update up to an hour → fixed in f2171ea (marker stores Schema::VERSION; RED observed); (a) with a read-only DB and no persistent object cache the transient cannot be stored, so retries stay per request as before the change — accepted. Suites 1056 / 867. Pending: independent verify for T3 (item 5) and T4 (item 1); CI on the PR proves T3.
- L4 (2026-12-04) — Independent verify (Risk: item 5 + item 1) of T2-T4: items 1-4 and S2-S4 met, no defect; suites 1056 / 867; probes on the test DB (both uninstall paths, look-alike names, back-off expiry/re-arm, older marker, activation, translations .po/.mo). Its regression tests added and A1 (install failure transient survived plugin deletion) fixed in af0f131 (RED observed on drop and both uninstall paths); A2 (LIKE is case-insensitive under the column collation) accepted — option names already compare case-insensitively. Suites 1058 / 869. Live proof of T3 pending: CI on the PR.
- L5 (2026-12-04) — User verbatim: "Push + PR, y merge cuando el CI pase (Recomendado)" — push, open the PR against main, merge with a merge commit when CI is green.
- L6 (2026-12-04) — PR #9 merged into main (6878175); CI on main green; branch deleted. Feature delivered.
