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
- T2 — S2 — inline — uninstall.php removes `nexoforge_lock_*` options; test. Risk: item 1 (deletes stored data on uninstall) — pending
- T3 — S3 — inline — actions/checkout to a Node 24 major in .github/workflows/ci.yml. Risk: item 5 (CI) — pending
- T4 — S4 — worker — Stop re-running dbDelta on every request for a broken install (bounded retry + admin notice kept) and add an automated 1→2→3 schema upgrade test. Risk: item 1 (schema) — pending

## Log

- L1 (2026-12-04) — User verbatim: "Comencemos con la recomendación, con la recomendación de la opción 1." Option 1 as proposed: "el cierre administrativo del grupo 1, más una limpieza corta con A4, la actualización del CI y B10". The 8 merged remote branches (docs/post-merge-backlog, feat/nexoforge-mvp, feat/proposal-mode, feat/proposal-notify, feat/proposal-preview, feat/proposal-review, fix/backlog-b1-b5-b8, fix/backlog-round-2) were verified as ancestors of origin/main and deleted.
