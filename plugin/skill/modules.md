# Modules

> Verified attribute paths and copyable examples for text, heading, button, image, blurb, cta, testimonial, pricing tables, accordion, contact form, divider and icon.

Paths are relative to `attrs`; every one ends in `.<breakpoint>.value` (shown as `.desktop.value`). Content modules go inside `divi/section > divi/row > divi/column`; the examples below show one column each, for brevity use the layouts from `tree-format` for more. For any other module call `nexoforge-get-module-schema`.

All modules also accept the common options in `tree-format` (`module.decoration.background`, `.spacing`, `.border`, `module.advanced.htmlAttributes`, …).

## divi/text

| Content | Path |
| --- | --- |
| Body (HTML) | `content.innerContent.desktop.value` |
| Font family (by name, see `design-system`) | `content.decoration.bodyFont.body.font.desktop.value.family` |

Allowed HTML: `p, h1–h6, a, strong, em, ul, ol, li, br, span, img, blockquote`. Scripts, iframes, styles and `on*` attributes are stripped.

## divi/heading

| Content | Path |
| --- | --- |
| Text (plain) | `title.innerContent.desktop.value` |
| Level | `title.decoration.font.font.desktop.value.headingLevel` (`h1`–`h6`; use one `h1` per page) |
| Font options | `title.decoration.font.font.desktop.value.{size, color, textAlign, weight, lineHeight, letterSpacing, family}` |

## divi/button

| Content | Path |
| --- | --- |
| Label | `button.innerContent.desktop.value.text` |
| Link | `button.innerContent.desktop.value.linkUrl` (`https://…`, `/relative`, `#anchor`, `mailto:`, `tel:`) |
| Open in new tab | `button.innerContent.desktop.value.linkTarget` = `"on"` |
| Background (+ hover) | `button.decoration.background.desktop.value.color` (`.desktop.hover.color`) |
| Label font | `button.decoration.font.font.desktop.value.{color, size, weight}` |
| Hide the arrow icon | `button.decoration.button.desktop.value.icon.enable` = `"off"` |
| Alignment | `button.decoration.sizing.desktop.value.alignment` (`left` \| `center` \| `right`) |

```json tree
[
  { "name": "divi/section", "attrs": {}, "children": [
    { "name": "divi/row", "attrs": {}, "children": [
      { "name": "divi/column", "attrs": {}, "children": [
        { "name": "divi/heading", "attrs": { "title": {
            "innerContent": { "desktop": { "value": "Page title" } },
            "decoration": { "font": { "font": { "desktop": { "value": { "headingLevel": "h1", "size": "48px", "textAlign": "center", "weight": "700" } } } } }
          } }, "children": [] },
        { "name": "divi/text", "attrs": { "content": { "innerContent": { "desktop": { "value": "<p>Intro with a <a href=\"/contact\">link</a>, <strong>bold</strong> and <em>italic</em>.</p><ul><li>One</li><li>Two</li></ul>" } } } }, "children": [] },
        { "name": "divi/button", "attrs": { "button": {
            "innerContent": { "desktop": { "value": { "text": "Contact us", "linkUrl": "/contact", "linkTarget": "off" } } },
            "decoration": {
              "background": { "desktop": { "value": { "color": "#1a1a2e" }, "hover": { "color": "#16213e" } } },
              "font": { "font": { "desktop": { "value": { "color": "#ffffff", "size": "18px" } } } },
              "button": { "desktop": { "value": { "icon": { "enable": "off" } } } },
              "sizing": { "desktop": { "value": { "alignment": "center" } } }
            }
          } }, "children": [] }
      ] }
    ] }
  ] }
]
```

## divi/image

| Content | Path |
| --- | --- |
| Image URL | `image.innerContent.desktop.value.src` (from `nexoforge-upload-media`) |
| Alt text (always set it) | `image.innerContent.desktop.value.alt` |
| Link | `image.innerContent.desktop.value.linkUrl`, `.linkTarget` = `"on"` for a new tab |

```json tree
[
  { "name": "divi/section", "attrs": {}, "children": [
    { "name": "divi/row", "attrs": {}, "children": [
      { "name": "divi/column", "attrs": {}, "children": [
        { "name": "divi/image", "attrs": { "image": { "innerContent": { "desktop": { "value": { "src": "https://example.com/wp-content/uploads/team.jpg", "alt": "The team at the office", "linkUrl": "/about" } } } } }, "children": [] }
      ] }
    ] }
  ] }
]
```

## divi/blurb (icon or image + title + text)

| Content | Path |
| --- | --- |
| Title | `title.innerContent.desktop.value.text`, an object `{"text": "…", "url": "…", "target": "on"}` (`url` and `target` optional). A plain string here renders no title. Default level `h4`; `title.decoration.font.font.desktop.value.headingLevel` |
| Body (HTML) | `content.innerContent.desktop.value` |
| Use an icon | `imageIcon.innerContent.desktop.value` = `{"useIcon":"on","icon":{"unicode":"&#x21;","type":"divi","weight":"400"}}` |
| Use an image | `imageIcon.innerContent.desktop.value` = `{"useIcon":"off","src":"<url>","alt":"<description>"}` (always set `alt`) |
| Icon color | `imageIcon.advanced.color.desktop.value` (defaults to the primary global color) |
| Body text color / font | `content.decoration.bodyFont.body.font.desktop.value.{color, size, family}` (needed on dark backgrounds: the default is dark text) |

`&#x21;` is the Divi icon font's default glyph (the only code verified here); other glyphs need the code from Divi's icon picker, so prefer `src` images or leave the default.

```json tree
[
  { "name": "divi/section", "attrs": {}, "children": [
    { "name": "divi/row", "attrs": {}, "children": [
      { "name": "divi/column", "attrs": {}, "children": [
        { "name": "divi/blurb", "attrs": {
            "title": { "innerContent": { "desktop": { "value": { "text": "Fast delivery" } } } },
            "content": { "innerContent": { "desktop": { "value": "<p>Your order ships within 24 hours.</p>" } } },
            "imageIcon": { "innerContent": { "desktop": { "value": { "useIcon": "on", "icon": { "unicode": "&#x21;", "type": "divi", "weight": "400" } } } } }
          }, "children": [] }
      ] }
    ] }
  ] }
]
```

**Always set `useIcon` explicitly.** Send `"useIcon": "off"` for a Blurb with no icon (with or without an image `src`), and `"useIcon": "on"` plus `icon` for an icon. A Blurb that leaves it out was reported to show Divi's default arrow icon (the `&#x21;` glyph, in the primary color); saying `off` removes the doubt. Title and text only:

```json tree
[
  { "name": "divi/section", "attrs": {}, "children": [
    { "name": "divi/row", "attrs": {}, "children": [
      { "name": "divi/column", "attrs": {}, "children": [
        { "name": "divi/blurb", "attrs": {
            "title": { "innerContent": { "desktop": { "value": { "text": "Plain card" } } } },
            "content": {
              "innerContent": { "desktop": { "value": "<p>Title and text, no icon.</p>" } },
              "decoration": { "bodyFont": { "body": { "font": { "desktop": { "value": { "color": "#444444" } } } } } }
            },
            "imageIcon": { "innerContent": { "desktop": { "value": { "useIcon": "off" } } } }
          }, "children": [] }
      ] }
    ] }
  ] }
]
```

## divi/cta (call to action: title + text + button)

| Content | Path |
| --- | --- |
| Title | `title.innerContent.desktop.value` |
| Body (HTML) | `content.innerContent.desktop.value` |
| Button | `button.innerContent.desktop.value.{text, linkUrl, linkTarget}` |
| Background | `module.decoration.background.desktop.value.color` (default: primary global color) |

```json tree
[
  { "name": "divi/section", "attrs": {}, "children": [
    { "name": "divi/row", "attrs": {}, "children": [
      { "name": "divi/column", "attrs": {}, "children": [
        { "name": "divi/cta", "attrs": {
            "title": { "innerContent": { "desktop": { "value": "Ready to start?" } } },
            "content": { "innerContent": { "desktop": { "value": "<p>Book a free call this week.</p>" } } },
            "button": { "innerContent": { "desktop": { "value": { "text": "Book a call", "linkUrl": "/contact" } } } }
          }, "children": [] }
      ] }
    ] }
  ] }
]
```

## divi/testimonial

| Content | Path |
| --- | --- |
| Quote (HTML) | `content.innerContent.desktop.value` |
| Author | `author.innerContent.desktop.value` |
| Job title | `jobTitle.innerContent.desktop.value` |
| Company (+ link) | `company.innerContent.desktop.value.{text, linkUrl}` |
| Portrait | `portrait.innerContent.desktop.value.src` |

```json tree
[
  { "name": "divi/section", "attrs": {}, "children": [
    { "name": "divi/row", "attrs": {}, "children": [
      { "name": "divi/column", "attrs": {}, "children": [
        { "name": "divi/testimonial", "attrs": {
            "content": { "innerContent": { "desktop": { "value": "<p>They rebuilt our site in a week and sales went up.</p>" } } },
            "author": { "innerContent": { "desktop": { "value": "Ana Torres" } } },
            "jobTitle": { "innerContent": { "desktop": { "value": "Founder" } } },
            "company": { "innerContent": { "desktop": { "value": { "text": "Casa Torres", "linkUrl": "https://example.com" } } } }
          }, "children": [] }
      ] }
    ] }
  ] }
]
```

## divi/pricing-tables > divi/pricing-table

Put one to four `divi/pricing-table` children in a `divi/pricing-tables` parent (the parent has no content of its own).

| Content (per `divi/pricing-table`) | Path |
| --- | --- |
| Title / subtitle | `title.innerContent.desktop.value` / `subtitle.innerContent.desktop.value` |
| Price | `price.innerContent.desktop.value` (e.g. `"29"`) |
| Currency / frequency | `currencyFrequency.innerContent.desktop.value.{currency, per}` (`"$"`, `"month"`) |
| Features | `content.innerContent.desktop.value` = `<ul><li>…</li></ul>` |
| Button | `button.innerContent.desktop.value.{text, linkUrl}` |
| Highlight this plan | `module.advanced.featured.desktop.value` = `"on"` |

```json tree
[
  { "name": "divi/section", "attrs": {}, "children": [
    { "name": "divi/row", "attrs": {}, "children": [
      { "name": "divi/column", "attrs": {}, "children": [
        { "name": "divi/pricing-tables", "attrs": {}, "children": [
          { "name": "divi/pricing-table", "attrs": {
              "title": { "innerContent": { "desktop": { "value": "Starter" } } },
              "subtitle": { "innerContent": { "desktop": { "value": "For individuals" } } },
              "price": { "innerContent": { "desktop": { "value": "19" } } },
              "currencyFrequency": { "innerContent": { "desktop": { "value": { "currency": "$", "per": "month" } } } },
              "content": { "innerContent": { "desktop": { "value": "<ul><li>1 website</li><li>Email support</li></ul>" } } },
              "button": { "innerContent": { "desktop": { "value": { "text": "Choose Starter", "linkUrl": "/signup?plan=starter" } } } }
            }, "children": [] },
          { "name": "divi/pricing-table", "attrs": {
              "module": { "advanced": { "featured": { "desktop": { "value": "on" } } } },
              "title": { "innerContent": { "desktop": { "value": "Pro" } } },
              "subtitle": { "innerContent": { "desktop": { "value": "For teams" } } },
              "price": { "innerContent": { "desktop": { "value": "49" } } },
              "currencyFrequency": { "innerContent": { "desktop": { "value": { "currency": "$", "per": "month" } } } },
              "content": { "innerContent": { "desktop": { "value": "<ul><li>10 websites</li><li>Priority support</li></ul>" } } },
              "button": { "innerContent": { "desktop": { "value": { "text": "Choose Pro", "linkUrl": "/signup?plan=pro" } } } }
            }, "children": [] }
        ] }
      ] }
    ] }
  ] }
]
```

## divi/accordion > divi/accordion-item

| Content (per `divi/accordion-item`) | Path |
| --- | --- |
| Question | `title.innerContent.desktop.value` |
| Answer (HTML) | `content.innerContent.desktop.value` |
| Open on load | `module.advanced.open.desktop.value` = `"on"` (default `"off"`) |

```json tree
[
  { "name": "divi/section", "attrs": {}, "children": [
    { "name": "divi/row", "attrs": {}, "children": [
      { "name": "divi/column", "attrs": {}, "children": [
        { "name": "divi/accordion", "attrs": {}, "children": [
          { "name": "divi/accordion-item", "attrs": { "module": { "advanced": { "open": { "desktop": { "value": "on" } } } },
              "title": { "innerContent": { "desktop": { "value": "How long does it take?" } } },
              "content": { "innerContent": { "desktop": { "value": "<p>Usually two weeks.</p>" } } } }, "children": [] },
          { "name": "divi/accordion-item", "attrs": {
              "title": { "innerContent": { "desktop": { "value": "Can I cancel?" } } },
              "content": { "innerContent": { "desktop": { "value": "<p>Yes, at any time.</p>" } } } }, "children": [] }
        ] }
      ] }
    ] }
  ] }
]
```

## divi/contact-form > divi/contact-field

| Content | Path |
| --- | --- |
| Form title | `title.innerContent.desktop.value` |
| Submit button text | `button.innerContent.desktop.value.text` |
| Recipient (optional; leave out to use Divi's default) | `email.advanced.receiver.desktop.value` |
| Field label (`divi/contact-field`) | `fieldItem.innerContent.desktop.value` |
| Field id (unique, no spaces) | `fieldItem.advanced.id.desktop.value` (`name`, `email`, `message`) |
| Field type | `fieldItem.advanced.type.desktop.value`: `input` \| `email` \| `text` (textarea) \| `checkbox` \| `radio` \| `select` |
| Required | `fieldItem.advanced.required.desktop.value` = `"on"` \| `"off"` |
| Half width | `module.decoration.sizing.desktop.value.flexType` = `"12_24"` (default `"24_24"`) |

```json tree
[
  { "name": "divi/section", "attrs": {}, "children": [
    { "name": "divi/row", "attrs": {}, "children": [
      { "name": "divi/column", "attrs": {}, "children": [
        { "name": "divi/contact-form", "attrs": {
            "title": { "innerContent": { "desktop": { "value": "Write to us" } } },
            "button": { "innerContent": { "desktop": { "value": { "text": "Send" } } } }
          }, "children": [
          { "name": "divi/contact-field", "attrs": {
              "module": { "decoration": { "sizing": { "desktop": { "value": { "flexType": "12_24" } } } } },
              "fieldItem": { "innerContent": { "desktop": { "value": "Name" } }, "advanced": { "id": { "desktop": { "value": "name" } }, "type": { "desktop": { "value": "input" } }, "required": { "desktop": { "value": "on" } } } }
            }, "children": [] },
          { "name": "divi/contact-field", "attrs": {
              "module": { "decoration": { "sizing": { "desktop": { "value": { "flexType": "12_24" } } } } },
              "fieldItem": { "innerContent": { "desktop": { "value": "Email" } }, "advanced": { "id": { "desktop": { "value": "email" } }, "type": { "desktop": { "value": "email" } }, "required": { "desktop": { "value": "on" } } } }
            }, "children": [] },
          { "name": "divi/contact-field", "attrs": {
              "fieldItem": { "innerContent": { "desktop": { "value": "Message" } }, "advanced": { "id": { "desktop": { "value": "message" } }, "type": { "desktop": { "value": "text" } }, "required": { "desktop": { "value": "on" } } } }
            }, "children": [] }
        ] }
      ] }
    ] }
  ] }
]
```

## divi/divider and divi/icon

| Content | Path |
| --- | --- |
| Divider line | `divider.advanced.line.desktop.value.{show, color, style, weight}` (`"on"`, a color, `solid`\|`dashed`\|`dotted`, `"2px"`) |
| Icon glyph | `icon.innerContent.desktop.value` = `{"unicode":"&#x21;","type":"divi","weight":"400"}` |
| Icon color / size / alignment | `icon.advanced.color.desktop.value`, `icon.advanced.size.desktop.value` (`"48px"`), `icon.advanced.align.desktop.value` |

```json tree
[
  { "name": "divi/section", "attrs": {}, "children": [
    { "name": "divi/row", "attrs": {}, "children": [
      { "name": "divi/column", "attrs": {}, "children": [
        { "name": "divi/icon", "attrs": { "icon": {
            "innerContent": { "desktop": { "value": { "unicode": "&#x21;", "type": "divi", "weight": "400" } } },
            "advanced": { "size": { "desktop": { "value": "48px" } }, "align": { "desktop": { "value": "center" } } }
          } }, "children": [] },
        { "name": "divi/divider", "attrs": { "divider": { "advanced": { "line": { "desktop": { "value": { "show": "on", "style": "dashed", "weight": "2px" } } } } } }, "children": [] }
      ] }
    ] }
  ] }
]
```
