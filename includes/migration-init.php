<?php
/**
 * Awesome XP Migration — Initialization, Admin Menu, AJAX & Legacy CSS Hook
 *
 * @package AwesomeXP
 * @subpackage Migration
 */

namespace aw2\migration;

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/class-migration-tokens.php';
require_once __DIR__ . '/class-migration-blocks.php';
require_once __DIR__ . '/class-migration-admin.php';

/**
 * Register submenu under Awesome Enterprise.
 */
add_action('admin_menu', function () {
    add_submenu_page(
        'awesome-enterprise',
        'XP Migration Wizard',
        'XP Migration',
        'manage_awesome_enterprise',
        'awx-migration',
        [Migration_Admin::class, 'render_page']
    );
}, 30);

/**
 * Verify AJAX permissions & nonce.
 */
function verify_ajax(): void
{
    if (!current_user_can('manage_awesome_enterprise') && !current_user_can('manage_options')) {
        wp_send_json_error(['message' => 'Insufficient permissions.'], 403);
    }
    check_ajax_referer('awx_migration_nonce', 'nonce');
}

function update_state(array $patch, ?int $completed_step = null, ?int $next_step = null): array
{
    $state = Migration_Admin::get_state();
    $state = array_merge($state, $patch);
    if ($completed_step !== null && !in_array($completed_step, $state['completed_steps'], true)) {
        $state['completed_steps'][] = $completed_step;
        sort($state['completed_steps']);
    }
    if ($next_step !== null) {
        $state['current_step'] = $next_step;
    }
    update_option(Migration_Admin::OPTION_KEY, $state, false);
    return $state;
}

/**
 * Purge Awesome XP block cache (DGB registry + block assets) and Awesome/WP global caches.
 *
 * @return array{ok:bool, purged:string[], message:string}
 */
function purge_caches(bool $recompile_blocks = true): array
{
    $purged = [];

    // 1. Block cache (Dynamic Gutenberg Blocks registry & compiled assets)
    if (function_exists('\DynamicGutenbergBlocks\dgb')) {
        $dgb = \DynamicGutenbergBlocks\dgb();
        if (is_object($dgb)) {
            if (method_exists($dgb, 'invalidate_registry')) {
                $dgb->invalidate_registry();
                $purged[] = 'DGB registry';
            }
            if (method_exists($dgb, 'flush_cache')) {
                $dgb->flush_cache();
                $purged[] = 'DGB block cache';
            }
            if ($recompile_blocks) {
                if (method_exists($dgb, 'recompile_all_block_assets')) {
                    $dgb->recompile_all_block_assets();
                    $purged[] = 'DGB block assets';
                } elseif (method_exists($dgb, 'recompile_single_block_assets') && function_exists('get_posts')) {
                    $block_posts = get_posts([
                        'post_type'      => 'aw_gb_blocks',
                        'post_status'    => 'publish',
                        'posts_per_page' => -1,
                        'no_found_rows'  => true,
                    ]);
                    if (is_array($block_posts)) {
                        foreach ($block_posts as $bp) {
                            if (!empty($bp->post_name)) {
                                $dgb->recompile_single_block_assets((string) $bp->post_name);
                            }
                        }
                        if (!empty($block_posts)) {
                            $purged[] = 'DGB block assets (' . count($block_posts) . ')';
                        }
                    }
                }
            }
        }
    }

    // 2. Awesome Enterprise Global Cache
    if (class_exists('\aw2_library')) {
        if (method_exists('\aw2_library', 'clear_cache')) {
            \aw2_library::clear_cache();
            $purged[] = 'aw2_library cache';
        }
        if (method_exists('\aw2_library', 'parse_shortcode')) {
            ob_start();
            try {
                \aw2_library::parse_shortcode('[global_cache.flush /]');
                $purged[] = 'Awesome global cache';
            } catch (\Throwable $e) {
                // Ignore if global_cache service is unavailable in this environment
            }
            ob_end_clean();
        }
    }

    // 3. WordPress object cache
    if (function_exists('wp_cache_flush')) {
        wp_cache_flush();
        $purged[] = 'WP object cache';
    }

    $purged = array_values(array_unique($purged));
    return [
        'ok'      => true,
        'purged'  => $purged,
        'message' => !empty($purged)
            ? 'Purged caches: ' . implode(', ', $purged) . '.'
            : 'Cache purge completed (no active cache handlers detected).',
    ];
}

add_action('wp_ajax_awx_mig_purge_caches', function () {
    verify_ajax();
    wp_send_json_success(purge_caches(true));
});

add_action('wp_ajax_awx_mig_reset', function () {
    verify_ajax();
    delete_option(Migration_Admin::OPTION_KEY);
    wp_send_json_success(['message' => 'Migration checklist reset.']);
});

add_action('wp_ajax_awx_mig_save_step1', function () {
    verify_ajax();
    $raw = wp_unslash($_POST['settings_json'] ?? '');
    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        wp_send_json_error(['message' => 'Invalid JSON in settings.json.']);
    }
    update_state(['settings_json' => $raw], 1, 2);
    wp_send_json_success(['message' => 'Saved site-skin settings.json and completed Step 1.']);
});

add_action('wp_ajax_awx_mig_preview_tokens', function () {
    verify_ajax();
    $raw = wp_unslash($_POST['settings_json'] ?? '{}');
    $settings = json_decode($raw, true);
    if (!is_array($settings)) {
        $settings = [];
    }
    if (!empty($_POST['brand_a'])) {
        $settings['brand-primary'] = sanitize_text_field(wp_unslash($_POST['brand_a']));
    }
    if (!empty($_POST['brand_b'])) {
        $settings['brand-secondary'] = sanitize_text_field(wp_unslash($_POST['brand_b']));
    }
    if (!empty($_POST['brand_c'])) {
        $settings['brand-third'] = sanitize_text_field(wp_unslash($_POST['brand_c']));
    }

    $tokens = Migration_Tokens::build_tokens_array($settings);
    $sfc = Migration_Tokens::render_tokens_sfc($tokens);
    update_state(['tokens_sfc' => $sfc]);

    wp_send_json_success([
        'primitives' => $tokens['primitives'],
        'sfc'        => $sfc,
    ]);
});

add_action('wp_ajax_awx_mig_save_tokens', function () {
    verify_ajax();
    $sfc = wp_unslash($_POST['sfc'] ?? '');
    if (trim($sfc) === '') {
        wp_send_json_error(['message' => 'Tokens SFC cannot be empty.']);
    }
    $res = Migration_Tokens::save_tokens_to_core($sfc);
    if (!$res['ok']) {
        wp_send_json_error(['message' => $res['message']]);
    }
    purge_caches(true);
    update_state(['tokens_sfc' => $sfc], 2, 3);
    wp_send_json_success($res);
});

add_action('wp_ajax_awx_mig_preview_legacy_css', function () {
    verify_ajax();
    $raw = wp_unslash($_POST['settings_json'] ?? '{}');
    $settings = json_decode($raw, true);
    $css = Migration_Tokens::generate_legacy_css_wrapper(is_array($settings) ? $settings : []);
    update_state(['legacy_css' => $css]);
    wp_send_json_success(['css' => $css]);
});

add_action('wp_ajax_awx_mig_save_legacy_css', function () {
    verify_ajax();
    $css = wp_unslash($_POST['css'] ?? '');
    if (trim($css) === '') {
        wp_send_json_error(['message' => 'Legacy CSS cannot be empty.']);
    }
    $res = Migration_Tokens::save_legacy_css($css);
    purge_caches(false);
    update_state(['legacy_css' => $css], 3, 4);
    wp_send_json_success($res);
});

add_action('wp_ajax_awx_mig_scan_acf_blocks', function () {
    verify_ajax();
    $pt_raw = sanitize_text_field(wp_unslash($_POST['post_types'] ?? 'page,post,wp_block'));
    $post_types = array_values(array_filter(array_map('trim', explode(',', $pt_raw))));
    if (!empty($post_types)) {
        update_state(['scan_post_types' => $post_types]);
    }
    $blocks = Migration_Blocks::discover_acf_blocks($post_types);
    wp_send_json_success(['blocks' => $blocks]);
});

add_action('wp_ajax_awx_mig_save_mappings', function () {
    verify_ajax();
    $raw = wp_unslash($_POST['mappings'] ?? '{}');
    $mappings = json_decode($raw, true);
    if (!is_array($mappings)) {
        wp_send_json_error(['message' => 'Invalid mappings JSON.']);
    }
    foreach ($mappings as $acf_name => &$cfg) {
        if (!empty($cfg['target'])) {
            $clean_slug = Migration_Blocks::sanitize_block_slug((string) $cfg['target']);
            $cfg['target'] = $clean_slug !== '' ? ('dgb/' . $clean_slug) : '';
        }
    }
    unset($cfg);
    update_state(['block_mappings' => $mappings], 4, 5);
    wp_send_json_success(['message' => 'Saved block mappings (' . count($mappings) . ' blocks) and completed Step 4.']);
});

add_action('wp_ajax_awx_mig_preview_dgb_sfcs', function () {
    verify_ajax();
    $state = Migration_Admin::get_state();
    $mappings = $state['block_mappings'] ?? [];
    if (!empty($state['scan_post_types']) && is_array($state['scan_post_types'])) {
        $scan_pts = $state['scan_post_types'];
    } elseif (function_exists('get_post_types')) {
        $scan_pts = array_values(array_diff(array_values(get_post_types(['public' => true], 'names')), ['attachment']));
        if (!in_array('wp_block', $scan_pts, true)) {
            $scan_pts[] = 'wp_block';
        }
    } else {
        $scan_pts = ['page', 'post', 'wp_block'];
    }
    $discovered = Migration_Blocks::discover_acf_blocks($scan_pts, true);

    $discovered_by_norm = [];
    foreach ($discovered as $dk => $dv) {
        $dn = Migration_Blocks::sanitize_block_slug((string) $dk);
        if ($dn !== '') {
            if (!isset($discovered_by_norm[$dn]) || (!empty($dv['acf_fields']) && empty($discovered_by_norm[$dn]['acf_fields']))) {
                $discovered_by_norm[$dn] = $dv;
            }
        }
    }

    $by_target = [];
    foreach ($mappings as $acf_name => $cfg) {
        $slug = Migration_Blocks::sanitize_block_slug((string) ($cfg['target'] ?? ''));
        if ($slug === '') {
            continue;
        }
        $disc = $discovered[$acf_name] ?? ($discovered_by_norm[Migration_Blocks::sanitize_block_slug((string) $acf_name)] ?? []);
        if (empty($disc['acf_fields'])) {
            $fallback_fields = Migration_Blocks::fetch_acf_pro_fields_for_block((string) $acf_name);
            if (!empty($fallback_fields)) {
                $disc['acf_fields'] = $fallback_fields;
                foreach ($fallback_fields as $fn => $fm) {
                    if (($fm['type'] ?? '') === 'repeater' && !empty($fm['sub_fields'])) {
                        $disc['repeaters'][$fn] = array_keys($fm['sub_fields']);
                    }
                }
            }
        }
        if (!isset($by_target[$slug])) {
            $title = $disc['title'] ?? ucwords(str_replace(['-', '_'], ' ', $slug));
            $by_target[$slug] = [
                'slug'             => $slug,
                'title'            => $title,
                'description'      => $disc['description'] ?? '',
                'legacy_template'  => $disc['legacy_template'] ?? '',
                'field_map'        => [],
                'repeaters'        => [],
                'nested_repeaters' => [],
                'acf_fields'       => [],
                'array_fields'     => [],
                'extra_params'     => [],
            ];
        } elseif ($by_target[$slug]['legacy_template'] === '' && !empty($disc['legacy_template'])) {
            $by_target[$slug]['legacy_template'] = $disc['legacy_template'];
        }
        $saved_fmap = is_array($cfg['field_map'] ?? null) ? $cfg['field_map'] : [];
        $disc_reps  = $disc['repeaters'] ?? [];
        $disc_fields = $disc['fields'] ?? [];
        if (!empty($disc_reps)) {
            $rep_sub_set = [];
            foreach ($disc_reps as $sub_list) {
                foreach ((array) $sub_list as $sn) {
                    $rep_sub_set[(string) $sn] = true;
                }
            }
            $top_field_set = array_flip($disc_fields);
            foreach (array_keys($saved_fmap) as $fk) {
                $is_leaked_sub = isset($rep_sub_set[$fk]) && !isset($top_field_set[$fk]);
                $is_rep_row = false;
                foreach (array_keys($disc_reps) as $rn) {
                    if (preg_match('/^' . preg_quote((string) $rn, '/') . '_\d+_/', (string) $fk)) {
                        $is_rep_row = true;
                        break;
                    }
                }
                if ($is_leaked_sub || $is_rep_row) {
                    unset($saved_fmap[$fk]);
                }
            }
        }
        $by_target[$slug]['field_map'] = array_merge(
            $by_target[$slug]['field_map'],
            $disc['suggested_mapping'] ?? [],
            $saved_fmap
        );
        $by_target[$slug]['repeaters'] = array_merge($by_target[$slug]['repeaters'], $disc['repeaters'] ?? []);
        foreach (($disc['nested_repeaters'] ?? []) as $rep_k => $n_map) {
            foreach ($n_map as $n_sub => $n_keys) {
                $by_target[$slug]['nested_repeaters'][$rep_k][$n_sub] = array_values(array_unique(array_merge(
                    $by_target[$slug]['nested_repeaters'][$rep_k][$n_sub] ?? [],
                    $n_keys
                )));
            }
        }
        $by_target[$slug]['acf_fields'] = array_merge($by_target[$slug]['acf_fields'], $disc['acf_fields'] ?? []);
        $by_target[$slug]['array_fields'] = array_values(array_unique(array_merge(
            $by_target[$slug]['array_fields'],
            $disc['array_fields'] ?? []
        )));
        foreach (($cfg['extra_attrs'] ?? []) as $attr => $val) {
            if (!isset($by_target[$slug]['extra_params'][$attr])) {
                $by_target[$slug]['extra_params'][$attr] = ['default' => $val, 'options' => [$val]];
            } elseif (!in_array($val, $by_target[$slug]['extra_params'][$attr]['options'], true)) {
                $by_target[$slug]['extra_params'][$attr]['options'][] = $val;
            }
        }
    }

    $items = [];
    foreach ($by_target as $slug => $spec) {
        $sfc = Migration_Blocks::generate_dgb_sfc(
            $slug,
            $spec['title'],
            $spec['field_map'],
            $spec['repeaters'],
            $spec['extra_params'],
            $spec['legacy_template'],
            [
                'description'       => $spec['description'],
                'array_fields'      => $spec['array_fields'],
                'nested_repeaters'  => $spec['nested_repeaters'],
                'existing_controls' => Migration_Blocks::get_dgb_block_controls($slug),
            ],
            $spec['acf_fields']
        );
        $items[] = [
            'slug'     => $slug,
            'title'    => $spec['title'],
            'sfc'      => $sfc,
            'warnings' => Migration_Blocks::audit_dgb_sfc($sfc),
        ];
    }

    wp_send_json_success(['items' => $items]);
});

add_action('wp_ajax_awx_mig_audit_dgb_blocks', function () {
    verify_ajax();
    $include_fixes = !empty($_POST['include_fixes']);
    $results = Migration_Blocks::audit_saved_dgb_blocks($include_fixes);
    wp_send_json_success(['blocks' => $results]);
});

add_action('wp_ajax_awx_mig_apply_dgb_fix', function () {
    verify_ajax();
    $post_id = (int) ($_POST['post_id'] ?? 0);
    if ($post_id <= 0) {
        wp_send_json_error(['message' => 'Missing DGB block post ID.']);
    }
    $custom_sfc = isset($_POST['sfc']) ? (string) wp_unslash($_POST['sfc']) : null;
    $res = Migration_Blocks::apply_dgb_sfc_fix($post_id, $custom_sfc);
    if (!$res['ok']) {
        wp_send_json_error(['message' => $res['message']]);
    }
    if (!isset($_POST['purge_cache']) || !empty($_POST['purge_cache'])) {
        purge_caches(false);
    }
    if (!isset($_POST['mark_done']) || !empty($_POST['mark_done'])) {
        update_state([], 8, 8);
    }
    wp_send_json_success($res);
});

add_action('wp_ajax_awx_mig_restore_dgb_fix', function () {
    verify_ajax();
    $post_id = (int) ($_POST['post_id'] ?? 0);
    if ($post_id <= 0) {
        wp_send_json_error(['message' => 'Missing DGB block post ID.']);
    }
    $res = Migration_Blocks::restore_dgb_sfc_backup($post_id);
    if (!$res['ok']) {
        wp_send_json_error(['message' => $res['message']]);
    }
    purge_caches(false);
    wp_send_json_success($res);
});

add_action('wp_ajax_awx_mig_create_dgb_block', function () {
    verify_ajax();
    $slug = Migration_Blocks::sanitize_block_slug((string) wp_unslash($_POST['slug'] ?? ''));
    $sfc  = (string) wp_unslash($_POST['sfc'] ?? '');
    if ($slug === '' || trim($sfc) === '') {
        wp_send_json_error(['message' => 'Missing block slug or SFC content.']);
    }
    $title = ucwords(str_replace(['-', '_'], ' ', $slug));
    $res = Migration_Blocks::create_dgb_block_post($slug, $title, $sfc, '', !empty($_POST['recompile']));
    if (!$res['ok']) {
        wp_send_json_error(['message' => $res['message']]);
    }
    if (!empty($_POST['recompile'])) {
        purge_caches(true);
    }
    if (!empty($_POST['mark_done'])) {
        update_state([], 5, 6);
    }
    wp_send_json_success($res);
});

add_action('wp_ajax_awx_mig_create_dgb_blocks', function () {
    verify_ajax();
    $raw = wp_unslash($_POST['items'] ?? '[]');
    $items = json_decode($raw, true);
    if (!is_array($items) || empty($items)) {
        wp_send_json_error(['message' => 'No DGB blocks to create. Generate SFC previews first.']);
    }

    $created = 0;
    $errors = [];
    foreach ($items as $item) {
        $slug = Migration_Blocks::sanitize_block_slug((string) ($item['slug'] ?? ''));
        $sfc = (string) ($item['sfc'] ?? '');
        if ($slug === '' || trim($sfc) === '') {
            $errors[] = "Skipped invalid/empty block: {$slug}";
            continue;
        }
        $title = ucwords(str_replace(['-', '_'], ' ', $slug));
        $res = Migration_Blocks::create_dgb_block_post($slug, $title, $sfc, '', false);
        if ($res['ok']) {
            $created++;
        } else {
            $errors[] = "{$slug}: {$res['message']}";
        }
    }

    purge_caches(true);

    update_state([], 5, 6);
    wp_send_json_success([
        'created' => $created,
        'errors'  => $errors,
        'message' => "Created/updated {$created} dgb/ block(s) in aw_gb_blocks." . (!empty($errors) ? ' Errors: ' . implode('; ', $errors) : ''),
    ]);
});

add_action('wp_ajax_awx_mig_scan_pages', function () {
    verify_ajax();
    $pt_raw = sanitize_text_field(wp_unslash($_POST['post_types'] ?? 'page,post,wp_block'));
    $post_types = array_filter(array_map('trim', explode(',', $pt_raw)));
    $pages = Migration_Blocks::scan_pages_with_acf_blocks($post_types);
    update_state([], 6, 7);
    wp_send_json_success(['pages' => $pages]);
});

add_action('wp_ajax_awx_mig_list_backups', function () {
    verify_ajax();
    $pages = Migration_Blocks::scan_migrated_backups();
    wp_send_json_success(['pages' => $pages]);
});

add_action('wp_ajax_awx_mig_replace_pages', function () {
    verify_ajax();
    $ids = json_decode(wp_unslash($_POST['post_ids'] ?? '[]'), true);
    $dry_run = !empty($_POST['dry_run']);
    $from_backup = !empty($_POST['from_backup']);
    if (!is_array($ids) || empty($ids)) {
        wp_send_json_error(['message' => 'No post IDs provided.']);
    }

    $state = Migration_Admin::get_state();
    $mappings = $state['block_mappings'] ?? [];
    $results = [];
    foreach ($ids as $id) {
        $results[] = Migration_Blocks::migrate_post_blocks((int) $id, $mappings, $dry_run, $from_backup);
    }

    if (!$dry_run) {
        if (!isset($_POST['purge_cache']) || !empty($_POST['purge_cache'])) {
            purge_caches(false);
        }
        update_state([], 7, 7);
    }
    wp_send_json_success(['results' => $results]);
});

add_action('wp_ajax_awx_mig_rollback_post', function () {
    verify_ajax();
    $post_id = (int) ($_POST['post_id'] ?? 0);
    $res = Migration_Blocks::rollback_post($post_id);
    if (!$res['ok']) {
        wp_send_json_error(['message' => $res['message']]);
    }
    if (!isset($_POST['purge_cache']) || !empty($_POST['purge_cache'])) {
        purge_caches(false);
    }
    wp_send_json_success($res);
});
