# Patterns

> Five complete, copyable sections: hero, features grid (3 columns), testimonial, call to action and FAQ.

Each recipe is a valid tree: send it as `tree` (or put several `divi/section` nodes in one list to build a page: hero, features, testimonial, FAQ, CTA). **Replace the placeholder text with copy in the site's language** and the image URLs with real ones from `nexoforge-upload-media`. The colors are the site's global colors; keep them.

## Hero

Primary-colored section, centered h1, intro text and a button. Keep one `h1` per page.

```json tree
[
  { "name": "divi/section", "attrs": { "module": {
      "meta": { "adminLabel": { "desktop": { "value": "Hero" } } },
      "decoration": {
        "background": { "desktop": { "value": { "color": "$variable({\"type\":\"color\",\"value\":{\"name\":\"gcid-primary-color\",\"settings\":{}}})$" } } },
        "spacing": { "desktop": { "value": { "padding": { "top": "120px", "bottom": "120px" } } }, "phone": { "value": { "padding": { "top": "64px", "bottom": "64px" } } } }
      }
    } }, "children": [
    { "name": "divi/row", "attrs": { "module": { "advanced": {
        "columnStructure": { "desktop": { "value": "4_4" } },
        "flexColumnStructure": { "desktop": { "value": "equal-columns_1" } } } } }, "children": [
      { "name": "divi/column", "attrs": { "module": {
          "advanced": { "type": { "desktop": { "value": "4_4" } } },
          "decoration": { "sizing": { "desktop": { "value": { "flexType": "24_24" } } } } } }, "children": [
        { "name": "divi/heading", "attrs": { "title": {
            "innerContent": { "desktop": { "value": "Websites that bring you customers" } },
            "decoration": { "font": { "font": {
              "desktop": { "value": { "headingLevel": "h1", "size": "56px", "color": "#ffffff", "textAlign": "center", "weight": "700" } },
              "phone": { "value": { "size": "34px" } } } } }
          } }, "children": [] },
        { "name": "divi/text", "attrs": {
            "content": { "innerContent": { "desktop": { "value": "<p>We design, build and maintain your site so you can focus on your business.</p>" } } },
            "module": { "advanced": { "text": { "text": { "desktop": { "value": { "orientation": "center" } } } } } }
          }, "children": [] },
        { "name": "divi/button", "attrs": { "button": {
            "innerContent": { "desktop": { "value": { "text": "Get a free quote", "linkUrl": "/contact" } } },
            "decoration": {
              "background": { "desktop": { "value": { "color": "#ffffff" }, "hover": { "color": "#f0f0f0" } } },
              "font": { "font": { "desktop": { "value": { "color": "#1a1a2e", "weight": "600" } } } },
              "button": { "desktop": { "value": { "icon": { "enable": "off" } } } },
              "sizing": { "desktop": { "value": { "alignment": "center" } } }
            }
          } }, "children": [] }
      ] }
    ] }
  ] }
]
```

## Features grid (3 columns)

Section title above three blurbs that stack on phones. The blurb titles are `h3` under the section's `h2` (a Blurb title is `h4` by default, which would skip a level).

```json tree
[
  { "name": "divi/section", "attrs": { "module": {
      "meta": { "adminLabel": { "desktop": { "value": "Features" } } },
      "decoration": { "spacing": { "desktop": { "value": { "padding": { "top": "80px", "bottom": "80px" } } }, "phone": { "value": { "padding": { "top": "48px", "bottom": "48px" } } } } }
    } }, "children": [
    { "name": "divi/row", "attrs": { "module": { "advanced": {
        "columnStructure": { "desktop": { "value": "4_4" } },
        "flexColumnStructure": { "desktop": { "value": "equal-columns_1" } } } } }, "children": [
      { "name": "divi/column", "attrs": { "module": {
          "advanced": { "type": { "desktop": { "value": "4_4" } } },
          "decoration": { "sizing": { "desktop": { "value": { "flexType": "24_24" } } } } } }, "children": [
        { "name": "divi/heading", "attrs": { "title": {
            "innerContent": { "desktop": { "value": "Why choose us" } },
            "decoration": { "font": { "font": { "desktop": { "value": { "headingLevel": "h2", "textAlign": "center" } } } } }
          } }, "children": [] }
      ] }
    ] },
    { "name": "divi/row", "attrs": { "module": {
        "advanced": {
          "columnStructure": { "desktop": { "value": "1_3,1_3,1_3" } },
          "flexColumnStructure": { "desktop": { "value": "equal-columns_3" } } },
        "decoration": { "layout": { "desktop": { "value": { "flexWrap": "nowrap" } }, "phone": { "value": { "flexWrap": "wrap" } } } }
      } }, "children": [
      { "name": "divi/column", "attrs": { "module": {
          "advanced": { "type": { "desktop": { "value": "1_3" } } },
          "decoration": { "sizing": { "desktop": { "value": { "flexType": "8_24" } }, "phone": { "value": { "flexType": "24_24" } } } } } }, "children": [
        { "name": "divi/blurb", "attrs": {
            "title": {
              "innerContent": { "desktop": { "value": { "text": "Fast" } } },
              "decoration": { "font": { "font": { "desktop": { "value": { "headingLevel": "h3" } } } } } },
            "content": { "innerContent": { "desktop": { "value": "<p>Your site live in two weeks.</p>" } } },
            "imageIcon": { "innerContent": { "desktop": { "value": { "useIcon": "on", "icon": { "unicode": "&#x21;", "type": "divi", "weight": "400" } } } } }
          }, "children": [] }
      ] },
      { "name": "divi/column", "attrs": { "module": {
          "advanced": { "type": { "desktop": { "value": "1_3" } } },
          "decoration": { "sizing": { "desktop": { "value": { "flexType": "8_24" } }, "phone": { "value": { "flexType": "24_24" } } } } } }, "children": [
        { "name": "divi/blurb", "attrs": {
            "title": {
              "innerContent": { "desktop": { "value": { "text": "Reliable" } } },
              "decoration": { "font": { "font": { "desktop": { "value": { "headingLevel": "h3" } } } } } },
            "content": { "innerContent": { "desktop": { "value": "<p>Monitoring and backups included.</p>" } } },
            "imageIcon": { "innerContent": { "desktop": { "value": { "useIcon": "on", "icon": { "unicode": "&#x21;", "type": "divi", "weight": "400" } } } } }
          }, "children": [] }
      ] },
      { "name": "divi/column", "attrs": { "module": {
          "advanced": { "type": { "desktop": { "value": "1_3" } } },
          "decoration": { "sizing": { "desktop": { "value": { "flexType": "8_24" } }, "phone": { "value": { "flexType": "24_24" } } } } } }, "children": [
        { "name": "divi/blurb", "attrs": {
            "title": {
              "innerContent": { "desktop": { "value": { "text": "Personal" } } },
              "decoration": { "font": { "font": { "desktop": { "value": { "headingLevel": "h3" } } } } } },
            "content": { "innerContent": { "desktop": { "value": "<p>One contact person, always.</p>" } } },
            "imageIcon": { "innerContent": { "desktop": { "value": { "useIcon": "on", "icon": { "unicode": "&#x21;", "type": "divi", "weight": "400" } } } } }
          }, "children": [] }
      ] }
    ] }
  ] }
]
```

## Testimonial

A light-gray section with one centered testimonial. Add more columns for more quotes (see the grid above).

```json tree
[
  { "name": "divi/section", "attrs": { "module": {
      "meta": { "adminLabel": { "desktop": { "value": "Testimonial" } } },
      "decoration": {
        "background": { "desktop": { "value": { "color": "#f5f5f5" } } },
        "spacing": { "desktop": { "value": { "padding": { "top": "80px", "bottom": "80px" } } }, "phone": { "value": { "padding": { "top": "48px", "bottom": "48px" } } } }
      }
    } }, "children": [
    { "name": "divi/row", "attrs": { "module": { "advanced": {
        "columnStructure": { "desktop": { "value": "4_4" } },
        "flexColumnStructure": { "desktop": { "value": "equal-columns_1" } } } } }, "children": [
      { "name": "divi/column", "attrs": { "module": {
          "advanced": { "type": { "desktop": { "value": "4_4" } } },
          "decoration": { "sizing": { "desktop": { "value": { "flexType": "24_24" } } } } } }, "children": [
        { "name": "divi/testimonial", "attrs": {
            "content": { "innerContent": { "desktop": { "value": "<p>They understood our business from day one. The new site doubled our enquiries.</p>" } } },
            "author": { "innerContent": { "desktop": { "value": "Ana Torres" } } },
            "jobTitle": { "innerContent": { "desktop": { "value": "Founder" } } },
            "company": { "innerContent": { "desktop": { "value": { "text": "Casa Torres" } } } }
          }, "children": [] }
      ] }
    ] }
  ] }
]
```

## Call to action

Secondary-colored band with a heading, one line and a button.

```json tree
[
  { "name": "divi/section", "attrs": { "module": {
      "meta": { "adminLabel": { "desktop": { "value": "Call to action" } } },
      "decoration": {
        "background": { "desktop": { "value": { "color": "$variable({\"type\":\"color\",\"value\":{\"name\":\"gcid-secondary-color\",\"settings\":{}}})$" } } },
        "spacing": { "desktop": { "value": { "padding": { "top": "80px", "bottom": "80px" } } }, "phone": { "value": { "padding": { "top": "48px", "bottom": "48px" } } } }
      }
    } }, "children": [
    { "name": "divi/row", "attrs": { "module": { "advanced": {
        "columnStructure": { "desktop": { "value": "4_4" } },
        "flexColumnStructure": { "desktop": { "value": "equal-columns_1" } } } } }, "children": [
      { "name": "divi/column", "attrs": { "module": {
          "advanced": { "type": { "desktop": { "value": "4_4" } } },
          "decoration": { "sizing": { "desktop": { "value": { "flexType": "24_24" } } } } } }, "children": [
        { "name": "divi/heading", "attrs": { "title": {
            "innerContent": { "desktop": { "value": "Ready to grow your business online?" } },
            "decoration": { "font": { "font": { "desktop": { "value": { "headingLevel": "h2", "color": "#ffffff", "textAlign": "center" } } } } }
          } }, "children": [] },
        { "name": "divi/text", "attrs": {
            "content": { "innerContent": { "desktop": { "value": "<p>Tell us about your project and we reply within one business day.</p>" } } },
            "module": { "advanced": { "text": { "text": { "desktop": { "value": { "orientation": "center" } } } } } }
          }, "children": [] },
        { "name": "divi/button", "attrs": { "button": {
            "innerContent": { "desktop": { "value": { "text": "Contact us", "linkUrl": "/contact" } } },
            "decoration": {
              "background": { "desktop": { "value": { "color": "#ffffff" } } },
              "font": { "font": { "desktop": { "value": { "color": "#1a1a2e", "weight": "600" } } } },
              "button": { "desktop": { "value": { "icon": { "enable": "off" } } } },
              "sizing": { "desktop": { "value": { "alignment": "center" } } }
            }
          } }, "children": [] }
      ] }
    ] }
  ] }
]
```

## FAQ

A title and an accordion; the first answer is open.

```json tree
[
  { "name": "divi/section", "attrs": { "module": {
      "meta": { "adminLabel": { "desktop": { "value": "FAQ" } } },
      "decoration": { "spacing": { "desktop": { "value": { "padding": { "top": "80px", "bottom": "80px" } } }, "phone": { "value": { "padding": { "top": "48px", "bottom": "48px" } } } } }
    } }, "children": [
    { "name": "divi/row", "attrs": { "module": { "advanced": {
        "columnStructure": { "desktop": { "value": "4_4" } },
        "flexColumnStructure": { "desktop": { "value": "equal-columns_1" } } } } }, "children": [
      { "name": "divi/column", "attrs": { "module": {
          "advanced": { "type": { "desktop": { "value": "4_4" } } },
          "decoration": { "sizing": { "desktop": { "value": { "flexType": "24_24" } } } } } }, "children": [
        { "name": "divi/heading", "attrs": { "title": {
            "innerContent": { "desktop": { "value": "Frequently asked questions" } },
            "decoration": { "font": { "font": { "desktop": { "value": { "headingLevel": "h2", "textAlign": "center" } } } } }
          } }, "children": [] },
        { "name": "divi/accordion", "attrs": {}, "children": [
          { "name": "divi/accordion-item", "attrs": { "module": { "advanced": { "open": { "desktop": { "value": "on" } } } },
              "title": { "innerContent": { "desktop": { "value": "How long does a project take?" } } },
              "content": { "innerContent": { "desktop": { "value": "<p>Most sites are ready in two to four weeks.</p>" } } } }, "children": [] },
          { "name": "divi/accordion-item", "attrs": {
              "title": { "innerContent": { "desktop": { "value": "Do you offer maintenance?" } } },
              "content": { "innerContent": { "desktop": { "value": "<p>Yes. Updates, backups and support are included in our plans.</p>" } } } }, "children": [] },
          { "name": "divi/accordion-item", "attrs": {
              "title": { "innerContent": { "desktop": { "value": "Can I edit the site myself?" } } },
              "content": { "innerContent": { "desktop": { "value": "<p>Of course: everything is built with the Divi visual builder.</p>" } } } }, "children": [] }
        ] }
      ] }
    ] }
  ] }
]
```
