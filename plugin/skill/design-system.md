# Design system

> How to reference the site's global colors, fonts, variables and presets inside attrs so pages stay on brand.

Call `nexoforge-get-design-system` first. It returns `colors`, `variables` and `presets`. Always prefer these references over hard-coded values: when the site owner changes the brand, the page follows.

## Global colors

`colors` is a list of `{id, label, color, status}`. Every Divi 5 site has these ids: `gcid-primary-color`, `gcid-secondary-color`, `gcid-heading-color`, `gcid-body-color`, `gcid-link-color`; sites may have more. Use only `status: "active"` ones.

Anywhere a color is accepted, write this string (a Divi variable token) instead of a hex value, with the color id in `name`:

```
$variable({"type":"color","value":{"name":"gcid-primary-color","settings":{}}})$
```

Inside JSON its quotes must be escaped:

```json
"color": "$variable({\"type\":\"color\",\"value\":{\"name\":\"gcid-primary-color\",\"settings\":{}}})$"
```

Divi renders it as `var(--gcid-primary-color)`, so it follows the site's palette. Keep the token exactly as shown (no spaces, key order `type`, `value.name`, `value.settings`); a hand-edited token may be ignored. Use it for any color field: section/module background (`module.decoration.background.desktop.value.color`), text (`title.decoration.font.font.desktop.value.color`), button background, borders, icon colors.

When you need a color the palette lacks (white text on a dark section, say), use a plain hex value; do not invent a `gcid-…` id that `get-design-system` did not return.

## Fonts

`variables.fonts` lists the fonts, always including `--et_global_heading_font` and `--et_global_body_font` (the theme's heading and body fonts). To use one, set `family` in a font option with a token of type `content`:

```
$variable({"type":"content","value":{"name":"--et_global_heading_font","settings":{}}})$
```

### A font by name (Google Fonts)

To use any other font, write its **name** as `family`, exactly as Google Fonts spells it: `"Poppins"`, `"Playfair Display"`, `"Roboto Slab"`. Divi loads a Google Font on its own when the page renders (a `fonts.googleapis.com` stylesheet is added for the families the page uses), so nothing else has to be uploaded or enabled. The paths are the font options of each module:

| Module | Path (under `attrs`) |
| --- | --- |
| Heading | `title.decoration.font.font.desktop.value.family` |
| Text | `content.decoration.bodyFont.body.font.desktop.value.family` |
| Button label | `button.decoration.font.font.desktop.value.family` |

Use these paths, not `module.decoration.font`: that one styles only the module's outer box, and the theme's own heading, text and button rules can override what it inherits. Set `weight` next to it (`"400"`, `"700"`) for the weights you need; a name that is not a Google Font falls back to the browser's default sans-serif, so check the spelling.

```json tree
[
  { "name": "divi/section", "attrs": {}, "children": [
    { "name": "divi/row", "attrs": {}, "children": [
      { "name": "divi/column", "attrs": {}, "children": [
        { "name": "divi/heading", "attrs": {
            "title": {
              "innerContent": { "desktop": { "value": "Playfair Display heading" } },
              "decoration": { "font": { "font": { "desktop": { "value": { "headingLevel": "h1", "family": "Playfair Display", "weight": "700" } } } } }
            }
          }, "children": [] },
        { "name": "divi/text", "attrs": {
            "content": {
              "innerContent": { "desktop": { "value": "<p>Body text in Lora.</p>" } },
              "decoration": { "bodyFont": { "body": { "font": { "desktop": { "value": { "family": "Lora" } } } } } }
            }
          }, "children": [] }
      ] }
    ] }
  ] }
]
```

Custom font variables have ids like `gvid-xxxx`; reference them the same way with that id as `name` (Divi loads the font for you). By default headings and text already use the theme fonts, so set `family` only to choose a different global font.

```json tree
[
  { "name": "divi/section", "attrs": { "module": { "decoration": { "background": { "desktop": { "value": {
        "color": "$variable({\"type\":\"color\",\"value\":{\"name\":\"gcid-secondary-color\",\"settings\":{}}})$" } } } } } }, "children": [
    { "name": "divi/row", "attrs": {}, "children": [
      { "name": "divi/column", "attrs": {}, "children": [
        { "name": "divi/heading", "attrs": { "title": {
            "innerContent": { "desktop": { "value": "On-brand heading" } },
            "decoration": { "font": { "font": { "desktop": { "value": {
              "headingLevel": "h2",
              "color": "#ffffff",
              "family": "$variable({\"type\":\"content\",\"value\":{\"name\":\"--et_global_heading_font\",\"settings\":{}}})$"
            } } } } }
          } }, "children": [] },
        { "name": "divi/button", "attrs": { "button": {
            "innerContent": { "desktop": { "value": { "text": "Primary color button", "linkUrl": "/contact" } } },
            "decoration": {
              "background": { "desktop": { "value": { "color": "$variable({\"type\":\"color\",\"value\":{\"name\":\"gcid-primary-color\",\"settings\":{}}})$" } } },
              "font": { "font": { "desktop": { "value": { "color": "#ffffff" } } } }
            }
          } }, "children": [] }
      ] }
    ] }
  ] }
]
```

## Other variables (numbers, strings, images, links, gradients)

`variables.numbers` etc. list `{id, label, value}` with ids like `gvid-98eb727ac3` (for example a "Rounder Corners" number `12px`). Divi turns a reference to them into the CSS variable `var(--gvid-98eb727ac3)`, which you can write directly as the attr value (for example a border radius). Rendering of that reference was verified; whether the stylesheet defines the variable on the front end of a given site could not be, so if a value must be visible with certainty use the variable's literal `value` from `get-design-system` instead. Never invent a `gvid-…` id.

## Presets

`presets.module` maps a module name to its presets (`{id, name, isDefault}`), `presets.group` does the same for option groups (fonts, buttons, …). A preset is a saved set of options.

- The **default** preset of a module applies by itself; do not reference it.
- To use another one, set `modulePreset` at the top of the module's `attrs` to its `id`:

```json
{ "name": "divi/button", "attrs": {
    "modulePreset": "d3f1a9c2-0b7e-4c1a-9d52-7a6e4f1b8c30",
    "button": { "innerContent": { "desktop": { "value": { "text": "Buy now", "linkUrl": "/shop" } } } }
  }, "children": [] }
```

(The id above is only an example: copy the real `id` from `presets.module["divi/button"]`.) Divi then renders the module with the class `preset--module--divi-button--<id>`. You may send a list of ids (`["id1","id2"]`) to stack presets; the last one wins. Options you also set in `attrs` override the preset's. If the site has presets, choosing them is better than styling each module by hand; if `presets` is empty, style with global colors and fonts. You cannot create presets, colors or variables with NexoForge (read only).
