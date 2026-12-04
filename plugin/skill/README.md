# NexoForge Divi 5 skill

> Index and golden rules: how to build valid, on-brand Divi 5 pages with the NexoForge tools.

This skill is served by the site itself (tool `nexoforge-get-skill`). It is written for AI assistants; every JSON example marked `json tree` is validated and rendered by Divi 5 in the plugin's automated tests, so you can copy it as it is.

## Topics

Call `nexoforge-get-skill` with `{"topic": "<name>"}` to read one.

| Topic | Read it when |
| --- | --- |
| `workflow` | Always first: the order of tool calls, drafts, review, snapshots and rollback. |
| `tree-format` | Before writing any tree: node shape, nesting, columns, breakpoints, hover and backgrounds (color, image, gradient, video). |
| `modules` | You need the exact attribute paths of text, heading, button, image, blurb, cta, testimonial, pricing, accordion, contact form, divider, icon. |
| `design-system` | You want the page to match the site's brand: global colors, fonts (also any Google Font by name), variables and presets. |
| `patterns` | You want a complete, copyable section: hero, features grid, testimonial, CTA, FAQ. |
| `pitfalls` | A tool returned an error, or a page looks wrong. |

## Golden rules

1. Call `nexoforge-get-site-info` and `nexoforge-get-design-system` before designing anything; reuse the site's global colors, fonts and presets instead of hard-coding styles.
2. Build a **tree** of `{name, attrs, children}` nodes: `divi/section` > `divi/row` > `divi/column` > modules. Never send HTML, shortcodes or Divi 4 markup.
3. Every attribute value is stored per breakpoint: `{"desktop":{"value": ...}}`. A bare string where a breakpoint object belongs makes the page fail when it is displayed.
4. Create content as `status: "draft"` unless the person asked to publish. Show them the result before publishing.
5. Write the page copy in the language of the site (and of the person talking to you), not in English by default. Only this skill is in English.
6. Never invent module names or attribute paths. Take them from this skill, `nexoforge-list-modules` and `nexoforge-get-module-schema`. Unknown attrs are accepted by the validator but have no effect.
7. Use only images that exist: pass a public image URL to `nexoforge-upload-media` and use the returned `url`. For an image already in this site's media library, pass its own URL (a resized variant works too): the existing item is returned (`reused: true`) without downloading or duplicating it. Never make up image URLs.
