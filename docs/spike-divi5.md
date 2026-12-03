# Spike: Divi 5 storage and the WordPress MCP stack

Environment: WordPress 7.1.5, Divi 5.19.1, PHP 8.3 (local Docker stack). Date: 2026-12-02.

## 1. MCP transport: Abilities API + MCP Adapter

| Fact | Evidence |
| --- | --- |
| Abilities API is in core since WP 6.9 (`wp_register_ability`, hook `wp_abilities_api_init`; categories via `wp_register_ability_category` on `wp_abilities_api_categories_init`, category is required) | developer.wordpress.org/apis/abilities-api/ |
| MCP Adapter 0.7.2 (2026-11-19), Composer `wordpress/mcp-adapter`, PHP ≥ 7.4, needs `automattic/jetpack-autoloader ^6` | github.com/WordPress/mcp-adapter `composer.json`, `CHANGELOG.md` |
| Bundling via Composer is "not recommended" because of conflicts; if bundled, use Jetpack Autoloader (picks newest copy) | `docs/getting-started/installation.md` |
| `Requires Plugins: mcp-adapter` is not supported yet | same file, issue #178 |
| Custom server: hook `mcp_adapter_init`, `$adapter->create_server( $id, $rest_namespace, $rest_route, $name, $description, $version, $transports, $error_handler, $observability_handler, $tools, $resources, $prompts, $permission_callback )` | `docs/guides/transport-permissions.md` |
| Permission callback receives `WP_REST_Request`, returns `bool|WP_Error`; header API-key example exists | same file |
| Abilities are private by default; expose with `meta.mcp.public`; MCP name sanitized (`nexoforge/get-page` → `nexoforge-get-page`) | `docs/guides/creating-abilities.md` |

**Decision:** bundle `wordpress/mcp-adapter` with Jetpack Autoloader and expose a dedicated server
(`/wp-json/nexoforge/mcp`). **Open (verify in T5 with a test):** setting the AI user with
`wp_set_current_user()` inside the transport permission callback after the connector key is
validated.

## 2. Divi 5 page content

Divi 5 stores pages as block markup in `post_content`. Verified by creating a page with WP-CLI
and rendering it over HTTP (`et_pb_section_0`, `et_pb_row_0`, `et_pb_text_0` and the text in the HTML):

```html
<!-- wp:divi/placeholder -->
<!-- wp:divi/section {"builderVersion":"5.19.1"} -->
<!-- wp:divi/row {"module":{"advanced":{"columnStructure":{"desktop":{"value":"4_4"}}}},"builderVersion":"5.19.1"} -->
<!-- wp:divi/column {"module":{"advanced":{"type":{"desktop":{"value":"4_4"}}}},"builderVersion":"5.19.1"} -->
<!-- wp:divi/text {"content":{"innerContent":{"desktop":{"value":"<h2>Hola NexoForge</h2>"}}},"builderVersion":"5.19.1"} /-->
<!-- /wp:divi/column -->
<!-- /wp:divi/row -->
<!-- /wp:divi/section -->
<!-- /wp:divi/placeholder -->
```

- Root wrapper `divi/placeholder`; nesting section → row → column → module.
- Attribute values are breakpoint/state keyed: `{"desktop":{"value":…}}` (also `tablet`, `phone`, `hover`).
- Post meta set on the test page: `_et_pb_use_builder=on`, `_et_pb_use_divi_5=on` (both appear in the theme
  source: 47 and 26 references). Whether `_et_pb_use_divi_5` is required was not isolated → check in T7.
- Parse/serialize with core `parse_blocks()` / `serialize_blocks()` (standard block grammar).

## 3. Module schema

- 116 `module.json` files under `includes/builder-5/visual-builder/packages/module-library/src/components/*/module.json`
  (115 modules + shortcode bridge). Each has `name` (`divi/text`), `d4Shortcode`, `title`, `description`,
  `keywords`, `childrenName`, `attributes` (with `styleProps`, selectors, defaults).
- Runtime API: `ET\Builder\Packages\ModuleLibrary\ModuleRegistration::get_module_settings( 'divi/text' )`
  returns a `WP_Block_Type` (verified in WP-CLI); `get_all_core_modules_metadata()` lists all modules.
- Not in `WP_Block_Type_Registry` from WP-CLI (only `divi/layout`, `divi/shortcode-module`) → use
  `ModuleRegistration`, not the core registry.

## 4. Design system storage

| Data | API | Storage |
| --- | --- | --- |
| Global colors | `GlobalData::get_global_colors()` | `et_get_option( 'et_global_data' )['global_colors']` (inside the `et_divi` option) |
| Global variables (fonts, numbers, colors, gradients, images, links, strings) | `GlobalData::get_global_variables()` (returns objects, not arrays) | `et_get_option( 'global_variables' )` |
| Module/group presets | `GlobalPreset::get_data()`, `GlobalPreset::save_data()` | `et_get_option( 'builder_global_presets_d5' )` |
| Legacy D4 colors/fonts | `accent_color`, `heading_font`, `body_font`, … | `et_divi` option |

Namespaces: `ET\Builder\Packages\GlobalData\{GlobalData,GlobalPreset}`. Fresh install: all empty.

## 5. Consequences for NexoForge

1. All Divi access goes through one NexoForge `Divi` gateway class: these `ET\Builder\…` classes are
   internal and change between Divi releases; the gateway guards `class_exists` and is the only
   place to update.
2. Write pages as block markup built from a small tree (`{name, attrs, children}`) and serialized with
   `serialize_blocks()`; validate module names against `ModuleRegistration`.
3. Read tools (T6) use `GlobalData` / `GlobalPreset` / `ModuleRegistration`; writing the design system is Pro (S7).
4. Integration tests run in the Docker stack against the real Divi 5.19.1 theme.
