# Spike: previewing and diffing proposals (T1 — S5, S6)

Spec: `odd/tasks/nexoforge-proposals.md` T1. Branch `spike/proposal-preview`. No production code was written: the throwaway
experiments live in `docs/spike-proposal-preview/` (small, reproducible) and in the OS temp dir.
Local stack: WordPress 7.1.5, Divi 5.19.1, PHP 8.3, Theme Builder with two templates (default header+footer for all pages, and
a second one assigned to the target page by ID), OrbStack, http://localhost:8088. Every paths below `wp-…` is under
`/var/www/html` and `Divi/…` is `/var/www/html/wp-content/themes/Divi` in the `wordpress` container.

## 1. Recommendation (short)

1. **Preview of a proposal for an existing page → isolated render through core's `the_preview` filter** (option B3 below):
   open the page's own URL with core's `?preview=true` plus a proposal id and a nonce; a filter on `the_preview` replaces
   `post_content` (and title) of the main-query post with the stored proposal markup, for that request only.
   It wrote **nothing** anywhere (DB rows, post meta, options, Divi CSS cache files — proven by a full before/after
   fingerprint), rendered **byte-identical HTML** to WordPress's own autosave preview (same size, only 4 nonces differ), uses the
   real Theme Builder templates, and WordPress itself enforces `edit_post` before the filter runs (S2). 47 ms vs 43 ms for the
   live page.
2. **Preview of a proposal that creates a page → hidden draft** (option C, `draft` status, never `private`), created on demand
   when the approver clicks Preview, previewed with `?preview=true`, deleted afterwards and by a TTL sweep. There is no live
   page to protect and no Theme Builder "by ID" assignment to miss.
3. **Do not use WordPress autosave (A)** for proposals: it is readable through the REST `autosaves` endpoint (breaks S5.2
   "not queryable, no REST"), WordPress shows the *newest autosave of any user*, a human pressing Preview (or saving) in
   the Visual Builder collides with it, and creating one deletes the live page's Divi asset-cache meta.
4. **Do not "just swap the content" without Divi's preview mode** (B1): it poisons the live page's static CSS cache (proven:
   the unchanged live page went red).
5. **Per-module diff → hierarchical alignment** (exact subtree hashes → similarity inside gaps → move detection), not path and
   not adminLabel. 18 scenarios on real trees: it produced the minimal, correct list in every one; path matching produced
   up to 18 entries for one real change, adminLabel matching silently reported *no change* for a section reorder.
6. **Stale fingerprint = SHA-256 of `post_content` (+ of `post_title` when the proposal changes the title)**, with
   `post_modified_gmt` kept for display only. Not Divi meta (see §5).

## 2. How WordPress and Divi 5 treat a preview (the facts everything rests on)

| Fact | Where |
|---|---|
| `?preview=true` sets `is_preview`; for unpublished (protected) statuses WP sets it itself when the user can `edit_post` | `wp-includes/class-wp-query.php:1031-1034`, `:3513-3520` |
| `the_preview` filter runs **only if** `is_preview` **and** `current_user_can( edit_post )` | `wp-includes/class-wp-query.php:3539-3548` |
| Core's autosave preview is just a filter on that hook: `_set_preview()` swaps content/title/excerpt from `wp_get_post_autosave( $post->ID )` — **no user argument, so the newest autosave of ANY user** | `wp-includes/revision.php:869-889` (`:874`), `wp_get_post_autosave` `:277-301` (`$user_id = 0` → no author filter) |
| `preview_id`/`preview_nonce` are checked with `wp_verify_nonce( …, 'post_preview_'.$id )`, else `wp_die( 403 )` | `wp-includes/revision.php:897-907` |
| One autosave **per author** per post, stored as a `revision` row named `{id}-autosave-v1` | `wp-admin/includes/post.php:1985-2030` |
| Divi's *own* Visual Builder "Preview" button uses exactly this autosave mechanism, and every VB save deletes the **current user's** autosave | `Divi/includes/builder-5/server/VisualBuilder/REST/SyncToServer/SyncToServerController.php:140-143` (delete), `:147-197` (`Revision::put_post_revision(..., true)` + `preview_id`/`preview_nonce` link) |
| Divi D5 hydrates the VB from `wp_get_post_autosave( $post_id )` only when opened through a valid preview URL | `Divi/includes/builder-5/server/VisualBuilder/SettingsData/SettingsDataCallbacks.php:954-965` |
| The D4-era heartbeat compares the **current user's** autosave with `post_modified` and reports `used_autosave` | `Divi/includes/builder/core.php:1432-1448` |
| **`is_preview()` makes Divi stop touching its caches**: static CSS is forced inline, resource slug gets `-preview` ("Don't let previews cause existing saved static css files to be modified"), critical CSS and dynamic-assets generation are off, full `style-static.min.css` is linked instead | `…/FrontEnd/Assets/StaticCSS.php:328,343,378-380`; `…/FrontEnd/Assets/CriticalCSS.php:584`; `…/FrontEnd/Assets/DynamicAssetsUtils.php:175`; `…/DynamicAssets/DynamicAssetsEnqueue.php:733,904` |
| Where Divi 5 keeps per-post CSS: files `wp-content/et-cache/{post_id}/et-core-unified-[tb-<headerId>-tb-<bodyId>-tb-<footerId>-]{post_id}.min.css` (+ `-deferred-`, + `et-divi-dynamic-…-critical.css`) and three post-meta rows `_divi_dynamic_assets_cached_modules`, `_divi_dynamic_assets_canvases_used`, `_divi_dynamic_assets_cached_feature_used`. The file name embeds the Theme Builder layout ids | `…/StaticCSS.php:362-376`; `Divi/includes/builder/frontend-builder/theme-builder/theme-builder.php:1733-1766`; `Divi/core/components/PageResource.php:1618-1630` |
| Divi invalidates lazily: `save_post` → `save_post_cb()` → `remove_static_resources()` writes `.stale` markers next to the files and deletes those meta rows | `PageResource.php:1327-1384`, `:1468-1582`, `_mark_files_stale` `:1822-1860` |
| `delete_post_meta( $revision_id, … )` is redirected to the **parent** post | `wp-includes/post.php:2718-2724` |

Divi module CSS of a page ends up inline in the HTML (`<style id="et-core-unified-1147-cached-inline-styles-2">`, e.g.
`.et-l--post>.et_builder_inner_content .et_pb_section.et_pb_section_1{background-color:#eeeeee!important}`), taken from the
cache file when present, so *which file Divi believes is current* decides what a swapped-content request shows (§3-B1).

## 3. The three options, measured

Test page `SPK Target` (id 1147, published, Divi 5 tree made through `Abilities::create_content`): section 1 = heading text
`SPKMARK Hero title` + paragraph, section 2 (bg `#eeeeee`) = text + button `Comprar`. Proposal: heading text → `SPKPROP Nuevo titulo`,
section 2 bg → `#ff0000`, new button `SPKADDED Contactar`. Users: `admin`, `spk-editor` (role editor, has `edit_post`),
`spk-author` (role author, **no** `edit_post` on this page), anonymous.

Isolation method: before/after fingerprint of the live post (`harness/livefp.sh`): MD5 of
content+title+status, `post_modified_gmt`, MD5 of every post-meta row, MD5 of every file under `et-cache/1147`, plus MD5 of the
normalized live HTML (nonces, `?ver=`, `wp_block_styles_on_demand_placeholder:*` stripped). For the winner I also compared the
whole site (posts by type/status, postmeta count, options name+MD5, usermeta, terms, all `et-cache` files).

### A. WordPress autosave preview (`wp_create_post_autosave`)

```
$ wp eval-file a_autosave.php spk-editor 1147
autosave id: 1154
autosave row: {"id":1154,"author":"25","name":"1147-autosave-v1","status":"inherit","type":"revision","parent":1147}
```
* **Divi renders it** (`SPKPROP 1, SPKADDED 1, ff0000 1, SPKMARK 0`), with Theme Builder header/footer, 234 217 B.
  Divi switches to preview mode: style ids `et-builder-module-design-tb-1156-preview-1147-cached-inline-styles`.
* **Whose autosave:** the newest of any user. After `spk-editor` created one, `admin` created another with unrelated
  content (`SPKOTHER`, simulating a human pressing Preview/saving):
  `editor previewing sees SPKOTHER: 1, SPKPROP: 0` and the same for admin. A human in the VB (preview button, `put_post_revision`)
  overwrites what the approver sees, and any VB save by the *same* user deletes it (`SyncToServerController.php:140-143`).
* **Privacy (S5.2):** the content is returned by `GET /wp-json/wp/v2/pages/1147/autosaves?context=edit` to any user with
  `edit_post` (`[(1176, 1, '<!-- wp:divi/placeholder -->\n<!-- wp:divi/section {"module":')]`).
* **Isolation:** live HTML identical (normalized MD5 `cc395fb5…` before/after), live CSS cache files identical, live row identical — **but
  the autosave insert fires `save_post` for the revision, and Divi's `save_post_cb` deletes the live post's 3 `_divi_dynamic_assets_*`
  meta rows** (stack: `wp_create_post_autosave → wp_update_post → wp_insert_post → save_post_cb → remove_static_resources →
  clear_post_meta_caches → delete_post_meta`, redirected to the parent by `post.php:2718`). They are rebuilt on the next live
  render (identical hashes afterwards), so harmless but not "untouched". Adds one `revision` row.
* **Permissions:** editor ✓, admin ✓, author without `edit_post` → shows **live** content (core only calls the filter for
  editors), anonymous → `403 "Sorry, you are not allowed to preview drafts."`.
* **Cost:** create 6–12 ms, delete 2–3 ms (in-process). Complexity: lowest (core API), but one autosave per author per post
  (two proposals for one page by the AI user overwrite each other), and TTL cleanup is needed.
* Classic editor shows "There is an autosave of this post that is more recent" (`wp-admin/edit-form-advanced.php:233-247`) to
  humans editing the page.

### B. Isolated render (proposal markup swapped in, nothing saved)

`docs/spike-proposal-preview/spk-iso.php` (throwaway mu-plugin, installed in the container and removed afterwards). Markup is read
from an option. Three variants:

**B1 — swap content only** (`the_posts` filter, `is_preview` stays false): **fails.**
* Live cache files present → the response reuses the *live* CSS file → `ff0000 0` (the preview misses the new colour: wrong
  fidelity), and it rewrote the 3 `_divi_dynamic_assets_*` meta rows with values computed from the proposal.
* Live cache absent (as right after any real save) → Divi **writes the proposal's CSS into the live page's cache file**:
  ```
  et-core-unified-tb-1150-tb-1151-1147.min.css : ff0000 count 1      <- written by the swap request
  anonymous GET /spk-target/  -> live SPKMARK 1, SPKPROP 0, ff0000 1
  live: et_pb_section_1{background-color:#ff0000!important}          (before: #eeeeee)
  ```
  The live page kept its old content but showed the proposal's background. Cache poisoning, reproduced; had to be cleaned.

**B2 — swap + force `$query->is_preview = true`**: isolated (T3a/T3b below) but needs a hack on a core object.

**B3 — core `the_preview` filter, URL carries core's `?preview=true`** (recommended):
```php
add_filter( 'the_preview', function ( $post ) {            // WP already checked is_preview AND edit_post
    // verify nonce bound to (proposal id, user); load proposal markup from the private CPT;
    $post = clone $post; $post->post_content = $markup; return $post;
} );
```
Results (`GET /spk-target/?preview=true&spk_iso=<nonce>&spk_mode=the_preview`):
* **Fidelity vs the same content applied for real** (`Abilities::update_content` on the same page, then fetched as the same
  user; normalized):
  * `<article>` HTML identical; TB header/footer identical (incl. the page-specific template: `SPKTBSPECIFIC 1`).
  * All Divi style blocks identical except two **by design**: real inlines `divi-style-inline-inline-css` (29 528 B) and
    `divi-dynamic-critical-inline-css` (25 261 B), the preview links the full `style-static.min.css` (849 769 B) and prints
    the `:root{--gcid-…}` block separately (153 B). Module design CSS (`…-preview-1147-cached-inline-styles`, 562 B incl.
    `#ff0000`, and the 1 672 B customizer block) is **byte-identical**. A proposal with modules the live CSS does not know
    (rich page: blurb, accordion, testimonial) rendered with correct rules and 243 671 B.
  * B3 vs A: same size (234 217 B); `diff` after normalization = 4 nonces (`et_frontend_nonce`, `et_ab_log_nonce`).
* **Isolation: zero writes.** Live row/meta/cache fingerprint equal after requests by editor+author+anonymous+admin; with the
  live cache **absent** the request wrote no file and no meta (`unchanged: nothing written for live post`); whole-site
  fingerprint before/after two preview requests differs **only** in the `usermeta` MD5 (my test session tokens). Draft target
  (`page_id=1166` draft): editor ✓ proposal, author/anonymous 404 (WP).
* **Permissions:** editor ✓, admin ✓; author without `edit_post` and anonymous get the *live* page (it is public anyway); for
  an unpublished target they get 404. No leak path: the filter is never called without `edit_post`.
* **Cost:** 47 ms vs 43 ms live (5 runs; Divi's inline styles are regenerated every request, nothing cached). No cleanup at all.
* **Complexity:** ~30 lines + nonce + a private-CPT lookup; relies on a documented core filter (since WP 2.7), not on private
  Divi API. Works for draft/pending/private/future targets because WP sets `is_preview` itself.
* Collision-free: addressed by proposal id, so any number of proposals per page and no interaction with VB sessions.
* Untested: a Theme Builder **body** layout with a Post Content module (I only used header/footer layouts); caching plugins
  that serve full-page caches to logged-in users (rare; previews are logged-in requests with `preview=true`).

### C. Hidden draft clone

`c_clone.php`: `wp_insert_post` (same `post_type`, parent, menu_order) + copy of all `_et_pb_*` and `_wp_page_template` meta.
* **Draft** (`?page_id=ID&preview=true`): editor ✓ 230 976 B, admin ✓, author/anonymous 404; **no** `et-cache/{id}` directory,
  1 `posts` row, **0 revisions**, empty slug (`post_name ""`), not found by anonymous search, absent from
  `wp-sitemap-posts-page-1.xml`; live fingerprint unchanged; create(+meta) 8–11 ms, `wp_delete_post(…, true)` 7–8 ms, left no meta.
* **Private** (viewable without `preview=true`): consumes the slug `spk-target-proposal-preview`, found by search for logged-in
  users, viewed normally it writes `et-cache/1159/*` (4 files) + 3 meta rows, and **`wp_delete_post` leaves the 4 CSS files
  behind** (orphan directory) → needs explicit cache cleanup. Do not use `private`.
* **Fidelity gaps:** Theme Builder assignments *by ID* are missed: the clone showed the default template's header
  (`SPKTBHEADER 1, SPKTBSPECIFIC 0`) while the real page shows `SPKTBSPECIFIC` (`singular:post_type:page:id:1147`); footer
  differs for the same reason; `<article>` differs by the `status-draft` class. Any plugin/Divi condition keyed on the post id,
  slug, parent or its meta/terms is also missed.
* Side effects: `save_post` hooks of every plugin fire for the clone (SEO plugins, caches, webhooks, search indexers) — for
  the 8–11 ms it exists.

### Comparison

| | A autosave | B3 `the_preview` | C draft clone |
|---|---|---|---|
| Divi renders proposal (module CSS exact) | ✓ | ✓ (identical to A) | ✓ (differs only in TB-by-ID) |
| Theme Builder / template fidelity | ✓ | ✓ | ✗ for ID-based conditions |
| Live page row/CSS files/HTML untouched | ✓ | ✓ | ✓ |
| Other writes to live post | deletes 3 Divi cache meta, +1 revision | none | none |
| Whole-site writes | revision row | none | 1 post (+meta), plugin `save_post` hooks |
| Readable via REST (S5.2) | **yes** (`autosaves?context=edit`) | no | draft: yes for `edit_post` users (it is a post) |
| Collides with humans / other proposals | **yes** (newest of any user; 1 per author) | no | no |
| Anonymous | 403 | live page | 404 |
| User with `edit_post` / without | sees / sees live | sees / sees live | sees / 404 |
| Cleanup | delete revision + TTL | none | delete post + TTL (draft: nothing else) |
| Works for "create new page" | ✗ (no parent) | ✗ (no target) | ✓ |

What a real save does that a preview skips: core revision, `save_post_cb` → `.stale` markers / regeneration of
`et-core-unified-*.min.css`, critical CSS and `et-divi-dynamic-*-critical.css`, rebuild of the 3 `_divi_dynamic_assets_*`
meta rows, and our own `_et_pb_use_builder` / `_et_pb_use_divi_5` / `_et_pb_show_page_creation` writes
(`Abilities::mark_as_divi5`). Applying the proposal for real created: 1 revision, 1 snapshot, a stale unified CSS file that
Divi regenerated on the next view (MD5 changed). So preview validates *content and look*, not the CSS-cache regeneration path;
that path is Divi's and unchanged by us (same `wp_update_post` as `update-content` today).

Preview cannot catch what the trial render catches (exceptions); S5.5 keeps the trial render at approval.

## 4. Per-module diff

Prototype: `docs/spike-proposal-preview/tree-diff.php` (pure PHP, ~400 lines) + `diff-run.php`/`diff-edge.php` scenarios,
fixtures = real `TreeSerializer::to_tree()` output: the 2-section test page, and a 5-section/35-node page created through
`create_content` from the five patterns in `plugin/skill/patterns.md` (hero, features, testimonial, CTA, FAQ; blurb, accordion…).
Run: `php docs/spike-proposal-preview/diff-run.php base|rich` (inside the cli container or any PHP ≥ 8.1).

Strategies compared on the same pair of trees:
* **path** — index at each level. Fails on any insertion/removal/reorder: everything after it "changes".
* **label** — match by `module.meta.adminLabel` (AI-written trees carry it on sections only, via the skill patterns), else by
  index. Good for sections, blind below them, and **silently hides a reorder** (R4: 0 entries).
* **hybrid (recommended)** — per sibling list: (1) LCS over subtree hashes, so identical subtrees are never reported; (2) inside
  each gap between anchors, pair same-name nodes by soft similarity (own attrs: equal leaves + `similar_text` on strings;
  children: best-match average; adminLabel equality = strong hint; a 1:1 same-module gap is an edit in place); (3) leftovers
  removed in one place and added in another with an identical subtree (or a ≥ 0.8-similar text leaf) become **Movido**.

Entries reported (fewer = more readable; expected value is the true number of human edits):

| Scenario | true | hybrid | path | label |
|---|---|---|---|---|
| A text changed | 1 | 1 | 1 | 1 |
| B module added | 1 | 1 | 1 | 1 |
| C module removed | 1 | 1 | 1 | 1 |
| D bg colour + padding | 2 | 2 | 2 | 2 |
| E button moved between sections | 1 | 1 | 3 | 3 |
| F moved **and** edited | 1 | 1 | 3 | 3 |
| G new section inserted first | 1 | 1 | **9** | **9** |
| H sections swapped | 1 | 1 | 6 | 6 |
| R1 hero heading rewritten (35-node page) | 1 | 1 | 1 | 1 |
| R2 «Testimonial» section removed | 1 | 1 | **12** | **12** |
| R3 section inserted mid-page | 1 | 1 | **16** | 1 |
| R4 FAQ section moved up | 1 | 1 | **18** | **0 (hidden)** |
| R5 hero bg colour (global colour → hex) | 1 | 1 | 1 | 1 |
| R6 module moved Features → Hero | 1 | 1 | 3 | 3 |
| R7 new top section + heading edit + section removed | 3 | 3 | 10 | 3 |
| R8 two texts fully rewritten (no similarity) | 2 | 4 | 2 | 2 |
| R9 two identical modules, one removed | 1 | 1 | 2 | 2 |
| R10 two texts swapped, one edited | 1 | 1 | 2 | 2 |

Sample hybrid output (Spanish, as the admin UI will show it; labels are numbered per sibling of the same module, with the
adminLabel or the first words of text so a number alone never has to be trusted):

```
Cambiado   Sección 1 › Fila 1 › Columna 1 › Texto 1 «Nuevo titular»: texto cambió de «SPKMARK Hero title» a «Nuevo titular»
Cambiado   Sección 2: color de fondo cambió de «#eeeeee» a «#ff0000»
Agregado   Sección 1 › Fila 1 › Columna 1: Botón «Contactar» (posición 3)
Eliminado  Sección 1 › Fila 1 › Columna 1: Texto «Intro paragraph» (posición 2)
Movido     Sección 1 › Fila 1 › Columna 1 › Botón 1 «Comprar»: de Sección 2 › Fila 1 › Columna 1 (pos. 2) a Sección 1 › Fila 1 › Columna 1 (pos. 2)
Movido     Sección 2 'FAQ': de la posición 5 a la 2
Cambiado   Sección 1 'Hero': color de fondo cambió de variable global gcid-primary-color a «#0b1f3a»
Agregado   raíz: Sección 'Logos' con 3 módulos dentro (posición 3)
```

Failure modes of the recommended strategy (all degrade to a correct but less compact list, never to a wrong one):
* a module rewritten with **no** similarity next to other same-module edits → "Eliminado + Agregado" instead of "Cambiado" (R8);
* a move **with** an edit of a container (not a text leaf) → removed + added (only leaves get the ≥ 0.8 move-with-edit rule);
* identical siblings are interchangeable, so *which* duplicate was removed is arbitrary (R9) — harmless, content is identical;
* gaps larger than 50×50 fall back to positional pairing (the soft score is quadratic). Cost measured: 220 nodes 9 ms,
  1 920 nodes (3 edits) 64 ms / 10 MB, 1 000 nodes with 100 edited sections 43 ms — computed on demand, no need to store diffs.
* `flatten` shows unknown attribute paths as `font › font › headingLevel`; production should map paths to labels from the
  module schema (`get-module-schema`) and translate through `__()`; breakpoints (`desktop/tablet/phone`) and `hover` are
  already rendered as "(móvil)", "(tablet)", "(hover)".
* The diff is on the **tree** (attrs), i.e. what the AI changed; it cannot say what a change looks like — that is the preview's job.

## 5. What to store, and constraints for S5.1–S5.5

**S5.2 storage** — a private CPT like `Snapshots::POST_TYPE` (same `do_not_allow` caps, no UI/REST/query):
* `post_content` = the **markup produced by the same pipeline as `update-content`** (validate → sanitize → `serialize`), written
  without kses like `Snapshots::without_kses`. (Tested: for an `author` without `unfiltered_html`, saved === input for the 9.8 KB
  rich page; `TreeSerializer` already sanitizes string attrs, so core kses is a no-op on this markup.) The tree is derivable
  with `TreeSerializer::to_tree()`, so no second copy; diff is computed on demand.
* `post_parent` = target id (0 for a create); `post_author` = AI user; type (`update`/`create`); for `create`: proposed
  title, post type and status; proposed title for `update`; the AI's reason; status (`pending/approved/rejected/stale`, and
  consider `superseded` when the AI sends a new proposal for the same target); decision by/at + comment; the snapshot id
  created on approval; trial-render warnings.
* Fingerprint of the base: `content_sha256`, `title_sha256`, `status`, plus `post_modified_gmt` **for display only**.
  Evidence (page 1147): a Divi meta change (`_et_pb_page_layout`) changed neither `post_content` nor `post_modified_gmt`; a
  no-op save with identical content bumped `post_modified_gmt` (18:10:48 → 18:10:52 → 18:10:54) while the content hash stayed
  `747f0357`. So the modified date gives false "stale"s (any re-save, including a rollback to identical content) and the Divi
  meta can't be a staleness signal because apply never touches it. Hash what `apply` overwrites: content, title (when the
  proposal sets it). Compute it from the stored `post_content`, not from the tree (`to_tree` is lossy for non-Divi blocks).
  Careful with `wp_update_post` slashing when testing: passing unslashed content silently stripped the backslashes of block
  JSON (my first demo corrupted its own page) — use `wp_slash` as `Abilities` does.

**S5.1** — the setting needs a third value but `create-content` and `update-content` must keep the same validation and return
shape; the proposal path should reuse `Abilities::markup()` (currently private) so preview, diff and apply share one
pipeline. A markup-accepting apply entry point is needed so that **what was previewed is byte-for-byte what is saved**
(re-validate `to_tree( markup )` and trial-render it; round-tripping through a tree again risks the known null/`globalModule`
normalisations of L27).

**S5.3** — AI reading proposals/rejection comments is independent of preview; proposals must stay out of `list-content` /
`get-content` (private CPT does that).

**S5.4** — preview link per proposal: `get_preview_post_link( $target )` + `nexoforge_proposal=<id>` +
`nexoforge_nonce=wp_create_nonce( 'nexoforge_preview_<id>' )` (nonce is bound to user and session, so a copied URL is useless
to others). Show a persistent banner in the preview ("Proposal #N — not applied", admin-bar node) and mark the response
`noindex`/no-cache explicitly (I did not measure the headers). Gate the filter on `proposal.target === $post->ID` and status
`pending`/`stale` (stale still previewable, with a warning). New-page proposals: create the hidden draft on click, redirect to its
`?page_id=N&preview=true`, delete on approve/reject and by a TTL sweep (cron + on proposal list view).
Approver capability: nothing extra — `edit_post( target )` is what WP checks before calling the filter; for a create, check
`create_posts` of the type yourself.

**S5.5** — approve = (1) re-check the fingerprint immediately before writing (the window is one request), (2) validate, (3) trial
render (unchanged-markup shortcut of T16 still applies), (4) `Snapshots::take()`, (5) save. A stale proposal is never applied and
still shows its diff against the *current* page (diff is cheap). Divi itself will mark the page's CSS stale on the save; nothing
extra to do. The preview does **not** exercise Divi's CSS regeneration, so keep the trial render.

Open risks to verify when implementing: Theme Builder *body* layouts with a Post Content module in preview; full-page caching
plugins; whether D4-shortcode targets (converted on VB open) preview identically (the filter swaps `post_content` before Divi's
conversion, same as a real save would).

## 6. Cleanup proof (local site)

Before the spike: 6 `postmeta` rows, 183 `options`, pages 2 published + 1 draft, posts 1, users `admin` + `nexoforge-ai`, 1 term.
Created and removed by the experiments (all via WP/Divi APIs): pages 1147/1166/1173; Theme Builder post 1152, templates 1153/1157,
layouts 1150/1151/1156 (+ the `layout_type` term they created); snapshots/revisions/autosaves of those pages; users 25/26;
options `spk_iso_markup_1147/1166`; 7 CLI session tokens of `admin`; the mu-plugin (and its directory); Divi CSS files under
`et-cache/1147`, `et-cache/1159`, `search/`, `DONOTCACHEPAGE`, the `tb-1150…` files in `global/` and `notfound/`.

After (`wp db query`): `wp_posts` = 5 rows (ids 1,2,3,4,183), 0 revisions/snapshots/TB posts, users 2, 0 `spk*` options, 0 postmeta with
`post_id >= 1147`, no file matching `*1147*|*1159*|*tb-115*` in `et-cache`, `mu-plugins` directory gone, usermeta MD5 equal to
the start. `git status`: only `docs/spike-proposal-preview.md` and `docs/spike-proposal-preview/`.

Residual differences vs the start, all Divi self-regenerating caches (not content): my "clear all Divi cache" calls (needed to
build the Theme Builder fixtures) rewrote `et-cache/.cache-cleared-at` and made Divi drop, at start-only: the `.stale` markers of
pages 2 and 4 and of the global customizer CSS, the `en_US/` and `es_ES/` module-data files and `notfound/et-divi-dynamic.css`
(rebuilt on demand). Present now but not at start: empty `home/` and `notfound/` unified CSS files (my warm-up requests), one option
`_et_builder_da_feature_cache`, and 6 extra `_divi_dynamic_assets_*` post-meta rows (the render cache Divi writes on any visit
of pages 2/4). The original `.cache-cleared-at` timestamp was not recorded (only its MD5), so it cannot be restored: every existing
page CSS cache is treated as stale once and regenerated.

## 7. Reproduce

`docs/spike-proposal-preview/` — `spk-iso.php` (B1/B2/B3 mu-plugin), `tree-diff.php` + `diff-run.php` + `diff-edge.php` +
`fixtures/` (diff prototype), `harness/` (`lib.php` proposal trees, `a_autosave.php`, `c_clone.php`, `livefp.sh`, `cookie.php`,
`plink.php`, `rmcache.php` — scripts as run via `wp eval-file`; paths assume a `/spk` mount, ids assume page 1147). Cookies for
curl: `cookie.php` creates a session token and an auth cookie so `wp_create_nonce()` in CLI matches the HTTP request.
