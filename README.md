# Awesome XP Migrator

Standalone, one-time migration plugin to move an `awesome-enterprise-wp` site to **Awesome XP**.

## Installation
1. Copy `awesome-xp-migrator/` into `wp-content/plugins/` (or zip the folder and upload via **Plugins → Add New → Upload Plugin**).
2. Ensure **Awesome XP** is active, then activate **Awesome XP Migrator**.
3. Open **Awesome Enterprise → XP Migration** (or click **Migration Wizard** on the Plugins screen).

## 8-Step Checklist
1. **Pre-Flight & `awesome-css` Check**: Verify `awesome-css` app registration and load/paste `site-skin` `settings.json`.
2. **Generate Core Tokens**: Convert hex/spacing/type settings into full 50–950 HSL ramps and save to `awesome_core` → `tokens`.
3. **Legacy CSS Wrapper**: Generate `@layer legacy` compatibility rules mapping old `site-skin` classes to `--awx-*` tokens, FSE full-width `.container` overrides for `dgb/`, single-post, and archive wrappers, and unlayered `.entry-content .font-size-*` overrides.
4. **Map `acf/` to `dgb/` Blocks**: Discover ACF Pro field groups, `gt_block.*` `service_handler` templates, and post usage; map 1-to-1 or consolidate with extra parameters.
5. **Create New `dgb/` Blocks**: Scaffold and publish `aw_gb_blocks` SFC posts (preserving legacy `gt_block.*` templates and ACF field `help` text, inlining delegated ACF services when needed).
6. **Identify Pages with `acf/` Blocks**: Scan pages, posts, CPTs, and patterns.
7. **Replace `acf/` with `dgb/` Blocks**: Preview dry-run diffs, migrate content (with `_awx_pre_migration_content` backup, re-migrate-from-backup, and per-post rollback), coercing ACF repeaters (including nested and digit-suffixed names), `true_false` toggles to booleans, media objects, `post-select`, and `taxonomy-select` values.
8. **Site-Wide Block Audit & Auto-Fix**: Audit all published `aw_gb_blocks` SFCs for migration issues, preview and apply auto-fixes with WordPress revisions and `_awx_pre_fix_sfc_backup` restore support, and surface manual/re-migration findings.

## Regression Verification
Run the standalone PHP CLI linter and regression suite after modifying plugin files:
```bash
php tests/run.php
```

## Cleanup After Migration
Once all pages are verified, **deactivate and delete `awesome-xp-migrator`**. Awesome XP core continues serving `awesome_core/tokens`, `aw_gb_blocks`, `/awx/v1/posts`, and `awx_migration_legacy_css`.

## Changelog

### 1.1.2
- Prevented control-type downgrades when regenerating `dgb/` blocks after page migration (N1/N2): `discover_acf_blocks()` now accepts `$include_backup_schema = true` (used by Step 5 preview) to recover repeaters, nested repeaters, array fields, and `field_*` keys from `_awx_pre_migration_content` without altering live `post_count`/`post_ids`.
- Hardened `generate_dgb_sfc()` to preserve existing `aw_gb_blocks` richer control definitions (`existing_controls`) and infer `row_repeater` (including nested `child_tabs`) and multi `post-select` controls from legacy template loops when ACF metadata is absent.
- Fixed `build_dgb_control_def()` to emit numeric defaults (`default_value` or `0`) for `number` controls instead of `""`.
- Added `control_type_mismatch` audit check covering `text`/`textarea`/`number`/`toggle` controls and single `post-select`/`taxonomy-select` controls looped via `[loop.@...]`, plus non-numeric `number` defaults.
- Restored paragraph breaks for rich-body `textarea` repeater subfields (`content`, `description`, `body`, `year_detail`, `answer`) and ACF `wysiwyg` fields output directly inside `<div>...</div>` by appending `the_content="true"` during migration and Step 8 auto-fix (`wysiwyg_missing_the_content`).
- Auto-stripped uncommented `[path.dump/]` debug tags (`debug_dump_call`, leaving `//**...**//` comments untouched) and deduplicated exact identical `[key]...[/key]` entries inside `[arr.create]` (`duplicate_arr_create_key`).
- Fixed `post_select_legacy_prop` so legacy post properties accessed inside `row_repeater` loops (e.g. `team-page-position-block.card`) report `auto_fixable: false` with a clear subfield replacement hint.
- Broadened FSE full-width CSS overrides in `Migration_Tokens::generate_legacy_css_wrapper()` to un-constrain all direct `wp-block-dgb-*` blocks (including full-bleed sections without `.container`) and `wp-block-monomyth-ae-archive-layout` wrapping `dgb/` blocks or `.content_image_block`.
- Expanded regression assertions in `tests/cases/01_tokens_and_legacy_css.php` and `tests/cases/08_v3_migration_regressions.php`.

### 1.1.1
- Automatically simplified verbose `[aw2.set main="X"][aw2.get Y /][/aw2.set]` wrappers into `[aw2.get Y o.set="X" /]` during migration and Step 8 auto-fix (avoiding captured trailing whitespace and reducing mismatched closing tag risk).
- Updated all 6 local-array tracking and audit checks to recognize `o.set="template.(data|content).<arr>..."` and `set=` alongside `[aw2.set main="..."]`.
- Added `verbose_aw2_set_wrapper` auto-fixable check to `audit_dgb_sfc_detailed()`.
- Updated `tests/cases/04_legacy_render_rewriter.php` and expanded `tests/cases/08_v3_migration_regressions.php`.

### 1.1.0
- Fixed ACF repeater parsing for digit-suffixed repeater names (e.g. `block_1_0_icon`, `block_2_0_city`) and coexisting base/suffixed repeaters.
- Coerced ACF `true_false` / DGB `toggle` values (`"1"`, `"0"`, `""`) to strict booleans at both top level and inside repeaters so Gutenberg saves no longer strip boolean attributes.
- Fixed self-referential `template.data.*` reads inside `[arr.create set="template.data"]`, preserving extra shortcode attributes such as `the_content="true"`.
- Fixed bare DGB media objects passed to `attachment_id="{...}"` (e.g. `[aw2.get attachment_url ...]`) and `[wp.attachment.image id="{...}"]`, while excluding scalar `*_id` controls with integer defaults, and quoted unquoted `<img src=[...]>` attributes.
- Prevented and repaired double-`.url` / `.id` dereferences on locally constructed repeater arrays (`template.data.*` / `template.content.*`) with nesting-safe offset spans.
- Protected locally populated `template.(data|content).<arr>` reader loops from being misclassified as `post-select` loops during rewriting and auditing.
- Expanded `audit_dgb_sfc_detailed()` to detect self-referential `template.data`, duplicate `arr.create` keys, bare `attachment_id`, unquoted `<img src=[...]>`, local-array double dereferences, local-array key mismatches, thumbnail URLs passed as IDs, direct-output `php.*` helpers, `.dump/` debug calls, and fallback `awx-field-*` render templates.
- Made `fix_dgb_sfc()` strictly idempotent by normalizing one wrapper indentation level inside `wp.wrapper_attributes`.
- Updated Legacy CSS Wrapper to un-constrain `wp-block-monomyth-ae-content-layout:has(.container)` and `wp-block-monomyth-ae-archive-layout:has(.container)`, and to emit unlayered `.entry-content .font-size-*` overrides.
- Added regression suite `tests/cases/08_v3_migration_regressions.php` and expanded `tests/cases/01_tokens_and_legacy_css.php`.

### 1.0.0
- Initial release with 8-step migration wizard, backup/restore, cache purge, delegated ACF service inlining, media hydration, and site-wide block auditor.
