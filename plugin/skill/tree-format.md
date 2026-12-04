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

## Backgrounds (section, row, column)

Every module (section, row, column and content modules) has the same background options at `module.decoration.background.desktop.value`. They can be combined; the keys below go next to `color` in that one object.

| What | Key (inside `…background.desktop.value`) | Value |
| --- | --- | --- |
| Color | `color` | `"#101010"` or a global color token |
| Image | `image` | `{"url": "<url>", "size": "cover", "position": "center", "repeat": "no-repeat"}`. `size`: `cover`, `contain`, `auto`, `stretch`. `position`: `center`, `left top`, `center top`, `right bottom`… `repeat`: `no-repeat`, `repeat`, `repeat-x`, `repeat-y`. Upload the image first (`upload-media`) and use its `url` |
| Gradient | `gradient` | `{"enabled": "on", "type": "linear", "direction": "180deg", "stops": [{"position": "0", "color": "#1a1a2e"}, {"position": "100", "color": "#16213e"}]}`. Optional `length`: a size with its unit, default `"100%"`; its unit is the unit of the stop positions (`"300px"` makes `"position": "100"` mean 100px). `type`: `linear`, `circular`, `elliptical`, `conic` (the radial ones also take `directionRadial`: `center`, `top`, `left bottom`…) |
| Gradient over an image | `gradient.overlaysImage` | `"on"` draws the gradient **above** the image (a dark overlay for readable text); default `"off"` puts it below |
| Video (section) | `video` | `{"mp4": "<url>", "webm": "<url>"}`; give both formats when you have them |

**Gradient stops are strict.** Each stop is `{"position": "<plain number>", "color": "<css color>"}`: `position` is a string such as `"0"`, `"50"` or `"100"` **without a unit** (the unit comes from `gradient.length`, which is `100%` unless you change it), and there must be at least two stops. A stop like `"position": "0%"` makes Divi drop the whole gradient and write broken CSS (`background-image:url(…),!important`) that also hides the background image, so `create-content` / `update-content` refuse it with an error that shows the expected shape and save nothing. A gradient with `"enabled": "off"` is not checked.

Video notes: Divi has no poster option; the background `image` of the same module is the still picture people see where the video cannot play, so set both. `upload-media` takes images only: use a video file that is already in the media library or hosted elsewhere, and ask the person for its URL if you do not have it.

Color on a section, a row and a column (the row and column colors paint only their own box):

```json tree
[
  { "name": "divi/section", "attrs": { "module": { "decoration": { "background": { "desktop": { "value": { "color": "#f5f5f5" } } } } } }, "children": [
    { "name": "divi/row", "attrs": { "module": { "decoration": { "background": { "desktop": { "value": { "color": "#ffffff" } } } } } }, "children": [
      { "name": "divi/column", "attrs": { "module": { "decoration": { "background": { "desktop": { "value": { "color": "#e8eef7" } } } } } }, "children": [
        { "name": "divi/heading", "attrs": {
            "title": { "innerContent": { "desktop": { "value": "Colors on three levels" } } },
            "module": { "advanced": { "text": { "text": { "desktop": { "value": { "orientation": "center" } } } } } }
          }, "children": [] }
      ] }
    ] }
  ] }
]
```

Image (uploaded image, covers the section, centered):

```json tree
[
  { "name": "divi/section", "attrs": { "module": { "decoration": { "background": { "desktop": { "value": {
      "color": "#101010",
      "image": { "url": "https://example.com/wp-content/uploads/hero.jpg", "size": "cover", "position": "center", "repeat": "no-repeat" }
    } } } } } }, "children": [
    { "name": "divi/row", "attrs": {}, "children": [
      { "name": "divi/column", "attrs": {}, "children": [
        { "name": "divi/heading", "attrs": {
            "title": { "innerContent": { "desktop": { "value": "Image background" } }, "decoration": { "font": { "font": { "desktop": { "value": { "color": "#ffffff" } } } } } }
          }, "children": [] }
      ] }
    ] }
  ] }
]
```

Gradient only (top to bottom, two stops):

```json tree
[
  { "name": "divi/section", "attrs": { "module": { "decoration": { "background": { "desktop": { "value": {
      "gradient": { "enabled": "on", "type": "linear", "direction": "180deg", "stops": [ { "position": "0", "color": "#1a1a2e" }, { "position": "100", "color": "#16213e" } ] }
    } } } } } }, "children": [
    { "name": "divi/row", "attrs": {}, "children": [
      { "name": "divi/column", "attrs": {}, "children": [
        { "name": "divi/heading", "attrs": {
            "title": { "innerContent": { "desktop": { "value": "Gradient background" } } }
          }, "children": [] }
      ] }
    ] }
  ] }
]
```

Image with a dark gradient above it (the usual hero overlay; the heading is white):

```json tree
[
  { "name": "divi/section", "attrs": { "module": { "decoration": { "background": { "desktop": { "value": {
      "image": { "url": "https://example.com/wp-content/uploads/hero.jpg", "size": "cover", "position": "center", "repeat": "no-repeat" },
      "gradient": { "enabled": "on", "type": "linear", "direction": "180deg", "overlaysImage": "on", "stops": [ { "position": "0", "color": "rgba(0,0,0,0.6)" }, { "position": "100", "color": "rgba(0,0,0,0.8)" } ] }
    } } } } } }, "children": [
    { "name": "divi/row", "attrs": {}, "children": [
      { "name": "divi/column", "attrs": {}, "children": [
        { "name": "divi/heading", "attrs": {
            "title": { "innerContent": { "desktop": { "value": "Readable text over a photo" } }, "decoration": { "font": { "font": { "desktop": { "value": { "color": "#ffffff" } } } } } }
          }, "children": [] }
      ] }
    ] }
  ] }
]
```

Video (mp4 + webm, with the image as the still fallback):

```json tree
[
  { "name": "divi/section", "attrs": { "module": { "decoration": { "background": { "desktop": { "value": {
      "image": { "url": "https://example.com/wp-content/uploads/hero-still.jpg", "size": "cover", "position": "center", "repeat": "no-repeat" },
      "video": { "mp4": "https://example.com/wp-content/uploads/hero.mp4", "webm": "https://example.com/wp-content/uploads/hero.webm" }
    } } } } } }, "children": [
    { "name": "divi/row", "attrs": {}, "children": [
      { "name": "divi/column", "attrs": {}, "children": [
        { "name": "divi/heading", "attrs": {
            "title": { "innerContent": { "desktop": { "value": "Video background" } }, "decoration": { "font": { "font": { "desktop": { "value": { "color": "#ffffff" } } } } } }
          }, "children": [] }
      ] }
    ] }
  ] }
]
```
