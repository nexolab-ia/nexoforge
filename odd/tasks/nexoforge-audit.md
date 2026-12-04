# NexoForge content audit (phase 2b)

A read-only `audit-content` tool for the AI: it audits a page or a proposal (structure/accessibility, page SEO, simple performance hints) and the AI fixes what it finds through proposals.
Branch: feat/content-audit (from main 6878175). Origin: odd/tasks/nexoforge-mvp.md S6, B16 (L37); L1.

## Specs

- S1 — Scope: "Capas 1+2 + pistas de rendimiento (Recomendado)" — "Estructura, accesibilidad básica y SEO de la página, sin llamadas externas. HTML renderizado y PageSpeed después."
    - S1.1 Layer 1, structure and basic accessibility, read from the content tree: one H1; headings without skipped levels; images without `alt`; empty or generic link/button text; buttons without a URL; long text without headings.
    - S1.2 Layer 2, page SEO: title length; meta description present and of reasonable length, read from Yoast, Rank Math or SEOPress when active; slug; page marked `noindex`.
    - S1.3 Performance hints from data already on the site: heavy images (media library), number of sections/modules.
    - S1.4 No outbound requests; no rendered-HTML analysis and no PageSpeed in this version.
- S2 — Surface: "Herramienta para la IA (Recomendado)" — "Claude audita, explica y corrige vía propuesta. El admin no cambia en esta versión."
- S3 — SEO metadata: "Solo leer por ahora (Recomendado)" — "La auditoría lee y avisa; escribir metadatos de otros plugins viene después, pasando por propuesta."
- S4 — Edition: "Gratuita (Recomendado)" — "Como el modo propuesta: diferenciador para ganar usuarios. Lo avanzado (PageSpeed, multi-página) puede ir a Pro después."
- S5 — Release: "quiero publicar un release cuando ya tengamos un mvp mas concreto" — B15 (v0.1.0) waits for this phase.

## Tasks

- T1 — S1.1, S2 — worker — Audit engine and `nexoforge/audit-content` ability (read-only; target page or proposal; same read rights as get-content/get-proposal). Findings model: id, severity, check, module path, message, fix hint. Layer 1 checks on the content tree. Risk: item 2 (new tool's permission check) — done (5f08eea, ddeb838, 24f071c, c3986ef, a78c240, 7efaa23, ea1e2fa, 2130def, be00111, 25ffbdb, abe7501, dfe685b, adb60ff)
- T2 — S1.2, S3 — worker — Layer 2 page-SEO checks; read-only adapters for Yoast, Rank Math and SEOPress meta (spike their storage first). Risk: none expected (read-only) — in progress (branch feat/content-audit-seo, stacked on PR #10)
- T3 — S1.3 — worker — Performance hints (image weight and dimensions from attachment metadata; section/module counts). Risk: none expected — pending
- T4 — S2 — inline/worker — Tool description, skill workflow (audit → explain → propose fixes), README, translations (9 locales). — pending
- T5 — all — verify — Independent verification + end-to-end test with Claude on the user's test server. — pending

## Log

- L1 (2026-12-04) — User verbatim: "Sigamos con la fase 2b, quiero publicar un release cuando ya tengamos un mvp mas concreto". Exploration map (read-only): the content tree already exposes heading levels, text, image alt, button text/URL (plugin/skill/modules.md:13-68); the plugin produces no final HTML today (Content/TrialRender.php:177 discards it); no SEO-plugin integration exists; proposal mode (2a) lets fixes go through approval; no DOMDocument use in the plugin; outbound requests only via SSRF-safe wrappers (OAuth/Cimd.php:315, Content/MediaUploader.php). Decisions: S1–S4 verbatim.
- L2 (2026-12-04) — User verbatim: "Arranca con T1". PR shape as proposed: PR A = T1, PR B = T2+T3, PR C = T4 + E2E.
- L3 (2026-12-04) — T1 implemented (worker): 5f08eea engine (Text, RichText via DOMDocument LIBXML_NONET, Engine: 6 checks, MAX_FINDINGS 100, LONG_TEXT_WORDS 300), ddeb838 ability nexoforge/audit-content (id → Posts::readable like get-content; proposal → Proposals\Abilities::can_get; delete proposal → nexoforge_audit_nothing), 24f071c check tests. Parent found (Divi module-default-render-attributes.json) that heading modules without a level render as H1 (blurb h4, cta h2); worker c3986ef: effective level from Gateway::module_schema defaults (fallback Engine::DEFAULT_LEVELS), blurb/CTA titles and bodies audited. RED→GREEN each round; suites 1100 / 911. Limits: other modules with default headings not audited yet; levels set only via presets not seen; path notation copied from Diff (private helpers).
- L4 (2026-12-04) — Native review review-f53392e10cbef0cc approved T1 with advisories; fixed by worker a78c240 (empty rich-text headings ignored, Diff path invariant test) and 7efaa23 (description from short sentences + Engine::CHECKS); R3-002 accepted (whitespace word count). Independent verify (Risk: item 2): permissions met (700 + 385 parity cases vs get-content/get-proposal, MCP 403 when AI access off), read-only and S1.4 met (0 writes, 0 HTTP, XXE/DTD/XInclude inert), contract met; DEFECT S1.1: Divi 5 Blurb title is an object title.innerContent.*.text (blurb/conversion-outline.json:66, BlurbModule.php:1767-1781) — audit read it as a string, missing real Blurb headings; pre-existing: plugin/skill/modules.md:86 documents the Blurb title as a string, so Blurbs created by the AI render with no title.
- L5 (2026-12-04) — Blocker fixed by worker: ea1e2fa (skill: Blurb title object {text,url?,target?}; pre-existing bug, AI-created Blurbs had no title), 2130def (word count across blocks; XXE/DTD inert test), be00111 (Blurb object titles, level case/trim, Blurb image alt, more generic texts), 25ffbdb (write/HTTP guard; Divi render test of assumed heading tags). review-ccf025f112ea4122 approved; advisories fixed in abe7501 (Blurb useIcon default from Divi, 'off') and dfe685b. Re-verify (Risk: item 2): T1/S1.1/S1.4/S2 met on 14 live Divi pages (audit matches rendered HTML), 0 writes/HTTP, permission parity 132 cases; advisory fixed in adb60ff (levels outside h1–h6 render as non-headings, e.g. <h7>, <p>; unset/empty → default). Suites 1121 / 929. Remaining limits: desktop breakpoint only; modules other than Heading/Blurb/CTA with default headings not audited; preset-only levels unseen; patterns.md three-blurb pattern renders h2→h4 and is flagged as a skip (T4 skill workflow). T1 closed.
- L6 (2026-12-04) — User verbatim: "PR A ahora y sigo con T2 (Recomendado)" — push feat/content-audit, open PR A (T1) against main, user merges; T2 continues on a branch stacked on it.
- L7 (2026-12-04) — PR A opened: #10 (feat/content-audit → main). T2 started on feat/content-audit-seo, stacked on #10.
