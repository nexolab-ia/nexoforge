# NexoForge — Proposal mode (phase 2a)

Objective: the AI prepares changes as proposals that a human previews and approves before anything reaches the live page. Free plugin. Builds on odd/tasks/nexoforge-mvp.md (S5.2b drafts-only, S5.6 snapshots, L37 analysis).
Branch per slice; delivery ask-on-risk. Test runner: `bin/test.sh` (with Divi) and `NEXOFORGE_TESTS_WITHOUT_DIVI=1 bin/test.sh --exclude-group divi`.

## Specs

- S1 — Order: "Modo propuesta primero (Recomendado)" (then audit, then agency option A + LATAM patterns; see MVP log L37).
- S2 — Approvers: "Quien pueda editar esa página (Recomendado)" — a user who can `edit_post` the target page (or create pages of that type for a new page) may approve or reject.
- S3 — Edition: "Gratuita (Recomendado)" — proposal mode ships in the free plugin.
- S4 — Notifications: "Contador en el menú del admin, Email al aprobador, La IA lo dice en el chat".
- S5 — Design baseline from the analysis (to be confirmed or amended by the spike, T1):
    - S5.1 A 3-level setting replaces the drafts-only switch: apply directly / drafts only / everything as a proposal.
    - S5.2 Proposals are stored privately (no UI, no REST, not queryable) with the new tree, target, reason written by the AI, status (pending / approved / rejected / stale) and a fingerprint of the content they were based on.
    - S5.3 In proposal mode create-content and update-content return "proposal #N" instead of saving; the AI can list its proposals and read rejection comments.
    - S5.4 Admin "Proposals" tab: preview rendered with Divi, per-module summary of changes, Approve / Reject (with an optional comment) / Open in editor.
    - S5.5 Approving re-validates, trial-renders, takes a snapshot and applies; a proposal whose page changed since it was created becomes stale and is never applied blindly.
- S6 — Spike first: "Reliza el merge y arranca spike" — answer, with evidence on the local stack, how to preview a proposal with Divi 5 without touching the live page, and how to produce a readable per-module diff, before any implementation.

## Tasks

- T1 — S5, S6 — worker — Spike: preview options (WordPress autosave preview, isolated render of the target with filtered content, hidden draft clone) measured for fidelity (Divi styles, Theme Builder, dynamic CSS cache), isolation (live page and its CSS cache untouched) and cleanup; per-module diff prototype on real trees → `docs/spike-proposal-preview.md`. No production code. — in_progress

## Log

- L1 (2026-12-03) — Origin: MVP backlog B16 analysis (odd/tasks/nexoforge-mvp.md L37). User decisions verbatim: "Modo propuesta primero (Recomendado)"; "Quien pueda editar esa página (Recomendado)"; "Gratuita (Recomendado)"; notifications "Contador en el menú del admin, Email al aprobador, La IA lo dice en el chat". Then: "Reliza el merge y arranca spike". PR #4 merged (5111d2c); branch spike/proposal-preview.
