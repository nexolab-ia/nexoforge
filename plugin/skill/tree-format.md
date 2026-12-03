# Tree format

> The content tree: node shape, nesting rules, column layouts, breakpoints and hover states.

## Node

```json
{ "name": "divi/text", "attrs": { ... }, "children": [ ... ] }
```

- `name`: a Divi 5 module name (`divi/…`). Required.
- `attrs`: an object (may be omitted or `{}`). Only keys of the module's attribute groups, see `modules`.
- `children`: a list of nodes (omit or `[]` for modules that take none). No other keys are allowed.
- `tree` is a list of top-level nodes, and every top-level node must be a `divi/section`.

## Nesting

```
divi/section
  divi/row                       (one or more)
    divi/column                  (one per column, as many as the row declares)
      any content module         (divi/text, divi/heading, divi/button, divi/image, …)
      divi/row-inner > divi/column-inner > modules   (nested columns inside a column)
```

Parent modules take specific children: `divi/accordion` > `divi/accordion-item`, `divi/pricing-tables` > `divi/pricing-table`, `divi/contact-form` > `divi/contact-field`, `divi/tabs` > `divi/tab`, `divi/slider` > `divi/slide`. `nexoforge-list-modules` shows every module's allowed children.

## Attribute values: always per breakpoint

Every value is wrapped: `<group>.<option>.<breakpoint>.value`.

```json
{ "content": { "innerContent": { "desktop": { "value": "<p>Hello</p>" } } } }
```

Breakpoints: `desktop` (the default), `tablet`, `phoneWide`, `phone`. Smaller breakpoints only need the values that differ. The hover state sits next to `value`.

```json tree
[
  { "name": "divi/section", "attrs": {}, "children": [
    { "name": "divi/row", "attrs": {}, "children": [
      { "name": "divi/column", "attrs": {}, "children": [
        { "name": "divi/heading", "attrs": {
            "title": {
              "innerContent": { "desktop": { "value": "Responsive heading" } },
              "decoration": { "font": { "font": {
                "desktop": { "value": { "size": "44px", "headingLevel": "h2" } },
                "tablet": { "value": { "size": "34px" } },
                "phone": { "value": { "size": "26px" } }
              } } }
            }
          }, "children": [] },
        { "name": "divi/button", "attrs": {
            "button": {
              "innerContent": { "desktop": { "value": { "text": "Hover me", "linkUrl": "#contact" } } },
              "decoration": { "background": { "desktop": { "value": { "color": "#1a1a2e" }, "hover": { "color": "#16213e" } } } }
            }
          }, "children": [] }
      ] }
    ] }
  ] }
]
```

## Rows and columns

A row declares its layout, and each column repeats its own width. Divi 5 lays columns out on a 24-part grid (`flexType`: `24_24` full width, `12_24` half, `8_24` a third, `6_24` a quarter, `16_24` two thirds). Set all of these together:

| Layout | row `columnStructure` | row `flexColumnStructure` | column `type` | column `flexType` |
| --- | --- | --- | --- | --- |
| 1 column | `4_4` | `equal-columns_1` | `4_4` | `24_24` |
| 2 equal | `1_2,1_2` | `equal-columns_2` | `1_2` | `12_24` |
| 3 equal | `1_3,1_3,1_3` | `equal-columns_3` | `1_3` | `8_24` |
| 4 equal | `1_4,1_4,1_4,1_4` | `equal-columns_4` | `1_4` | `6_24` |
| 2/3 + 1/3 | `2_3,1_3` | (omit) | `2_3` / `1_3` | `16_24` / `8_24` |

On `phone` give each column `flexType: "24_24"` so columns stack, and let the row wrap (`flexWrap: "wrap"`). Paths:

- row: `module.advanced.columnStructure.desktop.value`, `module.advanced.flexColumnStructure.desktop.value`, `module.decoration.layout.<bp>.value.flexWrap` (`nowrap` | `wrap`)
- column: `module.advanced.type.desktop.value`, `module.decoration.sizing.<bp>.value.flexType`

```json tree
[
  { "name": "divi/section", "attrs": {}, "children": [
    { "name": "divi/row", "attrs": { "module": {
        "advanced": {
          "columnStructure": { "desktop": { "value": "1_3,1_3,1_3" } },
          "flexColumnStructure": { "desktop": { "value": "equal-columns_3" } }
        },
        "decoration": { "layout": { "desktop": { "value": { "flexWrap": "nowrap" } }, "phone": { "value": { "flexWrap": "wrap" } } } }
      } }, "children": [
      { "name": "divi/column", "attrs": { "module": {
          "advanced": { "type": { "desktop": { "value": "1_3" } } },
          "decoration": { "sizing": { "desktop": { "value": { "flexType": "8_24" } }, "phone": { "value": { "flexType": "24_24" } } } }
        } }, "children": [
        { "name": "divi/text", "attrs": { "content": { "innerContent": { "desktop": { "value": "<p>One</p>" } } } }, "children": [] }
      ] },
      { "name": "divi/column", "attrs": { "module": {
          "advanced": { "type": { "desktop": { "value": "1_3" } } },
          "decoration": { "sizing": { "desktop": { "value": { "flexType": "8_24" } }, "phone": { "value": { "flexType": "24_24" } } } }
        } }, "children": [
        { "name": "divi/text", "attrs": { "content": { "innerContent": { "desktop": { "value": "<p>Two</p>" } } } }, "children": [] }
      ] },
      { "name": "divi/column", "attrs": { "module": {
          "advanced": { "type": { "desktop": { "value": "1_3" } } },
          "decoration": { "sizing": { "desktop": { "value": { "flexType": "8_24" } }, "phone": { "value": { "flexType": "24_24" } } } }
        } }, "children": [
        { "name": "divi/text", "attrs": { "content": { "innerContent": { "desktop": { "value": "<p>Three</p>" } } } }, "children": [] }
      ] }
    ] }
  ] }
]
```

## Common module options (every module)

| What | Path (under `attrs`) | Value |
| --- | --- | --- |
| Background color | `module.decoration.background.desktop.value.color` | `"#ffffff"` or a global color token (see `design-system`) |
| Padding / margin | `module.decoration.spacing.desktop.value.padding` / `.margin` | `{"top":"80px","bottom":"80px"}` (sides are optional) |
| Extra CSS class | `module.advanced.htmlAttributes.desktop.value.class` | `"my-class"` |
| Text alignment of a module | `module.advanced.text.text.desktop.value.orientation` | `left` \| `center` \| `right` |
| Border radius | `module.decoration.border.desktop.value.radius` | `{"topLeft":"12px","topRight":"12px","bottomLeft":"12px","bottomRight":"12px"}` |
| Admin label | `module.meta.adminLabel.desktop.value` | `"Hero"` |

```json tree
[
  { "name": "divi/section", "attrs": { "module": {
      "meta": { "adminLabel": { "desktop": { "value": "Spacing demo" } } },
      "decoration": {
        "background": { "desktop": { "value": { "color": "#f5f5f5" } } },
        "spacing": { "desktop": { "value": { "padding": { "top": "80px", "bottom": "80px" } } }, "phone": { "value": { "padding": { "top": "40px", "bottom": "40px" } } } }
      }
    } }, "children": [
    { "name": "divi/row", "attrs": {}, "children": [
      { "name": "divi/column", "attrs": {}, "children": [
        { "name": "divi/text", "attrs": {
            "content": { "innerContent": { "desktop": { "value": "<p>Centered, rounded, with a class.</p>" } } },
            "module": {
              "advanced": {
                "text": { "text": { "desktop": { "value": { "orientation": "center" } } } },
                "htmlAttributes": { "desktop": { "value": { "class": "intro-text" } } }
              },
              "decoration": { "border": { "desktop": { "value": { "radius": { "topLeft": "12px", "topRight": "12px", "bottomLeft": "12px", "bottomRight": "12px" } } } } }
            }
          }, "children": [] }
      ] }
    ] }
  ] }
]
```
