# NexoForge site clone / migration

Let the AI rebuild a live web page as native Divi 5 modules, to modify it afterwards, as Novamira shows ("Claude turn an HTML website into real Divi modules").
Branch: feat/site-clone (from docs/audit-close, on main e62ad98). Origin: L1.

## Specs

- S1 — Request: "Era que se pueda como... Clonar algún sitio Y se pueda... O sea, clonar en vivo algún sitio Para después uno modificarlo usando ese como base Como lo hace, novamira. Analízame esa propuesta como se podría implementar. https://novamira.ai/"
- S2 — Allowed uses: "Propio = copia total; ajeno = solo estructura (Recom.)" — "Tu sitio o el de un cliente se migra entero; uno ajeno se usa de referencia: la IA reescribe textos y no copia imágenes ni logos."
- S3 — Approach: "Spike con A y decidir B con datos (Recomendado)" — "Guía de «clonar/migrar» + prueba con Claude en 3 sitios reales; después decidimos si hace falta la herramienta de captura."
    - A = skill-only clone/migrate workflow (Claude captures the source with its own web/screenshot tools; builds with create-content; lands as a proposal; audit-content checks it).
    - B = a plugin capture tool `inspect-url` (server-side SSRF-safe fetch returning a compact outline) — only if the spike shows it is needed.
- S4 — Scope: "Una página por vez (Recomendado)" — "Clonar la página que indiques; varias páginas se hace repitiendo. Menús y header/footer quedan fuera."
- S6 — Next: "Arreglar B18 + completar la guía (Recomendado)" — "Bug del degradado y fondos/fuentes/ícono del blurb en la guía: mejora para todos, gratis, y la base que necesita la clonación."
- S5 — Edition: "Me gustaría que sea una característica pro pero como yo soy desarrollador que la tenga habilitada como tal con una licencia especial en sí" — clone is a Pro feature; the developer gets it enabled through a special (developer) license. No Pro/licensing infrastructure exists yet (MVP S7: Pro is a separate add-on, later) — how Pro is gated is an open decision after the spike.

## Tasks

- T1 — S2, S3, S4 — inline/worker — Spike A: draft the clone/migrate workflow (skill text kept out of the shipped free skill until S5 is decided), run it with Claude on 3 real pages (an own static page, an Elementor/other-builder page, a JS-rendered page), measure visual fidelity, tokens/time, errors, audit findings; write docs/spike-site-clone.md with a recommendation on B. No production code. — done (14a1e7c)
- T2 — S5 — Decide Pro gating (separate add-on vs license key) and the developer license. — decided (L4): separate add-on
- T3 — S6 — worker — B18: the validator refuses (or the pipeline reports) background values that would produce invalid CSS, e.g. a malformed gradient; skill documents section backgrounds (image, gradient, video), Google Fonts by name and Blurb `useIcon:"off"`. Risk: item 1 (content validation on page writes) — pending
- T3+ — defined after T1/T2. — pending

## Log

- L1 (2026-12-04) — Analysis (read-only): Novamira is an open-source MCP plugin giving the AI full WordPress access (PHP, WP-CLI, files, DB); its "clone" is the model converting an HTML site into native Divi modules (video 2026-08-12), not a dedicated tool. NexoForge already has native Divi writing (create-content + validator + trial render), module schemas and skill, upload-media (SSRF-safe), proposal mode (preview before applying) and audit-content; missing: source capture (client-dependent today), global design-system writes (Pro per MVP S7), a clone/migrate workflow. Options A (skill), B (inspect-url tool), C (deterministic HTML→Divi converter, not recommended). Legal: copying third-party text/images/design is copyright-sensitive → S2. Decisions S2–S5 verbatim.
- L2 (2026-12-04) — Spike pages from the user: 1 https://www.podiumbarber.cl/ ; 2 https://www.ldfservicios.cl/ ; 3 https://mckalf.cl/ . Assumption (stated to the user): 1 is the user's own → full migration; 2 and 3 are third-party → reference mode (structure only, rewritten text, no copied images/logos) unless the user says otherwise.
- L3 (2026-12-04) — T1 spike done (worker, real local MCP endpoint in proposal mode, Chrome on host for rendered DOM + screenshots; 14a1e7c): all 3 pages rebuilt with existing tools only — podiumbarber.cl (Next.js SSR, own, full) 10/10 sections, 83 modules, 0 refusals, 0 audit findings; ldfservicios.cl (WordPress+Elementor, reference) 5/5, 23 modules, 1 warning; mckalf.cl (static HTML, not JS-rendered) 8/8, 60 modules, 2 heading-skip warnings. Palette/fonts close; lost: background video → poster, carousel → static grid. Outline is 4–5× smaller than the tree, so B (inspect-url) would save ~25–60% of tokens, not 90% → recommendation: ship A (skill topic, Pro), no B yet. Findings beyond the clone feature: (F1) the validator and trial render accept invalid gradient CSS (`url(…),!important`) that hides a background — pre-existing bug → MVP backlog B18; (F2) skill gaps: section backgrounds (image/gradient/video), Google Fonts by name, Blurb default arrow icon unless useIcon off; (F3) corrections after an approved create must use update-content (same lesson as audit D1). Draft clone workflow in docs/spike-site-clone.md Appendix A (not in plugin/skill). Throwaway local content deleted; /tmp/spk removed by the parent.
- L4 (2026-12-04) — User verbatim: "Plugin add-on aparte (Recomendado)" — Pro is a separate add-on (nexoforge-pro) on top of the free plugin; the developer license activates it. "Arreglar B18 + completar la guía (Recomendado)" → T3 next (free, benefits everyone).
