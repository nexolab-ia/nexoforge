# Pitfalls

> Validation errors and tool errors with their fixes, HTML sanitizing, unsafe URLs, size limits and rendering traps.

## Validation errors

`create-content` / `update-content` validate the whole tree and report **every** problem at once, each with the node path (`tree[0].children[1]` = the second child of the first top-level node). Nothing is saved when there is an error. Fix them all, then resend the full tree.

| Error | Fix |
| --- | --- |
| `tree: add at least one top-level divi/section` | The tree is empty. Send a list with at least one `divi/section`. |
| `tree[0]: divi/text cannot be at the top level (use divi/section)` | Wrap it in `section > row > column`. |
| `…: unknown module divi/foo` | The module does not exist in this Divi version. Check names with `nexoforge-list-modules`. |
| `…: divi/text cannot be inside divi/row (allowed: divi/column)` | Respect the nesting: section > row > column > modules (see `tree-format`). Parent modules take only their own children (`divi/accordion` takes `divi/accordion-item`). |
| `…: divi/blurb cannot be inside divi/blurb (divi/blurb takes no child modules)` | Content modules have no children: send `"children": []` or omit it. |
| `…: unexpected key "x" (allowed: name, attrs, children)` | A node has only those three keys. Everything else belongs inside `attrs`. |
| `…: attrs must be an object` / `children must be a list of nodes` | `attrs` is `{…}`, `children` is `[…]`. |
| `…: node must be an object with name, attrs and children` | A list item was a string, number or list. |
| `…: missing node name` | Every node needs `"name": "divi/…"`. |
| `…: nested too deeply (the limit is 12 levels)` | Flatten the structure; rows rarely need to nest. |
| `tree: too many nodes (the limit is 2000)` | Split the content over several pages. |
| `….innerContent: innerContent must be an object keyed by breakpoint, e.g. {"desktop":{"value":…}}` | A bare value was sent where a breakpoint object belongs. Wrap it: `{"desktop":{"value":"<p>Hi</p>"}}`. |
| `….<path>: null is not allowed (omit the key)` | Remove the key instead of sending `null`. The only exception is inside `localAttrs` of a `divi/global-layout` (a component reference saved by Divi): leave those exactly as `get-content` returned them. |
| `….background.desktop.value.gradient.stops.0.position: "0%" is not a valid stop position; use a plain number without a unit…` / `….gradient.stops: a gradient needs at least 2 stops…` / `….stops.1.color: a stop needs a colour string…` / `….stops.0.color: a stop colour cannot contain ; { } \ < or >…` | A background gradient Divi cannot draw: it would drop the gradient and break the CSS of the whole background, image included. Send `"stops": [{"position": "0", "color": "#1a1a2e"}, {"position": "100", "color": "#16213e"}]`: positions are plain number strings, at least two stops, every stop with a color and nothing after it (`"#000000"`, not `"#000000;"`) (see `tree-format`, Backgrounds). |
| `The page would not render: …` | Before saving, NexoForge renders the page once; Divi failed with the message shown. Nothing was saved. Fix the attribute it points at and resend. |
| `….<path>: unsafe URL scheme` | A value starts with `javascript:` or `vbscript:` (users with unfiltered HTML only; others get the next error). Use `https://`, `/path`, `#anchor`, `mailto:` or `tel:`. |
| `Nothing was saved: n values have a protocol that is not allowed.` + `tree[0]….attrs.<path>: javascript: is not allowed` | A link or other value uses a refused protocol, also when disguised (`java\tscript:`, `&#58;`, stacked schemes, a bad `srcset` candidate). The error lists each offending path and the scheme; nothing was saved and no snapshot was taken. Replace those values with a safe one (`https://`, `mailto:`, `tel:`, `/path`, `#anchor`, `?query`) or remove them, and resend the tree. |
| `The content is larger than 2 MB. Split it into several pages.` | The serialized page is too big. |

Other tool errors: `No content found with ID n` (wrong id: use `list-content`); `You are not allowed to edit content n`; `This content is in the trash` (restore it with `nexoforge-rollback` first); `Nothing to update: send a title, a status or a tree`; `Publishing is not allowed … only save drafts` (the site is draft-only: use `status: "draft"` and tell the person); `No proposal found with ID n` (only your own proposals exist for you: use `list-proposals`); `The image could not be downloaded` / `not a supported image` / `larger than 10 MB` (upload-media accepts public `http(s)` URLs of JPEG, PNG, GIF, WebP or AVIF up to 10 MB, never private or local addresses; a URL of this same site that is a media library file you can read returns that item with `reused: true`, any other URL of this site is refused with `belongs to this site`: use an existing media item instead).

## What validation does not catch

The validator checks module names, nesting, URL schemes, that `innerContent` is a breakpoint object and that no value is `null`; a trial render then blocks anything else that makes Divi throw. It does **not** check attribute names or other shapes, so:

- **A bare value where a breakpoint object belongs** (`"innerContent": "<p>Hi</p>"` instead of `{"desktop":{"value":"<p>Hi</p>"}}`) is now **rejected** (it used to make Divi fail when the page was displayed). Always wrap values: `.desktop.value`. After creating a page, `nexoforge-get-content` and re-read every attr you wrote.
- **A wrong attribute path** (a typo, or a Divi 4 name such as `text_orientation`, `background_color`, `admin_label`) is silently ignored: the page saves and renders without that setting. Use the paths in `modules` / `tree-format` or `get-module-schema`.
- **A `null` value** inside attrs is **rejected**; omit the key instead. Exception: `localAttrs` of a `divi/global-layout` (a reusable component placed on a page in the Visual Builder) may hold the `null`s Divi itself wrote (nowhere else, not even a `localAttrs` on another module); send that node back unchanged.
- **A global color id the site does not have** (`gcid-brand-blue`) does not resolve to a real color. Use ids from `get-design-system`.
- **A bare global color id** (`"color": "gcid-heading-color"`) is not a color: Divi would print `color:gcid-heading-color`, which browsers ignore. Always write the variable syntax `$variable({"type":"color","value":{"name":"gcid-heading-color","settings":{}}})$`. NexoForge rewrites a bare id under a key ending in `color` for you, but nowhere else.

## Content that is not in the tree is replaced

`update-content` with a `tree` replaces the whole content. HTML outside the Divi blocks is reported by `get-content` as `legacy_html` (plus `warnings`), also on pages with `is_divi5: true`; it is **not** in the `tree` and is lost on update unless you carry it into a `divi/text` module. Blocks that are not Divi modules (`core/paragraph`, `core/group`, `core/image`…) are treated the same way: `get-content` returns their complete original markup in `legacy_html` and names them in a warning, they are never in the `tree`, and `update-content` never keeps them. Check `legacy_html` and `warnings` before every update.

`create-content` and `update-content` may return `warnings`: PHP warnings raised by other plugins while the page was checked. The page **was saved**; mention them to the person, they do not need a retry.

## HTML is sanitized

HTML in text values (`content.innerContent`, answers, quotes…) is filtered like WordPress does for users who cannot post unfiltered HTML: the tags `<script>`, `<style>`, `<iframe>`, `<form>` and `<input>` and event attributes such as `onclick` are removed (text that was inside them stays as plain text); links, headings, lists, images, `strong`, `em`, `br`, `blockquote`, `span` stay. So:

- Do not put `<iframe>` embeds or inline `<script>` in a text module; use a dedicated Divi module (look for it with `list-modules`).
- Do not rely on `<style>` or inline JavaScript for layout or behavior; use the module options.
- **Unsafe links are rejected, not corrected.** URL values (`url`, `linkUrl`, `src`, `srcset`, `href`, background image/video files…) may only use protocols WordPress allows (`http`, `https`, `mailto`, `tel`, …) or relative paths, anchors and `?query`. Any other protocol (`javascript:`, `data:`, `file:`, `blob:`…), disguised or not, makes `create-content` / `update-content` fail with an error that lists each path (`…attrs.linkUrl: javascript: is not allowed`) and **nothing is saved**: fix those values and resend. In other text values the same applies to `javascript:`, `vbscript:`, `file:`, `blob:`, `filesystem:`, `view-source:` and real data URLs (`data:text/html,…`, `data:image/svg+xml;base64,…`, `data:,…`); ordinary text with colons (`Oferta:50%`, `data:algo`, `Data:2024`) is kept as written. HTML markup (the tags above) is still cleaned silently.

## Divi 4 habits that do not apply

- No shortcodes (`[et_pb_section]`), no `<!-- wp:divi/... -->` block comments: send the tree only; NexoForge writes the markup.
- No `builderVersion` in attrs for new nodes (it is added for you). `get-content` shows it only on blocks saved by an older Divi; leave it as it is so Divi can still migrate them. A `builderVersion` you send is honoured only on `update-content` and only if that exact version is already stored in the page; `create-content` and any other value get the current Divi version.
- No `_builder_version`, `fb_built`, `admin_label` attrs. The admin label is `module.meta.adminLabel.desktop.value`.
- Do not put a page title inside the tree: the page title is the `title` argument (use a `divi/heading` with `h1` only if the design shows it again).

## Quick checks before sending a tree

1. Top level is a list of `divi/section`; every row has columns; every module is inside a column.
2. Row `columnStructure` and the columns' `type`/`flexType` agree (see the table in `tree-format`).
3. Every value is `{"desktop":{"value":…}}`; colors come from the design system; hex only where it has no match.
4. Images use URLs you uploaded; every image has `alt` text.
5. Exactly one `h1` on the page; headings go down in order (`h2` then `h3`).
6. Copy is in the site's language; no placeholder text such as "Lorem ipsum" remains.
7. `status` is `draft` unless the person asked to publish.
