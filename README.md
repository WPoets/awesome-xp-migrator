# Awesome XP Migrator

Standalone, one-time migration plugin to move an `awesome-enterprise-wp` site to **Awesome XP**.

## Installation
1. Copy `awesome-xp-migrator/` into `wp-content/plugins/` (or zip the folder and upload via **Plugins → Add New → Upload Plugin**).
2. Ensure **Awesome XP** is active, then activate **Awesome XP Migrator**.
3. Open **Awesome Enterprise → XP Migration** (or click **Migration Wizard** on the Plugins screen).

## 7-Step Checklist
1. **Pre-Flight & `awesome-css` Check**: Verify `awesome-css` app registration and load/paste `site-skin` `settings.json`.
2. **Generate Core Tokens**: Convert hex/spacing/type settings into full 50–950 HSL ramps and save to `awesome_core` → `tokens`.
3. **Legacy CSS Wrapper**: Generate `@layer legacy` compatibility rules mapping old `site-skin` classes to `--awx-*` tokens.
4. **Map `acf/` to `dgb/` Blocks**: Discover ACF Pro field groups, `gt_block.*` `service_handler` templates, and post usage; map 1-to-1 or consolidate with extra parameters.
5. **Create New `dgb/` Blocks**: Scaffold and publish `aw_gb_blocks` SFC posts (preserving legacy `gt_block.*` templates and ACF field `help` text).
6. **Identify Pages with `acf/` Blocks**: Scan pages, posts, CPTs, and patterns.
7. **Replace `acf/` with `dgb/` Blocks**: Preview dry-run diffs, migrate content (with `_awx_pre_migration_content` backup), and roll back per post if needed.

## Cleanup After Migration
Once all pages are verified, **deactivate and delete `awesome-xp-migrator`**. Awesome XP core continues serving `awesome_core/tokens`, `aw_gb_blocks`, `/awx/v1/posts`, and `awx_migration_legacy_css`.
