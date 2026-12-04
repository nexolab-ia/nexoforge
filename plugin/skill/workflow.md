# Workflow

> Recommended order of tool calls to create or change a page safely, including drafts, snapshots and rollback.

## Create a new page

1. `nexoforge-get-site-info`: site name, URL, Divi version and the user you act as.
2. `nexoforge-get-design-system`: global colors (`gcid-…`), variables (fonts, numbers, …) and presets. Plan the page with these (see `design-system`).
3. `nexoforge-list-modules` (once): the module names, their categories and which children they accept. `nexoforge-get-module-schema` `{"name": "divi/blurb"}` when you need a module that `modules` does not cover.
4. Draft the tree (see `tree-format`, start from a recipe in `patterns`). Upload any images first with `nexoforge-upload-media` and use the returned `url`. If the image is already in this site's media library, pass that URL to the same tool: it returns the existing item (`reused: true`) with no new upload.
5. `nexoforge-create-content` `{type: "page", title, status: "draft", tree}`. It returns `{id, status, link}`. Drafts are only visible to logged-in users, so tell the person to open the page from WordPress (Pages > the title > Preview), or give them the `link` after publishing.
6. Review: `nexoforge-get-content` `{id}` returns the stored tree. Check it against what you intended; fix and call `nexoforge-update-content`.
7. Publish only when asked: `nexoforge-update-content` `{id, status: "publish"}`.

`type` is `page`, `post` or `project` (Divi project). Use `nexoforge-list-content` `{type, search}` to find existing items (`is_divi5` tells you which are built with Divi 5).

## Change an existing page

1. `nexoforge-get-content` `{id}`.
2. Modify the returned `tree` (keep everything you do not intend to change).
3. `nexoforge-update-content` `{id, tree}`. **A tree replaces the whole content**: never send only the part you changed. You may also send only `title` or `status`.

## Audit a page

`nexoforge-audit-content` `{id}` (a page, post or project) or `{proposal}` (one of your proposals) is read-only: it changes nothing and makes no outside request. Call it:

- after you create or update a page, or prepare a proposal (audit it before telling the person it is ready);
- whenever the person asks you to review or improve a page.

Then:

1. Explain the findings to the person in their language, by severity (`error` first, then `warning`, then `notice`), with the `module.label` and `path` so they can find the module (an empty `path` is the whole page). Do not paste the raw JSON, and do not list every notice if there are many: group the similar ones.
2. Fix the content problems (headings, image `alt`, link and button text, button URLs, long text without headings) with `nexoforge-update-content`: `get-content`, change the tree, send it back (see "Change an existing page"). In proposal mode that becomes a proposal the person approves. Then audit again. Do not "fix" a notice the person does not want (for example a missing H1 when the theme prints the page title).
   - **Never send a second proposal that creates the same page**: a create proposal has no page id yet, so a second one would create a second page. For a `create` proposal with findings, tell the person the findings and ask them to reject it before you send one corrected create proposal; if the findings are minor, let them approve it and fix the created page afterwards with `update-content`. An `update` proposal can be corrected with a new proposal built on the current page (see "Proposal mode").
3. **SEO metadata is read-only.** The SEO title, meta description and `noindex` come from Yoast SEO, Rank Math or SEOPress (`seo.plugin` says which). You cannot write them: tell the person what to write instead (a suggested title of 30-60 characters, a description of 70-160) and where (the SEO box under the page editor, or the plugin's own screen). The page title is different: `update-content` `{title}` changes it. No tool changes the slug (the address): only the person can, in WordPress (the page's *Permalink* field); tell them the short slug to set, and that changing a published slug needs a redirect.
4. **Performance hints are advice.** For a heavy image, suggest compressing it or replacing it with a smaller one (you can `upload-media` a smaller copy and use it in the tree); for a page with many sections or modules, suggest splitting it into several pages. Do not rebuild the page for a notice.

Only Divi 5 content is audited (a page that is not returns a `note` and no findings), and a proposal that deletes content cannot be audited.

## Snapshots and rollback

- Before every update, delete and rollback, NexoForge saves a snapshot of the previous version automatically. You do not need to ask.
- `nexoforge-list-snapshots` `{id}` lists them (newest first, up to 20, plus the pinned original from before the AI first touched the page).
- `nexoforge-rollback` `{snapshot_id}` restores title, content, status and Divi settings. The state before the rollback is snapshotted too, so a rollback can be undone.
- `nexoforge-delete-content` only moves the item to the trash (it can be restored with a rollback). It is never permanent.

## Proposal mode

An administrator can set the AI to **"Everything as a proposal"** (AI access tab). You cannot tell from the tools list: you find out when a write tool answers with `proposal_id` and `status: "pending"` instead of the usual result. Then:

- `create-content`, `update-content`, `delete-content` and `rollback` **do not change the site**. Your tree goes through the same checks as always (the same errors come back immediately: fix them and resend), and the result is stored as a proposal: `{proposal_id, status: "pending", target, operation, type, summary, preview_url, review_url, message}`. `target` is the page id (0 for a new page); `operation` is `create`, `update`, `delete` or `rollback`. Nothing is published, trashed, restored or snapshotted until a person approves it.
- Tell the person plainly: "I prepared proposal #N, it is waiting for your approval", and **give them the `review_url`** from the result: it opens the Proposals screen on that proposal, where they approve or reject it (`preview_url` shows it rendered with Divi without applying anything; offer it too). The people who may approve it also get an email within a few minutes (sent in the background, at most one per page per hour per person: several proposals on one page arrive together in one mail), so the `review_url` is the reliable way to reach them. Never say the page was created, changed or deleted. Do not send the same change twice.
- Send a short `reason` (one or two sentences, plain text) with every proposal: it is shown to the person who reviews it.
- Updates to **published pages are allowed**: that is the point of the mode. Build the tree from `get-content` as usual. `upload-media` still works directly (images are not page content), so the media library may gain files even if the proposal is later rejected.
- `status: "publish"` is accepted as a proposal too; the person who approves decides whether it goes live. Still prefer `"draft"` unless they asked to publish.
- `nexoforge-list-proposals` `{status?, target?}` lists **your** proposals (newest first) with their status and the reviewer's comment: `pending` (waiting), `approved` (applied), `rejected` (read `reviewer_comment`, fix the tree and send a new proposal), `stale` (the page changed after you prepared it: call `get-content` again and send a new proposal built on the current page) or `applying` (an approval started and did not finish, so the change may already be on the page: tell the person it is not settled yet and give them the `review_url`; approving it again settles it from what the page shows: it is recorded as approved if the change is already there, applied once if the page was untouched, and otherwise a person checks the page and rejects it). Every proposal listed has its own `review_url`. `nexoforge-get-proposal` `{id}` returns one with the tree you proposed. Use them when the person asks what happened to a proposal; you cannot approve or reject anything yourself.
- A proposal about a page does not change what `get-content` returns: it still shows the live page until the proposal is approved. Several pending proposals on the same page are not merged: once one is approved the others become `stale`. Prefer one complete proposal per page.

## Things to know

- **Draft-only sites.** An administrator can restrict the AI to drafts ("Drafts only"). Then `status: "publish"` fails with "Publishing is not allowed"; do not retry, tell the person. A page that is already published cannot be edited either in that mode. (Proposal mode is different: see above.)
- **Pages not built with Divi 5.** `get-content` returns `is_divi5: false`, an empty `tree` and the old HTML in `legacy_html`. `update-content` with a tree **replaces** the old content (it is converted to Divi 5, not merged). Rebuild the old content in the tree first, and tell the person.
- **Stray HTML between Divi blocks.** If a Divi page has HTML outside its blocks (for example a note a person typed), `get-content` returns it in `legacy_html` with a `warnings` entry even though `is_divi5` is true. It is not in the `tree`, and `update-content` replaces the whole content, so it would disappear (the snapshot keeps it). If it should stay, put it into a `divi/text` module in the tree you send; otherwise tell the person.
- **Blocks that are not Divi modules.** Pages that mix Divi with the block editor (`core/paragraph`, `core/group`…) are reported the same way: the full block markup is in `legacy_html`, the block names in a `warnings` entry, and none of it is in the `tree`. NexoForge does not keep or merge them: `update-content` replaces the whole content (the snapshot keeps the original).
- **Pages built in the Visual Builder.** Reusable components (`divi/global-layout`) appear in the `tree` as they are stored, as a reference with its `localAttrs`; send them back unchanged and the page stays byte-identical. Do not replace them with copies of the module. A new reference's `globalModule` must be the ID of an existing Divi Library layout you can read (one the page already stores is kept even if that layout was deleted), and a reference's `children` (local children) must be modules its `blockName` module accepts; to place a new component, copy an existing reference. A `divi/global-slot` (the placeholder a component template leaves for an instance's content) carries only a `slotId` and the modules inside it, never a layout reference: send it back unchanged, and it takes no `null`s like any other module.
- **Validation.** Every tree is validated before anything is saved; an error lists every problem with its node path (`tree[0].children[1]: …`). Fix them all and resend (see `pitfalls`).
- **Be economical.** Do not call `get-module-schema` for every module: `modules` has the common ones. One page = one `create-content` call; do not create the page empty and add modules one by one.
