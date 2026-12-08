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
    update_state(['legacy_css' => $css], 3, 4);
    wp_send_json_success($res);
});

add_action('wp_ajax_awx_mig_scan_acf_blocks', function () {
    verify_ajax();
    $pt_raw = sanitize_text_field(wp_unslash($_POST['post_types'] ?? 'page,post,wp_block'));
    $post_types = array_filter(array_map('trim', explode(',', $pt_raw)));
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
    $discovered = Migration_Blocks::discover_acf_blocks();

    $by_target = [];
    foreach ($mappings as $acf_name => $cfg) {
        $slug = Migration_Blocks::sanitize_block_slug((string) ($cfg['target'] ?? ''));
        if ($slug === '') {
            continue;
        }
        if (!isset($by_target[$slug])) {
            $title = $discovered[$acf_name]['title'] ?? ucwords(str_replace(['-', '_'], ' ', $slug));
            $by_target[$slug] = [
                'slug'            => $slug,
                'title'           => $title,
                'description'     => $discovered[$acf_name]['description'] ?? '',
                'legacy_template' => $discovered[$acf_name]['legacy_template'] ?? '',
                'field_map'       => [],
                'repeaters'       => [],
                'acf_fields'      => [],
                'extra_params'    => [],
            ];
        } elseif ($by_target[$slug]['legacy_template'] === '' && !empty($discovered[$acf_name]['legacy_template'])) {
            $by_target[$slug]['legacy_template'] = $discovered[$acf_name]['legacy_template'];
        }
        $by_target[$slug]['field_map'] = array_merge(
            $by_target[$slug]['field_map'],
            $discovered[$acf_name]['suggested_mapping'] ?? [],
            $cfg['field_map'] ?? []
        );
        $by_target[$slug]['repeaters'] = array_merge($by_target[$slug]['repeaters'], $discovered[$acf_name]['repeaters'] ?? []);
        $by_target[$slug]['acf_fields'] = array_merge($by_target[$slug]['acf_fields'], $discovered[$acf_name]['acf_fields'] ?? []);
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
        $items[] = [
            'slug'  => $slug,
            'title' => $spec['title'],
            'sfc'   => Migration_Blocks::generate_dgb_sfc(
                $slug,
                $spec['title'],
                $spec['field_map'],
                $spec['repeaters'],
                $spec['extra_params'],
                $spec['legacy_template'],
                ['description' => $spec['description']],
                $spec['acf_fields']
            ),
        ];
    }

    wp_send_json_success(['items' => $items]);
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

    if (function_exists('\DynamicGutenbergBlocks\dgb')) {
        \DynamicGutenbergBlocks\dgb()->invalidate_registry();
    }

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

add_action('wp_ajax_awx_mig_replace_pages', function () {
    verify_ajax();
    $ids = json_decode(wp_unslash($_POST['post_ids'] ?? '[]'), true);
    $dry_run = !empty($_POST['dry_run']);
    if (!is_array($ids) || empty($ids)) {
        wp_send_json_error(['message' => 'No post IDs provided.']);
    }

    $state = Migration_Admin::get_state();
    $mappings = $state['block_mappings'] ?? [];
    $results = [];
    foreach ($ids as $id) {
        $results[] = Migration_Blocks::migrate_post_blocks((int) $id, $mappings, $dry_run);
    }

    if (!$dry_run) {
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
    wp_send_json_success($res);
});
