# Spike: clone / migrate a live page into Divi 5 modules (T1, S2–S4)

Branch `feat/site-clone`, 2026-12-04. Spec: `odd/tasks/nexoforge-site-clone.md` (T1; S2 allowed uses, S3 spike A then decide B, S4 one page at a time, header/footer/menus out).
No production code was changed. Throwaway scripts live in `docs/spike-site-clone/` (they hard-code `/tmp/spk/...` paths and read the local connector key from `/tmp/spk/key.txt`; nothing secret is in the repo).

## Question

Can an AI client, using only the existing NexoForge MCP tools (`get-skill`, `list-modules`, `get-module-schema`, `get-design-system`, `upload-media`, `create-content` in proposal mode, `get-proposal`/preview, `audit-content`) plus its own ability to read a URL, rebuild a live page as native Divi 5 modules with acceptable fidelity — and is a plugin capture tool (`inspect-url`, option B) needed?

**Short answer:** yes to the first, with the right workflow text (option A). B is **not needed to make it work**; it is a cost/robustness optimisation and should be decided after A ships (recommendation at the end).

## Method

* Local stack (Docker, WP 7.1.5, Divi 5.19.1, plugin 0.1.0). Write mode set to **proposals**; a connector key generated for the run; every call went through the real **HTTP MCP endpoint** (`/wp-json/nexoforge/mcp`, Bearer key, `initialize` + `tools/call`) with `docs/spike-site-clone/mcp.py`, so validator, trial render, proposal storage and audit ran as for a real client.
* Capture: `curl` (UA `Mozilla/5.0`) for the raw HTML; **headless Chrome 158 was available** (macOS app) and was driven over CDP (`shot.mjs`: full-page screenshot with scroll-to-trigger, rendered DOM; `probe.mjs`: computed styles). No install needed.
* Outline: `outline.py` (stdlib HTML parser, no browser) reduces raw HTML to sections → headings/text/links/images; `css_tokens.py` adds colours/fonts from the linked stylesheets. This is a stand-in for what B would return.
* Build: I acted as the AI client. I read the skill through `get-skill` (all 7 topics), `get-site-info`, `get-design-system`, `list-modules`, `get-module-schema` (section, blurb). The trees were produced by small Python helpers (`lib.py`, `build_p*.py`) that only wrap the node shapes copied from `modules`/`tree-format`/`patterns`; a real client types the JSON, so tree **bytes/4** is used as its output-token estimate.
* Check: `preview.sh` fetches the proposal preview HTML (new page: confirmation POST then the single-use preview URL). For screenshots the proposals were **approved to drafts** as admin (`Review::approve`, a human step) and the drafts were captured logged-in. `audit-content` ran on the proposal and again on the page.
* Honest limits: I am one client, with a browser and a screenshot reader that most MCP clients do not have; the "visual comparison" is by eye on downsized screenshots; LLM generation time is estimated, not measured.

## Per-page results

| | 1. podiumbarber.cl (own, FULL) | 2. ldfservicios.cl (REFERENCE) | 3. mckalf.cl (REFERENCE) |
|---|---|---|---|
| Builder fingerprint | Next.js (`/_next/`, Tailwind, `next/font`); not WP | WordPress + **Elementor** (76 `elementor-element`), Font Awesome, Cloudflare email obfuscation | Hand-written static HTML + 4 own JS files (`cookies.js`, `translations.js`, `main.js`, `jspdf`) |
| Raw HTML (curl) | 79 654 B, HTTP 200 | 94 043 B | 40 162 B |
| Server-rendered? | **Yes**, full content in HTML (SSR). Rendered DOM 79 791 B | **Yes**. Rendered 95 072 B; JS only decodes `[email protected]` | **Yes — it is not JS-rendered.** Rendered DOM 48 060 B: JS adds a cookie/privacy modal, the year in the footer, EN/ES strings (`translations.js`) and the dark/light theme (`data-theme`) |
| Outline (b) | 11 553 B ≈ 2.9k tok (6.9× smaller than raw ≈ 20k tok) | 3 763 B ≈ 0.9k tok (25× smaller than ≈ 23.5k tok) | 10 232 B ≈ 2.6k tok (3.9× smaller than ≈ 10k tok) |
| Style info | fonts (Oswald/Source Sans 3), gold `#e3c21f`, text `#f3eee6` found via CSS vars + computed styles; page bg is on `html`/layout, not `body` | colours/fonts only from 1.2 MB of Elementor CSS (`#e06f25` orange found via screenshot/computed style, not the CSS tally); **section background images are CSS-only → absent from the outline** | `--bg-primary/--accent-red` vars give the palette directly |
| Source sections (excl. header/footer) | 10 | 5 (+ top bar) | 8 |
| Tree sent | 10 sections, 83 modules, 54.7 KB ≈ 13.7k tok | 5 sections, 23 modules, 18.0 KB ≈ 4.5k tok (+17.9 KB update ≈ 4.5k) | 8 sections, 60 modules, 44.5 KB ≈ 11.1k tok (+44.4 KB update ≈ 11k) |
| Images | 17 imported with `upload-media` (16 used, ids deleted afterwards); video bg not importable → poster image | none (reference mode); neutral "Espacio para imagen" panels | none; same |
| Validator refusals / retries | 0 / 0 (accepted first time) | 0 / 1 update (fixes after preview) | 0 / 1 update |
| Silent defects found only by preview | gradient shape (see below) | blurb default arrow icon | same + invisible white-on-white button (my bug) |
| Audit (`audit-content`) | 0 findings (proposal) | proposal: 1 warning ("Leer más" link text); page after fix: same warning + SEO-description notice | proposal: 2 warnings (heading skips h1→h3, h2→h4); after fix: 0 warnings, 1 notice (no meta description) |
| Fidelity — sections reproduced | 10/10 | 5/5 | 8/8 |
| Fidelity — copy | 100 % copied (full migration) | placeholder copy, same purpose/length | placeholder copy, same purpose/length |
| Fidelity — layout | very close: split hero, 2-col history, price list as 2-col rows, team 3-col, reviews 3×2, club 2-col, branches 2-col; page height 10 528 px vs 10 803 px | close: hero, 3 cards, 2 split sections, CTA band; height 2 946 vs 3 842 px (no photos) | close: hero, stats, mission/vision, 3 cards, 5 steps, fleet, CTA, form; height 5 264 vs 6 872 px (no photos, no cookie modal) |
| Fidelity — colours / fonts | ≈ exact (dark/gold, Oswald + Source Sans via Google Fonts auto-enqueued) | exact palette (orange/dark/light), Lato/Work Sans/Montserrat | exact palette (dark/red), Montserrat/Inter |
| Fidelity — imagery | all photos present; hero video → still poster; gallery carousel → static grid (uncropped, uneven heights) | none by design (gradients/panels) | none by design |
| Tool time | uploads 17 × ~0.8 s; create/audit < 0.1 s each | < 0.1 s per call | < 0.1 s per call |

Totals over the 47 MCP calls: 0 `isError`; request bytes 186 KB for 8 `create-content` + 108 KB for 3 `update-content`; `get-skill` 7 calls ≈ 64 KB of skill text (≈ 16k tok, once per conversation); `list-modules` 22 KB (≈ 5.5k tok, optional because `modules` covers the common ones).
Approximate tokens per page for the client (input outline + output tree, skill excluded): p1 ≈ 2.9k + 13.7k; p2 ≈ 0.9k + 4.5k (+4.5k rework); p3 ≈ 2.6k + 11.1k (+11k rework). **Output (the tree) dominates by 4–5× the outline.** LLM generation time at 50–80 tok/s would be ≈ 3–5 min (p1), ≈ 1–2 min (p2), ≈ 3–4 min (p3) per full build; tool time is negligible.

### Section-by-section differences (p1, own site; original vs clone)

* **Hero:** original = looping background video + 244 px gold gradient "PODIUM" at the bottom-left, rating chip. Clone = poster still + dark gradient overlay, 160 px solid gold h1 (no gradient text), buttons stacked left. Rating line present as text.
* **Marquee strip:** animated ticker → a static centred gold line.
* **Nosotros:** photo with "2020" badge + 4 value tiles → photo + paragraph + 4 value lines (no tiles/badge).
* **Local gallery:** horizontal carousel with video-on-hover cards and numbered captions → static 4+4+2 image grid, captions only in `alt`; images not cropped to a fixed ratio.
* **Precios:** list rows with hairlines, price per row as a link to booking, side card "Reserva online en un minuto" with numbered pills and a gradient button → 5 category headings + two text columns (names, prices) with no per-row link or hairline; the side card became a plain block below. **Prices/texts exact.**
* **Equipo, Reseñas:** team cards ≈ ok (blurb with image); reviews = Divi's default **white testimonial cards** on a dark page (original: dark glass cards with avatar initials, 9 of them; 6 kept).
* **Club:** original stamp-card graphic → heading "Corte gratis" only.
* **Sucursales:** original table of hours per weekday → one line "Lunes a sábado 10:00–20:00 · Domingo cerrado" (information preserved, structure compressed); buttons ok.
* **Cierre:** photo background + overlay + 2 buttons → same.
* **Not reproduced by design:** header/menu, footer, floating "Desliza", scroll-reveal animations.

Reference-mode pages: see the p2/p3 columns above. p2 original photos became neutral grey panels; the orange label cards lost their photo half. p3: stats centred in the original, left-aligned in the clone; the 6 value chips became one text line; the corporate-ID list and the cookie modal were dropped; the form kept the 4 key fields (Divi adds a maths captcha, its title is dark-on-dark and unstyled).

## What failed or surprised, and why

1. **Background image/gradient shapes are not in the skill.** `get-module-schema` for `divi/section` only lists option *groups* (`module.decoration.background`), not their sub-fields. The shape had to be guessed from Divi 5's own code. Findings: `background.desktop.value.image = {url,size,position,repeat}` works; `gradient = {enabled:"on",type:"linear",direction:"180deg",stops:[{position:"0",color:"…"},{position:"100",color:"…"}]}` works **only with numeric-string positions** (`"0%"` gave an empty gradient and the CSS became `background-image:url(…),!important` — **invalid CSS that makes the image disappear, accepted by the validator and the trial render**); with `overlaysImage:"on"` the gradient is stacked **above** the image (default is below). Video backgrounds are not documented, and `upload-media` accepts images only.
2. **Blurb:** without `imageIcon.innerContent.useIcon:"off"` Divi shows its default arrow icon; body colour on dark backgrounds needs `content.decoration.bodyFont.body.font.desktop.value.color` (not in `modules`; found by naming convention, worked).
3. **Fonts work by raw name** (`family:"Oswald"`): Divi enqueues Google Fonts (`fonts.googleapis.com/css2?family=Oswald…`). Not documented — the skill only describes global-font tokens. This leaks a request to Google on the clone (privacy/GDPR note for the owner).
4. **Gallery/carousel, price lists, tabs of cards, ticker, video, glass cards, icon sets, stat counters:** no precise equivalent among the documented modules (`divi/gallery`, `divi/slider`, `divi/counters`, `divi/icon-list` exist in `list-modules` but have no verified paths in the skill). I used text/columns instead. Divi's own modules were *available* (115), the skill just does not teach them: a documentation gap, not a plugin gap.
5. **Testimonial default card** is white; restyling it needs more attribute paths that the skill does not list.
6. **Duplicate-create hazard:** I sent a corrected `create-content` after the first one was already approved → two pages. The workflow's rule (send corrections as `update-content` on the created page, or reject first) is right but easy to break; the clone workflow must say it.
7. **Audit is content-only**, as designed: it caught heading-order and link-text issues in my output (and I fixed the heading ones) but says nothing about fidelity, a missing image, or the invalid background above.
8. **Screenshots of the original are unreliable for tall hero/scroll-reveal pages** (a 7000 px viewport turned the 100vh hero into a 7000 px block; reveal animations left empty gaps in p1). A normal viewport + scrolling + `captureBeyondViewport` was needed.
9. **mckalf.cl is not JS-built**, contrary to the assumption (L2): the raw HTML already holds all content. The only content difference is the cookie modal and i18n strings. No page of the three needed JS rendering for *content*; ldf's email is obfuscated by Cloudflare (`[email protected]`) and only the rendered DOM shows the address.

## What the clone/migrate skill workflow must tell the AI

Draft text is in Appendix A (not added to `plugin/skill`). Essentials: ask/confirm ownership mode first; capture with the client's own tools (raw HTML when it can read it, screenshot when it can, otherwise say fidelity will be lower); reduce to an outline before building; one page at a time, no header/footer/menu; never import or hotlink third-party images in reference mode; rewrite text; map to documented modules; background/gradient/font recipes; always preview + audit; fix via `update-content`; report what could not be reproduced.

## Is option B (`inspect-url`) needed?

**Not for feasibility** — A alone reached 10/10, 5/5, 8/8 sections with accurate palette and fonts. The real fidelity gaps came from missing *recipes* (backgrounds, blurb icon, fonts, gallery) and from things B cannot fix (video, animations, carousels).

**What B would buy** (measured):

| Benefit | Evidence |
|---|---|
| Input tokens | Raw HTML 10–24k tok vs outline 0.9–2.9k tok (4–25×). But the **output tree** is 4.5–13.7k tok per page, so B cuts roughly 25–60 % of the total per page, not 90 %. |
| Works for clients that cannot fetch raw HTML | Typical "fetch URL" tools return a summary/markdown without URLs, `alt`, inline colours or section boundaries; the outline carries exactly those. Not measurable here (my client had a browser). |
| Deterministic image/URL list | The outline lists every `img` with `alt` and `src` ready for `upload-media` (p1: 17). |
| Style tokens | Needs CSS parsing: raw outline alone missed all colours of ldf (Elementor CSS 1.2 MB) and its CSS-only background images. |
| Anti-gap for Cloudflare email obfuscation / JS-added content | Only a rendering fetcher would help; a plain server-side fetch would not. |

**What B would not fix:** layout "as seen" (needs a screenshot, which a server tool cannot give without a headless browser on every WordPress host), video, animations, copyright decisions, JS-rendered SPAs (none of the 3 tested).

**If built, `inspect-url` should return** (read-only, one URL, no JS execution): `{final_url, status, bytes, fingerprint: {builder, generator, theme/plugins hints}, rendered: false, title, lang, sections: [{tag, id, role, background: {color?, image_url?, gradient?}, blocks: [{type: heading|text|button|image|list|form|video|iframe, level?, text, href?, src?, alt?}]}], images: [{src, alt, width?, height?, in_section}], fonts: [...], colors: [{hex, uses, role_guess}], css_vars: {...}, truncated, warnings: ["js-rendered?", "obfuscated email", "robots/noindex"]}` capped at about 15 KB, with `include_text:false` for reference mode (structure + styles only, **no copy**, which also takes the legal weight off the tool). Image bytes are fetched only by `upload-media`.

**Security/legal if B is built:** SSRF (reuse the `upload-media` guard: scheme http/https, no private/loopback/link-local/metadata ranges after DNS resolution and again after each redirect, port allow-list, 2–3 MB body cap, 10 s timeout, no cookies/credentials, fixed UA, redirect limit 3); it is an outbound fetch triggered by an AI — capability `manage_options`-level or a separate AI-access toggle; rate limit; honour `X-Robots`/robots.txt? (policy decision); never return full third-party text in reference mode.

## Risks

* **Copyright (S2):** the reference-mode rule must be enforced by workflow text, but the plugin cannot verify ownership. A Pro "migrate own site" mode could require an explicit confirmation field recorded on the proposal (`reason`). Images: never import in reference mode (the skill must say so; `upload-media` cannot tell). The spike followed this: no third-party image was downloaded for pages 2–3, none is stored in the repo, and screenshots of the original pages 2–3 were kept out of the repo.
* **Invalid CSS passes validation** (item 1): a wrong gradient shape silently removes the background image. Worth a validator/trial-render check (CSS sanity of `background-image`) independent of clone.
* **Output size:** 44–55 KB trees per page (node limit 2000, content limit 2 MB are far away) but 11–14k output tokens per page is the real cost and latency; long pages will hit client output limits → build section by section? (`create-content` takes only a whole tree; `update-content` replaces everything.) A section-append operation or a terser tree notation would help more than B.
* **JS-heavy sites** (not covered by the 3 pages): need a rendered DOM; only the client's browser can provide it.
* **Hotlinking/privacy:** Google Fonts requests from clones; external booking links preserved on migration (own site: correct, third-party: review).
* **Divi theme chrome:** drafts render with the site's header/footer (S4 puts those out of scope; the user should know the clone inherits the host site's).

## Recommendation

1. **Ship A as the Pro "clone/migrate" skill topic** (Appendix A) plus a few skill additions that are *independent of B* and gave the biggest wins: section background image/gradient recipe with the pitfalls above, blurb icon off + body colour, raw-name fonts, and verified paths for `divi/gallery`, `divi/slider`, `divi/counters`, `divi/icon-list`, `divi/testimonial` styling.
2. **Do not build B now.** Re-evaluate after A has been used on real clients: build it only if (a) target clients (e.g. ChatGPT/Claude web connectors) turn out unable to read raw HTML or screenshots, or (b) token cost per page is a complaint. Start with the narrow outline+tokens version above (no JS, text optional), reusing the `upload-media` SSRF guard.
3. **Cheaper wins than B:** validator check for CSS-invalid background values; consider a section-level write (append/replace section) to cut output tokens; keep one page per run (S4).
4. T2 (Pro gating) can proceed in parallel; nothing here depends on it.

## Cleanup performed (local stack)

Created and deleted: attachments 1356–1373 (18, files removed), proposals 1374, 1376, 1378, 1380, 1384, 1385, 1388, 1389, 1390, 1391, 1392 (1388/1389/1391 rejected, the rest approved or probes), approved pages 1382, 1386, 1387 (drafts), their snapshots 1393, 1395 and revisions 1394, 1396, auto-draft 1383 (preview clone). Option `nexoforge_proposal_mail_queue` and the scheduled `nexoforge_send_proposal_mail` event removed. Settings restored: `nexoforge_ai_write_mode` = `direct`; the connector key (none existed before) revoked. Remaining pre-existing: page 4 "Spike D5", `_et_pb_speculation` 183. `/tmp/spk` (raw captures, third-party HTML, screenshots of originals, key file) was left outside the repo.

## Files

`docs/spike-site-clone.md` (this), and in `docs/spike-site-clone/`: `mcp.py` (MCP client), `lib.py` + `build_p1.py`/`build_p2.py`/`build_p3.py` (tree builders), `upload_p1.py`, `outline.py`, `css_tokens.py`, `shot.mjs`, `probe.mjs`, `preview.sh`, `outline-p1-podium.txt` + `css-tokens-p1-podium.txt` (sample of what B would return for the own site), and four small JPEGs (own page original and the three clones, ≤ 272 KB each; no third-party page screenshots).

---

## Appendix A — Draft skill topic `clone` (NOT in `plugin/skill`)

> # Clone or migrate a page
>
> > Rebuild a page you can see on the web as native Divi modules, as a proposal the person reviews.
>
> ## 0. Ask first (one question)
> "Is this your own site (or a client's you manage), or a site you only want to take as inspiration?"
> - **Own / client site → full migration:** copy texts, links and images.
> - **Someone else's site → reference mode:** copy **structure, layout and style only**. Rewrite every text with neutral placeholder copy of the same length and purpose; do **not** import, hotlink or describe-to-regenerate their images or logos (leave an empty image slot or use an image already in this site's media library); keep no phone numbers, emails, names or prices. If you are unsure, use reference mode.
>
> One page per run. Do not clone menus, headers or footers (the theme provides them).
>
> ## 1. Capture (with your own tools; NexoForge does not fetch the page)
> 1. Fetch the page HTML (or its readable text with links). Note the builder (Elementor, Divi, Wix, Next/React…), the language, and whether the content is in the HTML or built by JavaScript (an almost empty `<body>` means it needs a browser; say so and ask the person for a screenshot or their own rendered text).
> 2. If you can take screenshots, take a full-page one (scroll first so lazy content loads, normal desktop width). It tells you the layout, which the HTML does not.
> 3. Write a **short outline before building** (keep it under ~3 000 tokens): for every section — role (hero, cards, split, gallery, prices, reviews, form, CTA…), background (colour, image, gradient), columns, and per element: heading level and text, paragraph text, button label + URL, image `src` + `alt`. Note the palette (3–5 hex values), heading/body fonts and sizes.
>
> ## 2. Map to NexoForge
> 1. `get-design-system`: if a global colour/font is close to the source, use its token; otherwise hard-code the hex (see `design-system`).
> 2. Use only modules in `modules` / `list-modules`. Rough map: hero → section with background image + gradient + heading h1 + text + button; cards → row of 3 columns with `divi/blurb` (set `imageIcon.useIcon:"off"` or an image); split → row of 2 columns (image | text); lists/prices → columns of `divi/text` with `<p>`/`<ul>`; reviews → `divi/testimonial`; FAQ → accordion; form → contact form; gallery → rows of `divi/image` (or `divi/gallery`).
> 3. Section background: `module.decoration.background.desktop.value.image = {url,size:"cover",position:"center",repeat:"no-repeat"}`. A dark overlay over an image: `gradient = {enabled:"on",type:"linear",direction:"180deg",overlaysImage:"on",stops:[{position:"0",color:"rgba(0,0,0,0.6)"},{position:"100",color:"rgba(0,0,0,0.8)"}]}` — stop `position` is a **string without `%`**; a wrong shape silently breaks the background, so check it in the preview.
> 4. Fonts: set `family` to the font name (`"Oswald"`); Divi loads it from Google Fonts — tell the person.
> 5. Things you cannot reproduce (video backgrounds, carousels, animations, tickers, custom icons, hover effects): use the closest static equivalent and list them at the end.
> 6. Images (**own site only**): `upload-media` each `src` once, use the returned `url`, keep the `alt`. A video cannot be uploaded: use its poster image and say so. Reference mode: no images from the source, ever.
>
> ## 3. Build and verify
> 1. One `create-content` (draft). In proposal mode give the person the `review_url`/`preview_url`.
> 2. Look at the preview (screenshot if you can) next to the source: compare section by section — order, columns, colours, fonts, spacing, missing images, invalid-looking backgrounds, buttons readable on their background (no white-on-white).
> 3. `audit-content` `{proposal}` and fix heading order, image `alt`, link text.
> 4. Corrections go as `update-content` on the created page (**never a second create**); on a pending create proposal, ask the person to reject it first.
> 5. Finish with: sections reproduced / total, what is approximated or missing (and why), and — for reference mode — a reminder that all text is placeholder.

## Appendix B — Raw measurements

* Raw → rendered DOM bytes: p1 79 654 → 79 791; p2 94 043 → 95 072; p3 40 162 → 48 060.
* Outline sizes: 11 553 / 3 763 / 10 232 B; CSS fetched for tokens: 158 KB (3 sheets) / 1.21 MB (20 sheets) / 154 KB (3 sheets).
* Page heights (1440 px): originals 10 803 / 3 842 / 6 872; clones 10 528 / 2 946 / 5 264.
* MCP calls (47): `get-skill` 7, `get-site-info` 1, `get-design-system` 1, `list-modules` 2, `get-module-schema` 2, `upload-media` 18, `create-content` 8 (3 probes + 5 pages/rework), `update-content` 3, `audit-content` 5; 0 errors; total tool time 15.8 s (14.4 s uploads).
* Proposal preview of a new page = confirmation page (POST) + single-use URL, so a human/driver must click through; screenshots of the result therefore needed an approved draft.
