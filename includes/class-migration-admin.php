<?php
/**
 * Awesome XP Migration — Checklist-Driven WP Admin Wizard UI
 *
 * Renders `?page=awx-migration` with a 7-step interactive checklist,
 * user inputs, live previews, dry-run diffs, and persisted progress.
 *
 * @package AwesomeXP
 * @subpackage Migration
 */

namespace aw2\migration;

if (!defined('ABSPATH')) {
    exit;
}

class Migration_Admin
{
    public const OPTION_KEY = 'awx_migration_state';

    public static function get_steps_meta(): array
    {
        return [
            1 => ['title' => 'Pre-Flight & awesome-css Check',   'desc' => 'Verify awesome-css app & load site-skin settings.json'],
            2 => ['title' => 'Generate Core Tokens',             'desc' => 'Convert site-skin config to HSL ramps & awesome_core/tokens'],
            3 => ['title' => 'Legacy CSS Wrapper',               'desc' => 'Generate @layer legacy wrapper for old site-skin classes'],
            4 => ['title' => 'Map acf/ to dgb/ Blocks',          'desc' => '1-to-1 or consolidated mapping with extra parameters'],
            5 => ['title' => 'Create New dgb/ Blocks',           'desc' => 'Scaffold & publish aw_gb_blocks SFC posts'],
            6 => ['title' => 'Identify Pages with acf/ Blocks',  'desc' => 'Scan pages, posts, and patterns using acf/ blocks'],
            7 => ['title' => 'Replace acf/ with dgb/ Blocks',    'desc' => 'Dry-run diff, migrate content, or rollback'],
            8 => ['title' => 'Site-Wide Block Auditor & Fixer',  'desc' => 'Audit all dgb/ blocks, view suggestions & apply fixes safely'],
        ];
    }

    public static function get_state(): array
    {
        $defaults = [
            'completed_steps' => [],
            'current_step'    => 1,
            'settings_json'   => '',
            'tokens_sfc'      => '',
            'legacy_css'      => '',
            'block_mappings'  => [],
        ];
        $saved = get_option(self::OPTION_KEY, []);
        return is_array($saved) ? array_merge($defaults, $saved) : $defaults;
    }

    public static function render_page(): void
    {
        if (!current_user_can('manage_awesome_enterprise') && !current_user_can('manage_options')) {
            wp_die('You do not have permission to access Awesome XP Migration.');
        }

        $state = self::get_state();
        $steps = self::get_steps_meta();
        $css_check = Migration_Tokens::check_awesome_css_app();
        $skin_detect = Migration_Tokens::detect_site_skin_settings();
        $nonce = wp_create_nonce('awx_migration_nonce');

        $public_pts = function_exists('get_post_types') ? array_values(get_post_types(['public' => true], 'names')) : ['page', 'post'];
        $public_pts = array_values(array_diff($public_pts, ['attachment']));
        if (!in_array('wp_block', $public_pts, true)) {
            $public_pts[] = 'wp_block';
        }
        $default_post_types_csv = implode(',', $public_pts);

        // Pre-populate settings_json from live site-skin if empty
        $settings_json = $state['settings_json'];
        if ($settings_json === '' && $skin_detect['found']) {
            $settings_json = wp_json_encode($skin_detect['settings'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        }

        ?>
        <div class="wrap awx-mig-wrap">
            <h1>Awesome Enterprise → Awesome XP Migration</h1>
            <p class="description">Systematic, checklist-driven migration wizard. Progress is saved automatically.</p>

            <div class="awx-mig-layout">
                <!-- Left Checklist Sidebar -->
                <aside class="awx-mig-sidebar">
                    <h3>Migration Checklist</h3>
                    <ul class="awx-mig-checklist" id="awx-mig-checklist">
                        <?php foreach ($steps as $num => $meta) :
                            $is_done = in_array($num, $state['completed_steps'], true);
                            $is_active = ((int) $state['current_step'] === $num);
                            $cls = $is_active ? 'is-active' : '';
                            if ($is_done) {
                                $cls .= ' is-done';
                            }
                            ?>
                            <li class="awx-step-item <?php echo esc_attr($cls); ?>" data-step="<?php echo (int) $num; ?>">
                                <span class="awx-step-badge"><?php echo $is_done ? '✓' : (int) $num; ?></span>
                                <div class="awx-step-text">
                                    <strong><?php echo esc_html($meta['title']); ?></strong>
                                    <small><?php echo esc_html($meta['desc']); ?></small>
                                </div>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                    <div class="awx-mig-sidebar-actions">
                        <button type="button" class="button button-secondary" id="awx-mig-purge-cache">Purge Block &amp; Global Cache</button>
                        <button type="button" class="button" id="awx-mig-reset-state">Reset Checklist</button>
                    </div>
                </aside>

                <!-- Main Wizard Panels -->
                <main class="awx-mig-main">
                    <div id="awx-mig-notice" class="notice" style="display:none;"><p></p></div>

                    <!-- STEP 1: Pre-Flight & awesome-css -->
                    <section class="awx-mig-panel" data-step="1">
                        <h2>1. Pre-Flight &amp; <code>awesome-css</code> App Check</h2>
                        <div class="awx-card">
                            <h3>1A. <code>awesome-css</code> App Status</h3>
                            <?php if ($css_check['registered']) : ?>
                                <p class="awx-status-ok">✓ <strong>awesome-css</strong> app is registered (Post #<?php echo (int) $css_check['post_id']; ?>).</p>
                            <?php else : ?>
                                <p class="awx-status-warn">⚠ <strong>awesome-css</strong> app is NOT registered yet.</p>
                                <p>Please register/import the <code>awesome-css</code> app first via <a href="<?php echo esc_url(admin_url('edit.php?post_type=aw2_app')); ?>">Awesome Enterprise → Apps</a> or <a href="<?php echo esc_url(admin_url('tools.php?page=awesome-app-import-export')); ?>">Import Apps</a>, then click Re-check.</p>
                            <?php endif; ?>
                            <button type="button" class="button" id="awx-recheck-preflight">Re-check Environment</button>
                        </div>

                        <div class="awx-card">
                            <h3>1B. Legacy <code>site-skin</code> Config (<code>settings.json</code>)</h3>
                            <?php if ($skin_detect['found']) : ?>
                                <p class="awx-status-ok">✓ Detected settings from: <code><?php echo esc_html($skin_detect['source']); ?></code></p>
                            <?php else : ?>
                                <p class="awx-status-info">No active <code>site-skin</code> config detected in DB. Paste your exported <code>settings.json</code> below:</p>
                            <?php endif; ?>
                            <textarea id="awx-settings-json" rows="8" class="large-text code" placeholder='{"brand-primary":"#8A068A", ...}'><?php echo esc_textarea($settings_json); ?></textarea>
                            <p class="submit">
                                <button type="button" class="button button-primary" id="awx-save-step-1">Save Settings &amp; Continue to Step 2 →</button>
                            </p>
                        </div>
                    </section>

                    <!-- STEP 2: Generate Tokens -->
                    <section class="awx-mig-panel" data-step="2" style="display:none;">
                        <h2>2. Generate Awesome Core Tokens</h2>
                        <div class="awx-card">
                            <p>Generates full 50–950 HSL primitive ramps, light/dark semantic roles, fluid typography, and spacing tokens from your <code>site-skin</code> settings.</p>
                            <div class="awx-grid-3">
                                <label>Brand A (Primary Hex)<br><input type="text" id="awx-tok-brand-a" class="regular-text" placeholder="#8A068A"></label>
                                <label>Brand B (Secondary Hex)<br><input type="text" id="awx-tok-brand-b" class="regular-text" placeholder="#296096"></label>
                                <label>Brand C (Accent Hex)<br><input type="text" id="awx-tok-brand-c" class="regular-text" placeholder="#3BA80D"></label>
                            </div>
                            <p>
                                <button type="button" class="button" id="awx-preview-tokens">Generate / Preview Tokens</button>
                            </p>
                            <div id="awx-token-swatches" class="awx-swatches"></div>
                            <label><strong>Generated <code>awesome_core/tokens</code> SFC:</strong></label>
                            <textarea id="awx-tokens-sfc" rows="12" class="large-text code"><?php echo esc_textarea($state['tokens_sfc']); ?></textarea>
                            <p class="submit">
                                <button type="button" class="button button-primary" id="awx-save-tokens-core">Save to Awesome Core → <code>tokens</code> &amp; Complete Step 2</button>
                            </p>
                        </div>
                    </section>

                    <!-- STEP 3: Legacy CSS Wrapper -->
                    <section class="awx-mig-panel" data-step="3" style="display:none;">
                        <h2>3. Legacy <code>site-skin</code> CSS Wrapper</h2>
                        <div class="awx-card">
                            <p>Creates a <code>@layer legacy</code> compatibility stylesheet mapping old classes (<code>.brand-primary</code>, <code>.gray-darker</code>, <code>.gap-1..10</code>, <code>.pad-1..10</code>, <code>.font-size-*</code>, <code>.br-*</code>) to <code>--awx-*</code> tokens so existing blocks keep styling.</p>
                            <p><button type="button" class="button" id="awx-generate-legacy-css">Generate Legacy CSS Wrapper</button></p>
                            <textarea id="awx-legacy-css" rows="12" class="large-text code"><?php echo esc_textarea($state['legacy_css']); ?></textarea>
                            <p class="submit">
                                <button type="button" class="button button-primary" id="awx-save-legacy-css">Save &amp; Enqueue Legacy CSS Wrapper (Complete Step 3)</button>
                            </p>
                        </div>
                    </section>

                    <!-- STEP 4: ACF Block Inventory & Mapping -->
                    <section class="awx-mig-panel" data-step="4" style="display:none;">
                        <h2>4. <code>acf/</code> Block Inventory &amp; <code>dgb/</code> Mapping</h2>
                        <div class="awx-card">
                            <p>Scan registered <code>acf/</code> blocks and post content. Map each <code>acf/</code> block 1-to-1 to a <code>dgb/</code> block (or point multiple <code>acf/</code> blocks to the same <code>dgb/</code> slug with extra variant parameters to consolidate).</p>
                            <p><button type="button" class="button button-secondary" id="awx-scan-acf-blocks">Scan Site for <code>acf/</code> Blocks</button></p>
                            <div id="awx-acf-mapping-container"></div>
                            <p class="submit">
                                <button type="button" class="button button-primary" id="awx-save-block-mappings">Save Block Mappings &amp; Continue to Step 5 →</button>
                            </p>
                        </div>
                    </section>

                    <!-- STEP 5: Create New dgb/ Blocks -->
                    <?php $step5_done = in_array(5, $state['completed_steps'], true); ?>
                    <section class="awx-mig-panel" data-step="5" style="display:none;">
                        <h2>5. Generate &amp; Publish New <code>dgb/</code> Blocks</h2>
                        <div class="awx-card">
                            <p>Preview and create the Single-File Component (SFC) posts in <code>aw_gb_blocks</code> based on your Step 4 mappings.</p>
                            <p>
                                <button type="button" class="button" id="awx-preview-dgb-sfcs">Generate SFC Previews</button>
                                <button type="button" class="button button-primary" id="awx-create-all-dgb">Create / Update All <code>dgb/</code> Blocks</button>
                                <button type="button" class="button" id="awx-audit-saved-dgb">Audit All Saved <code>dgb/</code> Blocks</button>
                                <button type="button" class="button button-primary awx-goto-step-6" style="<?php echo $step5_done ? '' : 'display:none;'; ?>">Continue to Step 6: Identify Pages →</button>
                            </p>
                            <div id="awx-dgb-audit-results"></div>
                            <div id="awx-dgb-preview-list"></div>
                            <div id="awx-step5-next-bar" style="display:<?php echo $step5_done ? 'flex' : 'none'; ?>; margin-top:14px; padding-top:12px; border-top:1px solid #dcdcde; justify-content:space-between; align-items:center;">
                                <span id="awx-step5-summary" class="description"><?php echo $step5_done ? 'Step 5 completed — dgb/ blocks are ready.' : ''; ?></span>
                                <button type="button" class="button button-primary awx-goto-step-6">Continue to Step 6: Identify Pages →</button>
                            </div>
                        </div>
                    </section>

                    <!-- STEP 6: Identify Pages with acf/ Blocks -->
                    <section class="awx-mig-panel" data-step="6" style="display:none;">
                        <h2>6. Identify Pages Using <code>acf/</code> Blocks</h2>
                        <div class="awx-card">
                            <p>
                                Post types to scan:
                                <input type="text" id="awx-scan-post-types" value="<?php echo esc_attr($default_post_types_csv); ?>" class="regular-text">
                                <button type="button" class="button button-primary" id="awx-scan-pages">Scan Pages</button>
                            </p>
                            <div id="awx-pages-list-container"></div>
                            <div id="awx-step6-next-bar" style="display:none; margin-top:14px; padding-top:12px; border-top:1px solid #dcdcde; justify-content:space-between; align-items:center;">
                                <span id="awx-step6-count" class="description"></span>
                                <button type="button" class="button button-primary" id="awx-goto-step-7">Continue to Step 7: Replace Blocks →</button>
                            </div>
                        </div>
                    </section>

                    <!-- STEP 7: Replace acf/ with dgb/ Blocks -->
                    <section class="awx-mig-panel" data-step="7" style="display:none;">
                        <h2>7. Replace <code>acf/</code> Blocks with <code>dgb/</code> Blocks</h2>
                        <div class="awx-card">
                            <p id="awx-step7-selection-summary" class="awx-status-info">No pages scanned yet. <a href="#" id="awx-back-to-step-6">Go to Step 6 to scan and select pages</a>.</p>
                            <p>Run a <strong>Dry-Run Diff</strong> to verify attribute mapping, then execute migration (automatic backup saved in <code>_awx_pre_migration_content</code>).</p>
                            <p class="awx-step7-actions">
                                <button type="button" class="button" id="awx-btn-back-step-6">← Change Page Selection</button>
                                <button type="button" class="button" id="awx-dry-run-selected">Dry-Run Selected Pages</button>
                                <button type="button" class="button button-primary" id="awx-migrate-selected">Migrate Selected Pages</button>
                                <span id="awx-step7-progress" style="display:none; align-items:center; gap:6px; margin-left:8px;">
                                    <span class="spinner is-active" style="float:none; margin:0;"></span>
                                    <span id="awx-step7-progress-text" class="description"></span>
                                </span>
                            </p>
                            <div id="awx-migration-results"></div>
                        </div>

                        <div class="awx-card" id="awx-step7-backups-card">
                            <h3>Restore or Re-Migrate from Saved ACF Backups</h3>
                            <p>Migrated pages keep their original <code>acf/</code> blocks in <code>_awx_pre_migration_content</code>. After fixing migration code or mappings, you can <strong>Re-Migrate from ACF Backup</strong> directly (preserving the original ACF backup) or <strong>Restore to ACF</strong> to revert the page back to <code>acf/</code> blocks.</p>
                            <p class="awx-step7-actions">
                                <button type="button" class="button" id="awx-refresh-backups">Refresh Backed-Up Pages</button>
                                <button type="button" class="button" id="awx-restore-selected-backups">Restore Selected to ACF</button>
                                <button type="button" class="button" id="awx-dry-run-backups">Dry-Run from ACF Backup</button>
                                <button type="button" class="button button-primary" id="awx-remigrate-backups">Re-Migrate from ACF Backup → DGB</button>
                            </p>
                            <div id="awx-step7-backups-list"><p class="description">Loading backed-up pages...</p></div>
                            <div style="margin-top:14px; padding-top:12px; border-top:1px solid #dcdcde; display:flex; justify-content:flex-end;">
                                <button type="button" class="button button-primary" id="awx-goto-step-8">Continue to Step 8: Site-Wide Block Auditor →</button>
                            </div>
                        </div>
                    </section>

                    <!-- STEP 8: Site-Wide Block Auditor & Fixer -->
                    <section class="awx-mig-panel" data-step="8" style="display:none;">
                        <h2>8. Site-Wide <code>dgb/</code> Block Auditor &amp; Fixer</h2>
                        <div class="awx-card" id="awx-step8-auditor-card">
                            <p>Scan all published <code>aw_gb_blocks</code> posts across the site in one click, inspect detected issues and fix suggestions, and apply fixes safely (each fix creates a WordPress revision and saves a pre-fix snapshot in <code>_awx_pre_fix_sfc_backup</code>).</p>
                            <p style="display:flex; flex-wrap:wrap; align-items:center; gap:8px;">
                                <button type="button" class="button button-primary" id="awx-run-step8-audit">Run Site-Wide Block Audit</button>
                                <button type="button" class="button" id="awx-apply-all-fixes" disabled>Apply All Auto-Fixable Issues</button>
                                <label style="margin-left:8px;"><input type="checkbox" id="awx-step8-only-issues" checked> Show only blocks with issues or backups</label>
                                <span id="awx-step8-progress" style="display:none; align-items:center; gap:6px; margin-left:8px;">
                                    <span class="spinner is-active" style="float:none; margin:0;"></span>
                                    <span id="awx-step8-progress-text" class="description"></span>
                                </span>
                            </p>
                            <div id="awx-step8-summary"></div>
                            <div id="awx-step8-results"></div>
                        </div>
                    </section>
                </main>
            </div>
        </div>

        <style>
            .awx-mig-layout { display: grid; grid-template-columns: 280px 1fr; gap: 20px; margin-top: 16px; align-items: start; }
            .awx-mig-sidebar { background: #fff; border: 1px solid #dcdcde; border-radius: 6px; padding: 14px; }
            .awx-mig-sidebar-actions { display: flex; flex-direction: column; gap: 8px; margin-top: 12px; padding-top: 12px; border-top: 1px solid #dcdcde; }
            .awx-mig-checklist { list-style: none; margin: 0; padding: 0; }
            .awx-step-item { display: flex; gap: 10px; padding: 10px; border-radius: 4px; cursor: pointer; margin-bottom: 6px; border: 1px solid transparent; }
            .awx-step-item:hover { background: #f6f7f7; }
            .awx-step-item.is-active { background: #f0f6fc; border-color: #2271b1; }
            .awx-step-badge { width: 24px; height: 24px; border-radius: 50%; background: #dcdcde; color: #1d2327; display: inline-flex; align-items: center; justify-content: center; font-weight: 600; flex-shrink: 0; }
            .awx-step-item.is-active .awx-step-badge { background: #2271b1; color: #fff; }
            .awx-step-item.is-done .awx-step-badge { background: #00a32a; color: #fff; }
            .awx-step-text small { display: block; color: #646970; line-height: 1.3; margin-top: 2px; }
            .awx-card { background: #fff; border: 1px solid #dcdcde; border-radius: 6px; padding: 16px 20px; margin-bottom: 16px; }
            .awx-grid-3 { display: grid; grid-template-columns: repeat(3, 1fr); gap: 12px; margin: 12px 0; }
            .awx-status-ok { color: #007017; }
            .awx-status-warn { color: #b32d2e; }
            .awx-swatches { display: flex; flex-direction: column; gap: 8px; margin: 12px 0; }
            .awx-swatch-row { display: flex; align-items: center; gap: 4px; }
            .awx-swatch-row strong { width: 80px; font-size: 12px; }
            .awx-swatch { width: 32px; height: 26px; border-radius: 3px; border: 1px solid rgba(0,0,0,.1); display: inline-flex; align-items: center; justify-content: center; font-size: 9px; color: #fff; text-shadow: 0 1px 2px rgba(0,0,0,.6); }
            .awx-diff-box { background: #f6f7f7; border: 1px solid #dcdcde; padding: 10px; margin-top: 8px; max-height: 260px; overflow: auto; font-family: monospace; font-size: 12px; white-space: pre-wrap; }
            .awx-map-table { width: 100%; border-collapse: collapse; margin-top: 10px; }
            .awx-map-table th, .awx-map-table td { border: 1px solid #dcdcde; padding: 8px; text-align: left; vertical-align: top; }
            .awx-map-table th { background: #f6f7f7; }
        </style>

        <script>
        (function($){
            const NONCE = <?php echo wp_json_encode($nonce); ?>;
            let state = <?php echo wp_json_encode($state); ?>;
            let discoveredBlocks = {};
            let scannedPages = [];
            let backedUpPages = [];

            function showNotice(msg, type = 'success') {
                const $n = $('#awx-mig-notice');
                $n.removeClass('notice-success notice-error notice-warning notice-info').addClass('notice-' + type).show();
                $n.find('p').text(msg);
            }

            function escHtml(str) {
                return $('<div>').text(String(str ?? '')).html();
            }

            function goToStep(step) {
                $('.awx-mig-panel').hide();
                $('.awx-mig-panel[data-step="' + step + '"]').show();
                $('.awx-step-item').removeClass('is-active');
                $('.awx-step-item[data-step="' + step + '"]').addClass('is-active');
                state.current_step = step;
                if (parseInt(step, 10) === 7) {
                    loadBackedUpPages();
                }
            }

            function markStepDone(step) {
                const $item = $('.awx-step-item[data-step="' + step + '"]');
                $item.addClass('is-done').find('.awx-step-badge').text('✓');
            }

            function ajax(action, data, cb) {
                $.post(ajaxurl, Object.assign({ action: action, nonce: NONCE }, data), function(res){
                    if (res && res.success) {
                        cb(res.data);
                    } else {
                        showNotice((res && res.data && res.data.message) ? res.data.message : 'Request failed.', 'error');
                    }
                });
            }

            // Initialize active step & prefill brand colors from settings_json
            goToStep(state.current_step || 1);
            try {
                const parsed = JSON.parse($('#awx-settings-json').val() || '{}');
                if (parsed['brand-primary']) $('#awx-tok-brand-a').val(parsed['brand-primary']);
                if (parsed['brand-secondary']) $('#awx-tok-brand-b').val(parsed['brand-secondary']);
                if (parsed['brand-third']) $('#awx-tok-brand-c').val(parsed['brand-third']);
            } catch(e) {}

            // Sidebar navigation
            $('#awx-mig-checklist').on('click', '.awx-step-item', function(){
                goToStep(parseInt($(this).data('step'), 10));
            });

            // Purge Block & Global Cache
            $('#awx-mig-purge-cache').on('click', function(){
                const $btn = $(this);
                const orig = $btn.text();
                $btn.prop('disabled', true).text('Purging Caches...');
                $.post(ajaxurl, { action: 'awx_mig_purge_caches', nonce: NONCE }, function(res){
                    if (res && res.success) {
                        showNotice(res.data.message || 'Purged block and global caches.');
                    } else {
                        showNotice((res && res.data && res.data.message) ? res.data.message : 'Cache purge failed.', 'error');
                    }
                }).fail(function(err){
                    showNotice('Cache purge request failed (HTTP ' + (err.status || 'unknown') + ').', 'error');
                }).always(function(){
                    $btn.prop('disabled', false).text(orig);
                });
            });

            // Reset
            $('#awx-mig-reset-state').on('click', function(){
                if (!confirm('Reset migration checklist progress?')) return;
                ajax('awx_mig_reset', {}, function(){ location.reload(); });
            });

            // Step 1
            $('#awx-recheck-preflight').on('click', function(){ location.reload(); });
            $('#awx-save-step-1').on('click', function(){
                const json = $('#awx-settings-json').val();
                ajax('awx_mig_save_step1', { settings_json: json }, function(data){
                    markStepDone(1);
                    showNotice(data.message);
                    goToStep(2);
                });
            });

            // Step 2
            $('#awx-preview-tokens').on('click', function(){
                ajax('awx_mig_preview_tokens', {
                    settings_json: $('#awx-settings-json').val(),
                    brand_a: $('#awx-tok-brand-a').val(),
                    brand_b: $('#awx-tok-brand-b').val(),
                    brand_c: $('#awx-tok-brand-c').val()
                }, function(data){
                    $('#awx-tokens-sfc').val(data.sfc);
                    let html = '';
                    for (const [pal, stops] of Object.entries(data.primitives || {})) {
                        html += '<div class="awx-swatch-row"><strong>' + pal + '</strong>';
                        for (const [stop, hsl] of Object.entries(stops)) {
                            html += '<span class="awx-swatch" title="' + stop + ': ' + hsl + '" style="background:hsl(' + hsl + ')">' + stop + '</span>';
                        }
                        html += '</div>';
                    }
                    $('#awx-token-swatches').html(html);
                    showNotice('Generated token preview.');
                });
            });

            $('#awx-save-tokens-core').on('click', function(){
                ajax('awx_mig_save_tokens', { sfc: $('#awx-tokens-sfc').val() }, function(data){
                    markStepDone(2);
                    showNotice(data.message);
                    goToStep(3);
                });
            });

            // Step 3
            $('#awx-generate-legacy-css').on('click', function(){
                ajax('awx_mig_preview_legacy_css', { settings_json: $('#awx-settings-json').val() }, function(data){
                    $('#awx-legacy-css').val(data.css);
                    showNotice('Generated legacy site-skin CSS wrapper.');
                });
            });

            $('#awx-save-legacy-css').on('click', function(){
                ajax('awx_mig_save_legacy_css', { css: $('#awx-legacy-css').val() }, function(data){
                    markStepDone(3);
                    showNotice(data.message);
                    goToStep(4);
                });
            });

            // Step 4
            $('#awx-scan-acf-blocks').on('click', function(){
                ajax('awx_mig_scan_acf_blocks', { post_types: $('#awx-scan-post-types').val() }, function(data){
                    discoveredBlocks = data.blocks || {};
                    renderMappingTable();
                    showNotice('Found ' + Object.keys(discoveredBlocks).length + ' acf/ block(s).');
                });
            });

            function renderMappingTable() {
                const keys = Object.keys(discoveredBlocks);
                if (!keys.length) {
                    $('#awx-acf-mapping-container').html('<p>No <code>acf/</code> blocks found.</p>');
                    return;
                }
                let html = '<table class="awx-map-table"><thead><tr><th>ACF Block</th><th>Pages</th><th>Target <code>dgb/</code> Slug</th><th>Extra Params (JSON, optional)</th><th>Field Mapping (JSON)</th></tr></thead><tbody>';
                for (const name of keys) {
                    const b = discoveredBlocks[name];
                    const saved = (state.block_mappings && state.block_mappings[name]) || {};
                    const dgbSlug = b.dgb_slug || b.slug.toLowerCase().replace(/[^a-z0-9-]+/g, '-').replace(/^-+|-+$/g, '');
                    const target = saved.target || ('dgb/' + dgbSlug);
                    const savedMap = Object.assign({}, saved.field_map || {});
                    const repNames = Object.keys(b.repeaters || {});
                    const repSubNames = new Set(Object.values(b.repeaters || {}).flat());
                    const topFields = new Set(b.fields || []);
                    for (const k of Object.keys(savedMap)) {
                        const isRepRow = repNames.some(rn => new RegExp('^' + rn.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + '_\\d+_').test(k));
                        const isLeakedSub = repSubNames.has(k) && !topFields.has(k);
                        if (isRepRow || isLeakedSub) {
                            delete savedMap[k];
                        }
                    }
                    const fmap = Object.assign({}, b.suggested_mapping || {}, savedMap);
                    const extra = saved.extra_attrs || {};
                    html += '<tr data-acf="' + name + '">' +
                        '<td><strong>' + name + '</strong><br><small>' + (b.title || '') + '</small></td>' +
                        '<td>' + (b.post_count || 0) + '</td>' +
                        '<td><input type="text" class="awx-map-target regular-text" value="' + target + '"></td>' +
                        '<td><textarea class="awx-map-extra code" rows="3" placeholder=\'{"style.variant":"compact"}\'>' + JSON.stringify(extra) + '</textarea></td>' +
                        '<td><textarea class="awx-map-fields code" rows="3">' + JSON.stringify(fmap) + '</textarea></td>' +
                        '</tr>';
                }
                html += '</tbody></table>';
                $('#awx-acf-mapping-container').html(html);
            }

            function normalizeDgbTarget(val) {
                const clean = String(val || '').replace(/^(dgb|acf)\//i, '').toLowerCase().replace(/[^a-z0-9-]+/g, '-').replace(/^-+|-+$/g, '');
                return clean ? ('dgb/' + clean) : '';
            }

            $(document).on('blur', '.awx-map-target', function(){
                $(this).val(normalizeDgbTarget($(this).val()));
            });

            function collectMappingsFromUI() {
                const out = {};
                $('#awx-acf-mapping-container tr[data-acf]').each(function(){
                    const acf = $(this).data('acf');
                    let fmap = {}, extra = {};
                    try { fmap = JSON.parse($(this).find('.awx-map-fields').val() || '{}'); } catch(e) {}
                    try { extra = JSON.parse($(this).find('.awx-map-extra').val() || '{}'); } catch(e) {}
                    const cleanTarget = normalizeDgbTarget($(this).find('.awx-map-target').val());
                    $(this).find('.awx-map-target').val(cleanTarget);
                    out[acf] = {
                        target: cleanTarget,
                        field_map: fmap,
                        extra_attrs: extra
                    };
                });
                return out;
            }

            $('#awx-save-block-mappings').on('click', function(){
                const mappings = collectMappingsFromUI();
                state.block_mappings = mappings;
                ajax('awx_mig_save_mappings', { mappings: JSON.stringify(mappings) }, function(data){
                    markStepDone(4);
                    showNotice(data.message);
                    goToStep(5);
                });
            });

            // Step 5
            $('#awx-preview-dgb-sfcs').on('click', function(){
                ajax('awx_mig_preview_dgb_sfcs', {}, function(data){
                    const $list = $('#awx-dgb-preview-list').empty();
                    const items = data.items || [];
                    if (!items.length) {
                        $list.html('<p>No mappings configured in Step 4 yet.</p>');
                        return;
                    }
                    for (const item of items) {
                        const $card = $('<div class="awx-card"></div>').attr('data-slug', item.slug);
                        const warns = Array.isArray(item.warnings) ? item.warnings : [];
                        const badgeHtml = warns.length
                            ? '<span class="awx-status-warn">⚠ ' + warns.length + ' warning(s)</span>'
                            : '<span class="awx-status-ok">✓ Clean</span>';
                        const $h4 = $('<h4></h4>').append($('<code></code>').text('dgb/' + item.slug)).append(' — ' + escHtml(item.title || '') + ' ').append(badgeHtml + ' ').append('<span class="awx-block-create-status"></span>');
                        $card.append($h4);
                        if (warns.length) {
                            const $ul = $('<ul style="margin:6px 0 10px 18px; color:#b32d2e;"></ul>');
                            for (const w of warns) {
                                $ul.append($('<li></li>').text(w));
                            }
                            $card.append($ul);
                        }
                        // Use .val() so </textarea> or HTML tags inside item.sfc never break the DOM
                        const $ta = $('<textarea class="awx-dgb-sfc large-text code" rows="10"></textarea>').val(item.sfc);
                        $card.append($ta);
                        $list.append($card);
                    }
                });
            });

            $('#awx-audit-saved-dgb').on('click', function(){
                const $box = $('#awx-dgb-audit-results').html('<p class="description">Auditing all saved <code>aw_gb_blocks</code>...</p>');
                ajax('awx_mig_audit_dgb_blocks', {}, function(data){
                    const blocks = data.blocks || [];
                    if (!blocks.length) {
                        $box.html('<p class="description">No published <code>aw_gb_blocks</code> found.</p>');
                        return;
                    }
                    const flagged = blocks.filter(b => (b.warnings || []).length > 0);
                    if (!flagged.length) {
                        $box.html('<p class="awx-status-ok">✓ Audited ' + blocks.length + ' saved <code>dgb/</code> block(s) — 0 warnings found.</p>');
                        return;
                    }
                    let html = '<div class="awx-card"><p class="awx-status-warn"><strong>Audit found warnings in ' + flagged.length + ' of ' + blocks.length + ' saved <code>dgb/</code> block(s):</strong></p><ul>';
                    for (const b of flagged) {
                        html += '<li><code>dgb/' + escHtml(b.slug) + '</code> (#' + b.post_id + ')<ul>';
                        for (const w of b.warnings) {
                            html += '<li class="awx-status-warn">' + escHtml(w) + '</li>';
                        }
                        html += '</ul></li>';
                    }
                    html += '</ul></div>';
                    $box.html(html);
                });
            });

            $('#awx-create-all-dgb').on('click', async function(){
                const $cards = $('#awx-dgb-preview-list .awx-card');
                if (!$cards.length) {
                    showNotice('Generate SFC previews first.', 'warning');
                    return;
                }
                const $btn = $(this).prop('disabled', true);
                let okCount = 0;
                let failCount = 0;
                const total = $cards.length;

                for (let i = 0; i < total; i++) {
                    const $card = $cards.eq(i);
                    const slug = $card.data('slug');
                    const sfc = $card.find('.awx-dgb-sfc').val();
                    const $status = $card.find('.awx-block-create-status');
                    $status.html('<em>Creating...</em>');

                    try {
                        const res = await $.post(ajaxurl, {
                            action: 'awx_mig_create_dgb_block',
                            nonce: NONCE,
                            slug: slug,
                            sfc: sfc,
                            recompile: (i === total - 1) ? 1 : 0,
                            mark_done: (i === total - 1 && failCount === 0) ? 1 : 0
                        });
                        if (res && res.success) {
                            okCount++;
                            $status.html('<span class="awx-status-ok">✓ ' + $('<div>').text(res.data.message).html() + '</span>');
                        } else {
                            failCount++;
                            const msg = (res && res.data && res.data.message) ? res.data.message : 'Failed';
                            $status.html('<span class="awx-status-warn">✗ ' + $('<div>').text(msg).html() + '</span>');
                        }
                    } catch (err) {
                        failCount++;
                        $status.html('<span class="awx-status-warn">✗ HTTP/Network error (' + (err.status || 'unknown') + ')</span>');
                    }
                }

                $btn.prop('disabled', false);
                if (failCount === 0) {
                    markStepDone(5);
                    $('#awx-step5-summary').text('Created/updated all ' + okCount + ' dgb/ block(s) in aw_gb_blocks.');
                    $('#awx-step5-next-bar').css('display', 'flex');
                    $('.awx-goto-step-6').show();
                    showNotice('Created/updated all ' + okCount + ' dgb/ block(s) in aw_gb_blocks and purged block & global caches. Click "Continue to Step 6" to identify pages.');
                } else {
                    if (okCount > 0) {
                        $('#awx-step5-summary').text(okCount + ' of ' + total + ' dgb/ block(s) created/updated (' + failCount + ' failed).');
                        $('#awx-step5-next-bar').css('display', 'flex');
                        $('.awx-goto-step-6').show();
                    }
                    showNotice('Created ' + okCount + ' block(s), ' + failCount + ' failed — check red status badges below.', 'warning');
                }
            });

            $(document).on('click', '.awx-goto-step-6', function(){
                goToStep(6);
                const mainTop = $('.awx-mig-main').offset().top - 40;
                if ($(window).scrollTop() > mainTop) {
                    window.scrollTo({ top: Math.max(0, mainTop), behavior: 'smooth' });
                }
            });

            // Step 6
            $('#awx-scan-pages').on('click', function(){
                ajax('awx_mig_scan_pages', { post_types: $('#awx-scan-post-types').val() }, function(data){
                    scannedPages = data.pages || [];
                    if (!scannedPages.length) {
                        $('#awx-pages-list-container').html('<p>No pages with <code>acf/</code> blocks found.</p>');
                        return;
                    }
                    let html = '<table class="awx-map-table"><thead><tr><th><input type="checkbox" id="awx-check-all-pages" checked></th><th>ID</th><th>Title</th><th>Type</th><th>acf/ Blocks Found</th><th>Backup</th></tr></thead><tbody>';
                    for (const p of scannedPages) {
                        const blkList = Object.entries(p.acf_blocks).map(([k,v]) => k + ' (' + v + ')').join(', ');
                        html += '<tr>' +
                            '<td><input type="checkbox" class="awx-page-check" value="' + p.ID + '" checked></td>' +
                            '<td>' + p.ID + '</td>' +
                            '<td><a href="' + (p.edit_url || '#') + '" target="_blank">' + p.title + '</a></td>' +
                            '<td>' + p.post_type + '</td>' +
                            '<td><code>' + blkList + '</code></td>' +
                            '<td>' + (p.has_backup ? '<button type="button" class="button button-small awx-rollback-btn" data-id="' + p.ID + '">Rollback</button>' : '—') + '</td>' +
                            '</tr>';
                    }
                    html += '</tbody></table>';
                    $('#awx-pages-list-container').html(html);
                    $('#awx-step6-next-bar').css('display', 'flex');
                    updatePageSelectionSummary();
                    markStepDone(6);
                    showNotice('Found ' + scannedPages.length + ' page(s) using acf/ blocks. Review selection below and click "Continue to Step 7".');
                });
            });

            function updatePageSelectionSummary() {
                const total = $('.awx-page-check').length;
                const selected = $('.awx-page-check:checked').length;
                $('#awx-step6-count').text(selected + ' of ' + total + ' page(s) selected for migration.');
                if (total === 0) {
                    $('#awx-step7-selection-summary').html('No pages scanned yet. <a href="#" id="awx-back-to-step-6">Go to Step 6 to scan and select pages</a>.');
                } else if (selected === 0) {
                    $('#awx-step7-selection-summary').html('<span class="awx-status-warn">0 of ' + total + ' page(s) selected.</span> <a href="#" id="awx-back-to-step-6">Select pages in Step 6</a>.');
                } else {
                    $('#awx-step7-selection-summary').html('<span class="awx-status-ok">✓ <strong>' + selected + '</strong> of ' + total + ' page(s) selected and ready to migrate.</span>');
                }
            }

            $(document).on('change', '#awx-check-all-pages', function(){
                $('.awx-page-check').prop('checked', $(this).is(':checked'));
                updatePageSelectionSummary();
            });

            $(document).on('change', '.awx-page-check', function(){
                updatePageSelectionSummary();
            });

            $('#awx-goto-step-7').on('click', function(){
                updatePageSelectionSummary();
                goToStep(7);
            });

            $(document).on('click', '#awx-back-to-step-6, #awx-btn-back-step-6', function(e){
                e.preventDefault();
                goToStep(6);
            });

            function getSelectedPageIds() {
                const ids = [];
                $('.awx-page-check:checked').each(function(){ ids.push(parseInt($(this).val(), 10)); });
                return ids;
            }

            function getSelectedBackupIds() {
                const ids = [];
                $('.awx-backup-check:checked').each(function(){ ids.push(parseInt($(this).val(), 10)); });
                return ids;
            }

            function loadBackedUpPages() {
                const $box = $('#awx-step7-backups-list');
                if (!$box.length) return;
                ajax('awx_mig_list_backups', {}, function(data){
                    backedUpPages = data.pages || [];
                    if (!backedUpPages.length) {
                        $box.html('<p class="description">No pages with <code>_awx_pre_migration_content</code> backups found yet.</p>');
                        return;
                    }
                    let html = '<table class="awx-map-table"><thead><tr>' +
                        '<th><input type="checkbox" id="awx-check-all-backups" checked></th>' +
                        '<th>ID</th><th>Title</th><th>Type</th><th>Original <code>acf/</code> Blocks</th><th>Current State</th><th>Action</th>' +
                        '</tr></thead><tbody>';
                    for (const p of backedUpPages) {
                        const blkList = Object.entries(p.acf_blocks || {}).map(([k, v]) => k + ' (' + v + ')').join(', ') || '—';
                        html += '<tr>' +
                            '<td><input type="checkbox" class="awx-backup-check" value="' + p.ID + '" checked></td>' +
                            '<td>' + p.ID + '</td>' +
                            '<td><a href="' + escHtml(p.edit_url || '#') + '" target="_blank">' + escHtml(p.title) + '</a></td>' +
                            '<td>' + escHtml(p.post_type) + '</td>' +
                            '<td><code>' + escHtml(blkList) + '</code></td>' +
                            '<td>' + escHtml(p.current_state || '') + '</td>' +
                            '<td><button type="button" class="button button-small awx-rollback-btn" data-id="' + p.ID + '">Restore ACF</button></td>' +
                            '</tr>';
                    }
                    html += '</tbody></table>';
                    $box.html(html);
                });
            }

            $(document).on('change', '#awx-check-all-backups', function(){
                $('.awx-backup-check').prop('checked', $(this).is(':checked'));
            });

            function setStep7Busy(busy, activeSelector, busyLabel) {
                const selectors = [
                    '#awx-dry-run-selected',
                    '#awx-migrate-selected',
                    '#awx-btn-back-step-6',
                    '#awx-refresh-backups',
                    '#awx-restore-selected-backups',
                    '#awx-dry-run-backups',
                    '#awx-remigrate-backups'
                ];
                for (const sel of selectors) {
                    const $el = $(sel);
                    if (busy) {
                        if ($el.data('orig-text') === undefined) {
                            $el.data('orig-text', $el.text());
                        }
                        $el.prop('disabled', true);
                        if (sel === activeSelector && busyLabel) {
                            $el.text(busyLabel);
                        }
                    } else {
                        if ($el.data('orig-text') !== undefined) {
                            $el.text($el.data('orig-text'));
                        }
                        $el.prop('disabled', false);
                    }
                }
            }

            // Step 7
            async function runPageMigration(dryRun, fromBackup = false) {
                const ids = fromBackup ? getSelectedBackupIds() : getSelectedPageIds();
                if (!ids.length) {
                    showNotice(fromBackup ? 'Please select at least one backed-up page below.' : 'Please select at least one page in Step 6 first.', 'warning');
                    return;
                }

                const total = ids.length;
                const $progress = $('#awx-step7-progress');
                const $progressText = $('#awx-step7-progress-text');
                const activeBtn = fromBackup
                    ? (dryRun ? '#awx-dry-run-backups' : '#awx-remigrate-backups')
                    : (dryRun ? '#awx-dry-run-selected' : '#awx-migrate-selected');
                const busyLabel = dryRun ? 'Running Dry-Run...' : (fromBackup ? 'Re-Migrating...' : 'Migrating...');

                setStep7Busy(true, activeBtn, busyLabel);

                const actionLabel = dryRun ? (fromBackup ? 'Backup dry-run' : 'Dry-run') : (fromBackup ? 'Re-migration from ACF backup' : 'Migration');
                $progressText.text('Starting ' + actionLabel.toLowerCase() + ' for ' + total + ' page(s)...');
                $progress.css('display', 'inline-flex');
                showNotice(actionLabel + ' started for ' + total + ' selected page(s)...', 'info');

                const pageMap = {};
                for (const p of (fromBackup ? backedUpPages : scannedPages)) {
                    pageMap[p.ID] = p;
                }

                const $results = $('#awx-migration-results').empty();
                for (const id of ids) {
                    const title = (pageMap[id] && pageMap[id].title) ? (' — ' + pageMap[id].title) : '';
                    const $card = $('<div class="awx-card"></div>').attr('data-post-id', id);
                    $card.append('<div style="display:flex; justify-content:space-between; align-items:center; gap:8px;"><div><strong>Post #' + id + escHtml(title) + ':</strong> <span class="awx-mig-page-status"><em>Queued...</em></span></div><span class="awx-mig-page-actions"></span></div>');
                    $card.append('<div class="awx-mig-page-detail"></div>');
                    $results.append($card);
                }

                let okCount = 0;
                let failCount = 0;

                for (let i = 0; i < total; i++) {
                    const id = ids[i];
                    const $card = $results.find('.awx-card[data-post-id="' + id + '"]');
                    const $status = $card.find('.awx-mig-page-status');
                    const $actions = $card.find('.awx-mig-page-actions');
                    const $detail = $card.find('.awx-mig-page-detail');

                    $progressText.text((dryRun ? 'Dry-run ' : (fromBackup ? 'Re-migrating ' : 'Migrating ')) + (i + 1) + ' of ' + total + ' page(s)...');
                    $status.html('<em>' + (dryRun ? 'Previewing...' : 'Migrating...') + '</em>');

                    try {
                        const res = await $.post(ajaxurl, {
                            action: 'awx_mig_replace_pages',
                            nonce: NONCE,
                            post_ids: JSON.stringify([id]),
                            dry_run: dryRun ? 1 : 0,
                            from_backup: fromBackup ? 1 : 0,
                            purge_cache: (!dryRun && i === total - 1) ? 1 : 0
                        });
                        if (res && res.success) {
                            const r = (res.data && res.data.results && res.data.results[0]) || {};
                            if (r.ok === false) {
                                failCount++;
                                $status.html('<span class="awx-status-warn">✗ ' + escHtml(r.message || 'Failed') + '</span>');
                            } else {
                                okCount++;
                                $status.html('<span class="awx-status-ok">✓ ' + escHtml(r.message || 'Done') + '</span>');
                                if (!dryRun && r.changed > 0) {
                                    $actions.html('<button type="button" class="button button-small awx-rollback-btn" data-id="' + id + '">Restore ACF</button>');
                                }
                                if (r.dry_run && r.new_content) {
                                    $detail.html('<div class="awx-diff-box">' + escHtml(r.new_content) + '</div>');
                                }
                            }
                        } else {
                            failCount++;
                            const msg = (res && res.data && res.data.message) ? res.data.message : 'Request failed.';
                            $status.html('<span class="awx-status-warn">✗ ' + escHtml(msg) + '</span>');
                        }
                    } catch (err) {
                        failCount++;
                        $status.html('<span class="awx-status-warn">✗ HTTP/Network error (' + escHtml(err.status || 'unknown') + ')</span>');
                    }
                }

                $progress.hide();
                setStep7Busy(false);

                if (!dryRun) {
                    loadBackedUpPages();
                }

                if (failCount === 0) {
                    if (!dryRun) {
                        markStepDone(7);
                        showNotice(actionLabel + ' completed for ' + okCount + ' page(s) and purged block & global caches.');
                    } else {
                        showNotice(actionLabel + ' preview generated for ' + okCount + ' page(s).');
                    }
                } else {
                    showNotice(actionLabel + ' finished: ' + okCount + ' succeeded, ' + failCount + ' failed — check details below.', 'warning');
                }
            }

            async function restoreSelectedBackups() {
                const ids = getSelectedBackupIds();
                if (!ids.length) {
                    showNotice('Please select at least one backed-up page below to restore.', 'warning');
                    return;
                }
                if (!confirm('Restore ' + ids.length + ' selected page(s) back to their original ACF block content?')) return;

                const total = ids.length;
                const $progress = $('#awx-step7-progress');
                const $progressText = $('#awx-step7-progress-text');
                setStep7Busy(true, '#awx-restore-selected-backups', 'Restoring ACF...');
                $progressText.text('Starting ACF restore for ' + total + ' page(s)...');
                $progress.css('display', 'inline-flex');
                showNotice('Restoring ' + total + ' page(s) back to original ACF blocks...', 'info');

                const pageMap = {};
                for (const p of backedUpPages) {
                    pageMap[p.ID] = p;
                }
                const $results = $('#awx-migration-results').empty();

                let okCount = 0;
                let failCount = 0;
                for (let i = 0; i < total; i++) {
                    const id = ids[i];
                    const title = (pageMap[id] && pageMap[id].title) ? (' — ' + pageMap[id].title) : '';
                    const $card = $('<div class="awx-card"></div>');
                    $progressText.text('Restoring ' + (i + 1) + ' of ' + total + ' page(s)...');
                    try {
                        const res = await $.post(ajaxurl, {
                            action: 'awx_mig_rollback_post',
                            nonce: NONCE,
                            post_id: id,
                            purge_cache: (i === total - 1) ? 1 : 0
                        });
                        if (res && res.success) {
                            okCount++;
                            $card.html('<strong>Post #' + id + escHtml(title) + ':</strong> <span class="awx-status-ok">✓ ' + escHtml(res.data.message) + '</span>');
                        } else {
                            failCount++;
                            const msg = (res && res.data && res.data.message) ? res.data.message : 'Restore failed.';
                            $card.html('<strong>Post #' + id + escHtml(title) + ':</strong> <span class="awx-status-warn">✗ ' + escHtml(msg) + '</span>');
                        }
                    } catch (err) {
                        failCount++;
                        $card.html('<strong>Post #' + id + escHtml(title) + ':</strong> <span class="awx-status-warn">✗ HTTP/Network error (' + escHtml(err.status || 'unknown') + ')</span>');
                    }
                    $results.append($card);
                }

                $progress.hide();
                setStep7Busy(false);
                loadBackedUpPages();
                if (failCount === 0) {
                    showNotice('Restored ' + okCount + ' page(s) to original ACF blocks and purged caches.');
                } else {
                    showNotice('Restored ' + okCount + ' page(s), ' + failCount + ' failed.', 'warning');
                }
            }

            $('#awx-dry-run-selected').on('click', function(){ runPageMigration(true, false); });
            $('#awx-migrate-selected').on('click', function(){
                if (!confirm('Replace acf/ blocks with dgb/ blocks on the selected pages? Backups will be saved.')) return;
                runPageMigration(false, false);
            });
            $('#awx-refresh-backups').on('click', function(){ loadBackedUpPages(); });
            $('#awx-restore-selected-backups').on('click', function(){ restoreSelectedBackups(); });
            $('#awx-dry-run-backups').on('click', function(){ runPageMigration(true, true); });
            $('#awx-remigrate-backups').on('click', function(){
                if (!confirm('Re-parse saved ACF backups into dgb/ blocks for the selected pages? Original ACF backups are preserved.')) return;
                runPageMigration(false, true);
            });

            $(document).on('click', '.awx-rollback-btn', function(){
                const id = $(this).data('id');
                if (!confirm('Restore Post #' + id + ' to its pre-migration content?')) return;
                ajax('awx_mig_rollback_post', { post_id: id }, function(data){
                    showNotice(data.message);
                    loadBackedUpPages();
                    if ($('#awx-pages-list-container table').length) {
                        $('#awx-scan-pages').trigger('click');
                    }
                });
            });

            // Step 8: Site-Wide Block Auditor & Fixer
            let auditedBlocks = [];

            $('#awx-goto-step-8').on('click', function(){
                goToStep(8);
                if (!auditedBlocks.length) {
                    $('#awx-run-step8-audit').trigger('click');
                }
            });

            function renderStep8Results() {
                const onlyIssues = $('#awx-step8-only-issues').is(':checked');
                const $summary = $('#awx-step8-summary').empty();
                const $results = $('#awx-step8-results').empty();

                if (!auditedBlocks.length) {
                    $summary.html('<p class="description">No published <code>aw_gb_blocks</code> found.</p>');
                    $('#awx-apply-all-fixes').prop('disabled', true);
                    return;
                }

                const issueCount = auditedBlocks.filter(b => (b.issues || []).length > 0).length;
                const fixableCount = auditedBlocks.filter(b => b.can_auto_fix).length;
                const cleanCount = auditedBlocks.length - issueCount;

                $('#awx-apply-all-fixes').prop('disabled', fixableCount === 0);

                $summary.html(
                    '<p><strong>Scanned ' + auditedBlocks.length + ' block(s):</strong> ' +
                    '<span class="awx-status-ok">✓ ' + cleanCount + ' clean</span>, ' +
                    '<span class="' + (issueCount ? 'awx-status-warn' : 'awx-status-ok') + '">' + issueCount + ' with issue(s)</span>' +
                    (fixableCount ? ' (' + fixableCount + ' auto-fixable)' : '') +
                    '.</p>'
                );

                const visible = onlyIssues
                    ? auditedBlocks.filter(b => (b.issues || []).length > 0 || b.has_backup)
                    : auditedBlocks;

                if (!visible.length) {
                    $results.html('<p class="awx-status-ok">✓ All ' + auditedBlocks.length + ' block(s) passed the audit with 0 issues.</p>');
                    return;
                }

                for (const b of visible) {
                    const issues = Array.isArray(b.issues) ? b.issues : [];
                    const $card = $('<div class="awx-card awx-step8-block-card"></div>').attr('data-post-id', b.post_id);
                    const badge = issues.length
                        ? '<span class="awx-status-warn">⚠ ' + issues.length + ' issue(s)</span>'
                        : '<span class="awx-status-ok">✓ Clean</span>';
                    const backupBadge = b.has_backup ? ' <span class="description">(Backup saved)</span>' : '';
                    const editLink = b.edit_url ? ' <a href="' + escHtml(b.edit_url) + '" target="_blank" class="button button-small">Edit Block</a>' : '';
                    const restoreBtn = b.has_backup ? ' <button type="button" class="button button-small awx-step8-restore-btn" data-id="' + b.post_id + '">Restore Backup</button>' : '';

                    const $hdr = $('<div style="display:flex; justify-content:space-between; align-items:center; gap:8px; flex-wrap:wrap;"></div>');
                    $hdr.append('<div><strong><code>dgb/' + escHtml(b.slug) + '</code></strong> — ' + escHtml(b.title || '') + ' (#' + b.post_id + ') ' + badge + backupBadge + '</div>');
                    $hdr.append('<div style="display:flex; gap:6px; align-items:center;"><span class="awx-step8-card-status"></span>' + editLink + restoreBtn + '</div>');
                    $card.append($hdr);

                    if (issues.length) {
                        const $ul = $('<ul style="margin:8px 0 10px 18px;"></ul>');
                        for (const iss of issues) {
                            const $li = $('<li style="margin-bottom:6px;"></li>');
                            $li.append('<div class="' + (iss.severity === 'error' ? 'awx-status-warn' : '') + '"><strong>' + escHtml(iss.message) + '</strong></div>');
                            $li.append('<div class="description">Suggestion: ' + escHtml(iss.suggestion) + '</div>');
                            $ul.append($li);
                        }
                        $card.append($ul);
                    }

                    if (b.applied_fixes && b.applied_fixes.length) {
                        const $fixes = $('<p class="description" style="margin:4px 0 8px;"><strong>Auto-fix preview changes:</strong> ' + escHtml(b.applied_fixes.join(' | ')) + '</p>');
                        $card.append($fixes);
                    }

                    if (issues.length || b.can_auto_fix) {
                        const $details = $('<details style="margin-top:6px;"></details>');
                        $details.append('<summary style="cursor:pointer;">Review / Edit ' + (b.can_auto_fix ? 'Proposed Fix' : 'Current') + ' SFC</summary>');
                        const $ta = $('<textarea class="awx-step8-sfc large-text code" rows="10" style="margin-top:8px;"></textarea>').val(b.can_auto_fix ? b.proposed_sfc : b.current_sfc);
                        $details.append($ta);
                        $card.append($details);

                        const $actions = $('<p style="margin:10px 0 0;"></p>');
                        const btnLabel = b.can_auto_fix ? 'Apply Suggested Fix (Save Revision & Backup)' : 'Save Edited SFC (Save Revision & Backup)';
                        $actions.append('<button type="button" class="button button-primary awx-step8-apply-btn" data-id="' + b.post_id + '">' + btnLabel + '</button>');
                        $card.append($actions);
                    }

                    $results.append($card);
                }
            }

            function runStep8Audit() {
                const $progress = $('#awx-step8-progress');
                $('#awx-step8-progress-text').text('Auditing all published dgb/ blocks...');
                $progress.css('display', 'inline-flex');
                ajax('awx_mig_audit_dgb_blocks', { include_fixes: 1 }, function(data){
                    $progress.hide();
                    auditedBlocks = data.blocks || [];
                    renderStep8Results();
                    showNotice('Site-wide audit completed across ' + auditedBlocks.length + ' dgb/ block(s).');
                });
            }

            $('#awx-run-step8-audit').on('click', runStep8Audit);
            $('#awx-step8-only-issues').on('change', renderStep8Results);

            $(document).on('click', '.awx-step8-apply-btn', function(){
                const $btn = $(this);
                const postId = parseInt($btn.data('id'), 10);
                const $card = $btn.closest('.awx-step8-block-card');
                const sfc = $card.find('.awx-step8-sfc').val();
                if (!confirm('Save a WordPress revision + backup and apply this fix to Post #' + postId + '?')) return;
                $btn.prop('disabled', true);
                ajax('awx_mig_apply_dgb_fix', { post_id: postId, sfc: sfc, purge_cache: 1, mark_done: 1 }, function(data){
                    markStepDone(8);
                    showNotice(data.message);
                    runStep8Audit();
                });
            });

            $(document).on('click', '.awx-step8-restore-btn', function(){
                const postId = parseInt($(this).data('id'), 10);
                if (!confirm('Restore Post #' + postId + ' from its pre-fix backup?')) return;
                ajax('awx_mig_restore_dgb_fix', { post_id: postId }, function(data){
                    showNotice(data.message);
                    runStep8Audit();
                });
            });

            $('#awx-apply-all-fixes').on('click', async function(){
                const fixable = auditedBlocks.filter(b => b.can_auto_fix);
                if (!fixable.length) return;
                if (!confirm('Create WordPress revisions + backups and apply auto-fixes to ' + fixable.length + ' block(s)?')) return;

                const $btn = $(this).prop('disabled', true);
                const $progress = $('#awx-step8-progress');
                const $progressText = $('#awx-step8-progress-text');
                $progress.css('display', 'inline-flex');

                let okCount = 0;
                let failCount = 0;
                for (let i = 0; i < fixable.length; i++) {
                    const b = fixable[i];
                    const $card = $('.awx-step8-block-card[data-post-id="' + b.post_id + '"]');
                    const sfc = $card.length ? $card.find('.awx-step8-sfc').val() : b.proposed_sfc;
                    $progressText.text('Fixing ' + (i + 1) + ' of ' + fixable.length + ': dgb/' + b.slug + '...');
                    try {
                        const res = await $.post(ajaxurl, {
                            action: 'awx_mig_apply_dgb_fix',
                            nonce: NONCE,
                            post_id: b.post_id,
                            sfc: sfc,
                            purge_cache: (i === fixable.length - 1) ? 1 : 0,
                            mark_done: (i === fixable.length - 1 && failCount === 0) ? 1 : 0
                        });
                        if (res && res.success) {
                            okCount++;
                        } else {
                            failCount++;
                        }
                    } catch (e) {
                        failCount++;
                    }
                }

                $progress.hide();
                $btn.prop('disabled', false);
                if (failCount === 0) {
                    markStepDone(8);
                    showNotice('Applied fixes to all ' + okCount + ' block(s) (revisions & backups saved) and purged caches.');
                } else {
                    showNotice('Applied ' + okCount + ' fix(es), ' + failCount + ' failed.', 'warning');
                }
                runStep8Audit();
            });
        })(jQuery);
        </script>
        <?php
    }
}
