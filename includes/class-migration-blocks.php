<?php
/**
 * Awesome XP Migration — ACF Block Inventory, DGB Scaffolder & Page Replacer
 *
 * 1. Discovers all `acf/` blocks (registered + used in posts/pages/patterns).
 * 2. Generates 1-to-1 or consolidated `dgb/` SFC blocks in `aw_gb_blocks`.
 * 3. Scans pages containing `acf/` blocks and replaces them with `dgb/` blocks
 *    using parse_blocks() / serialize_blocks(), with dry-run & rollback support.
 *
 * @package AwesomeXP
 * @subpackage Migration
 */

namespace aw2\migration;

if (!defined('ABSPATH')) {
    exit;
}

class Migration_Blocks
{
    /**
     * Strictly look up a non-trashed post by exact `post_name` and `post_type`.
     * Avoids WordPress `get_page_by_path()` quirks that can match attachments.
     */
    public static function find_post_by_slug_and_type(string $slug, string $post_type): ?object
    {
        global $wpdb;
        if (!isset($wpdb) || $slug === '' || $post_type === '') {
            return null;
        }
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->posts} WHERE post_name = %s AND post_type = %s AND post_status != 'trash' LIMIT 1",
            $slug,
            $post_type
        ));
        return $row ?: null;
    }

    /**
     * Attribute names that belong in `style.*` rather than `content.*`.
     */
    private const STYLE_KEYS = [
        'align', 'alignment', 'surface', 'padding', 'pad', 'columns', 'cols',
        'layout', 'variant', 'width', 'theme', 'bg_color', 'background',
        'background_color', 'text_color', 'style', 'gap', 'spacing', 'grayscale',
    ];

    /**
     * Normalize a block slug to strictly match WordPress's block name rules:
     * lowercase letters, digits, and hyphens only (/^[a-z0-9-]+$/).
     */
    public static function sanitize_block_slug(string $slug): string
    {
        $slug = preg_replace('/^(dgb|acf)\//i', '', trim($slug));
        $slug = strtolower((string) $slug);
        $slug = preg_replace('/[^a-z0-9-]+/', '-', $slug);
        $slug = preg_replace('/-+/', '-', (string) $slug);
        return trim((string) $slug, '-');
    }

    /**
     * Discover all `acf/` blocks from registrations and database post content.
     *
     * @return array<string, array> Keyed by full block name e.g. `acf/hero-banner`
     */
    public static function discover_acf_blocks(array $post_types = ['page', 'post', 'wp_block']): array
    {
        $inventory = [];

        // 1. Registered via ACF Pro
        if (function_exists('acf_get_block_types')) {
            $acf_types = acf_get_block_types();
            if (is_array($acf_types)) {
                foreach ($acf_types as $name => $cfg) {
                    $full = strpos($name, 'acf/') === 0 ? $name : 'acf/' . $name;
                    $slug = str_replace('acf/', '', $full);
                    $inventory[$full] = [
                        'name'            => $full,
                        'slug'            => $slug,
                        'title'           => $cfg['title'] ?? ucwords(str_replace(['-', '_'], ' ', $slug)),
                        'description'     => $cfg['description'] ?? '',
                        'icon'            => $cfg['icon'] ?? 'layout',
                        'service_handler' => $cfg['service_handler'] ?? '',
                        'legacy_template' => '',
                        'registered'      => true,
                        'post_count'      => 0,
                        'post_ids'        => [],
                        'fields'          => [],
                        'repeaters'       => [],
                    ];
                }
            }
        }

        // 2. Registered via Awesome `gutenberg_blocks` array
        if (class_exists('\aw2_library')) {
            $aw_blocks = &\aw2_library::get_array_ref('gutenberg_blocks');
            if (is_array($aw_blocks)) {
                foreach ($aw_blocks as $cfg) {
                    if (empty($cfg['name'])) {
                        continue;
                    }
                    $slug = sanitize_title($cfg['name']);
                    $full = 'acf/' . $slug;
                    if (!isset($inventory[$full])) {
                        $inventory[$full] = [
                            'name'            => $full,
                            'slug'            => $slug,
                            'title'           => $cfg['title'] ?? ucwords(str_replace(['-', '_'], ' ', $slug)),
                            'description'     => $cfg['description'] ?? '',
                            'icon'            => $cfg['icon'] ?? 'layout',
                            'service_handler' => $cfg['service_handler'] ?? '',
                            'legacy_template' => '',
                            'registered'      => true,
                            'post_count'      => 0,
                            'post_ids'        => [],
                            'fields'          => [],
                            'repeaters'       => [],
                        ];
                    } else {
                        if (empty($inventory[$full]['service_handler']) && !empty($cfg['service_handler'])) {
                            $inventory[$full]['service_handler'] = $cfg['service_handler'];
                        }
                        if (empty($inventory[$full]['description']) && !empty($cfg['description'])) {
                            $inventory[$full]['description'] = $cfg['description'];
                        }
                    }
                }
            }
        }

        // 3. Scan wp_posts for actual usage of `<!-- wp:acf/`
        global $wpdb;
        if (isset($wpdb) && !empty($post_types)) {
            $placeholders = implode(',', array_fill(0, count($post_types), '%s'));
            $sql = $wpdb->prepare(
                "SELECT ID, post_content FROM {$wpdb->posts}
                 WHERE post_type IN ({$placeholders})
                 AND post_status IN ('publish', 'draft', 'pending', 'private', 'future')
                 AND post_content LIKE %s",
                array_merge($post_types, ['%<!-- wp:acf/%'])
            );
            $rows = $wpdb->get_results($sql);
            if (is_array($rows)) {
                foreach ($rows as $row) {
                    $blocks = parse_blocks($row->post_content);
                    self::collect_acf_usage_from_tree($blocks, (int) $row->ID, $inventory);
                }
            }
        }

        // Enrich from ACF Pro field groups + service_handler templates and mark whether `dgb/<slug>` exists
        foreach ($inventory as $full => &$item) {
            $item['acf_fields'] = self::fetch_acf_pro_fields_for_block($full);
            foreach ($item['acf_fields'] as $f_name => $f_meta) {
                if (($f_meta['type'] ?? '') === 'repeater' && !empty($f_meta['sub_fields'])) {
                    $sub_names = array_keys($f_meta['sub_fields']);
                    $item['repeaters'][$f_name] = array_values(array_unique(
                        array_merge($item['repeaters'][$f_name] ?? [], $sub_names)
                    ));
                } else {
                    $item['fields'][] = $f_name;
                }
            }

            if (!empty($item['service_handler'])) {
                $src = self::fetch_service_handler_source($item['service_handler']);
                if ($src['found']) {
                    $item['legacy_template'] = $src['template_body'];
                    foreach ($src['fields'] as $f) {
                        if (!isset($item['repeaters'][$f])) {
                            $item['fields'][] = $f;
                        }
                    }
                }
            }
            $dgb_slug = self::sanitize_block_slug($item['slug']);
            $existing = $dgb_slug !== '' ? self::find_post_by_slug_and_type($dgb_slug, 'aw_gb_blocks') : null;
            $item['dgb_slug'] = $dgb_slug;
            $item['dgb_exists'] = (bool) $existing;
            $item['fields'] = array_values(array_unique($item['fields']));
            $item['suggested_mapping'] = self::infer_dgb_attribute_mapping($item['fields'], $item['repeaters']);
        }
        unset($item);

        ksort($inventory);
        return $inventory;
    }

    /**
     * Recursively collect `acf/*` block occurrences and data keys from parsed blocks.
     */
    private static function collect_acf_usage_from_tree(array $blocks, int $post_id, array &$inventory): void
    {
        foreach ($blocks as $block) {
            $name = $block['blockName'] ?? '';
            if (is_string($name) && strpos($name, 'acf/') === 0) {
                $slug = str_replace('acf/', '', $name);
                if (!isset($inventory[$name])) {
                    $inventory[$name] = [
                        'name'       => $name,
                        'slug'       => $slug,
                        'title'      => ucwords(str_replace(['-', '_'], ' ', $slug)),
                        'registered' => false,
                        'post_count' => 0,
                        'post_ids'   => [],
                        'fields'     => [],
                        'repeaters'  => [],
                    ];
                }
                if (!in_array($post_id, $inventory[$name]['post_ids'], true)) {
                    $inventory[$name]['post_ids'][] = $post_id;
                    $inventory[$name]['post_count']++;
                }

                $data = $block['attrs']['data'] ?? [];
                if (is_array($data)) {
                    $parsed = self::extract_clean_acf_fields($data);
                    foreach ($parsed['scalar_keys'] as $k) {
                        $inventory[$name]['fields'][] = $k;
                    }
                    foreach ($parsed['repeaters'] as $rep_name => $subkeys) {
                        if (!isset($inventory[$name]['repeaters'][$rep_name])) {
                            $inventory[$name]['repeaters'][$rep_name] = [];
                        }
                        $inventory[$name]['repeaters'][$rep_name] = array_values(array_unique(
                            array_merge($inventory[$name]['repeaters'][$rep_name], $subkeys)
                        ));
                    }
                }
            }

            if (!empty($block['innerBlocks'])) {
                self::collect_acf_usage_from_tree($block['innerBlocks'], $post_id, $inventory);
            }
        }
    }

    /**
     * Clean ACF block `data` array by removing `_field` keys and detecting repeaters.
     *
     * @return array{scalar_keys:string[], repeaters:array<string, string[]>, values:array}
     */
    public static function extract_clean_acf_fields(array $data): array
    {
        $scalar_keys = [];
        $repeaters = [];
        $values = [];
        $repeater_rows = [];

        foreach ($data as $k => $v) {
            if (!is_string($k) || strpos($k, '_') === 0) {
                continue;
            }
            // Detect ACF repeater pattern: `<prefix>_<digits>_<subkey>`
            if (preg_match('/^([a-zA-Z0-9-]+)_(\d+)_([a-zA-Z0-9_-]+)$/', $k, $m)) {
                $rep = $m[1];
                $idx = (int) $m[2];
                $sub = $m[3];
                if (!isset($repeaters[$rep])) {
                    $repeaters[$rep] = [];
                }
                if (!in_array($sub, $repeaters[$rep], true)) {
                    $repeaters[$rep][] = $sub;
                }
                $repeater_rows[$rep][$idx][$sub] = $v;
                continue;
            }

            $scalar_keys[] = $k;
            $values[$k] = $v;
        }

        // Remove the repeater count scalar if we also found its rows
        foreach ($repeater_rows as $rep => $rows) {
            ksort($rows);
            $values[$rep] = array_values($rows);
            $scalar_keys = array_values(array_diff($scalar_keys, [$rep]));
        }

        return [
            'scalar_keys' => $scalar_keys,
            'repeaters'   => $repeaters,
            'values'      => $values,
        ];
    }

    /**
     * Fetch the legacy template body and `template.data.*` fields from an ACF block's
     * `service_handler` (e.g. `gt_block.career.working_at_wpoets`).
     *
     * @return array{found:bool, template_body:string, fields:string[]}
     */
    public static function fetch_service_handler_source(string $service_handler): array
    {
        $parts = array_values(array_filter(array_map('trim', explode('.', $service_handler))));
        if (count($parts) < 2) {
            return ['found' => false, 'template_body' => '', 'fields' => []];
        }

        $handler_slug  = $parts[0];
        $module_slug   = $parts[1];
        $template_name = $parts[2] ?? 'main';

        $post_type = '';
        if (class_exists('\aw2_library')) {
            $handlers = &\aw2_library::get_array_ref('handlers');
            if (is_array($handlers) && !empty($handlers[$handler_slug]['post_type'])) {
                $post_type = (string) $handlers[$handler_slug]['post_type'];
            }
        }

        $post = null;
        if ($post_type !== '') {
            $post = self::find_post_by_slug_and_type($module_slug, $post_type);
        }

        if (!$post) {
            global $wpdb;
            if (isset($wpdb)) {
                $like = '%' . $wpdb->esc_like($handler_slug) . '%';
                $post = $wpdb->get_row($wpdb->prepare(
                    "SELECT ID, post_content FROM {$wpdb->posts}
                     WHERE post_name = %s AND post_status = 'publish' AND post_type LIKE %s
                     LIMIT 1",
                    $module_slug,
                    $like
                ));
            }
        }

        if (!$post || empty($post->post_content)) {
            return ['found' => false, 'template_body' => '', 'fields' => []];
        }

        $body = self::extract_named_template((string) $post->post_content, $template_name);
        if ($body === '') {
            $body = trim((string) $post->post_content);
        }

        $fields = self::extract_template_data_fields($body);

        // Also scan any referenced [v3uiblocks.<mod>.<tpl> ...] for php.get_field calls
        if (preg_match_all('/\[v3uiblocks\.([a-zA-Z0-9_-]+)\.([a-zA-Z0-9_-]+)/', $body, $vm, PREG_SET_ORDER)) {
            foreach ($vm as $call) {
                $ui_src = self::fetch_service_handler_source("v3uiblocks.{$call[1]}.{$call[2]}");
                if ($ui_src['found']) {
                    foreach ($ui_src['fields'] as $uf) {
                        $fields[] = $uf;
                    }
                }
            }
        }

        return [
            'found'         => true,
            'template_body' => $body,
            'fields'        => array_values(array_unique($fields)),
        ];
    }

    /**
     * Query ACF Pro field groups assigned to an `acf/` block (tries hyphenated & underscored names).
     *
     * @return array<string, array> Keyed by ACF field name
     */
    public static function fetch_acf_pro_fields_for_block(string $block_name): array
    {
        if (!function_exists('acf_get_field_groups') || !function_exists('acf_get_fields')) {
            return [];
        }

        $slug = preg_replace('/^acf\//i', '', trim($block_name));
        $candidates = array_values(array_unique([
            'acf/' . $slug,
            'acf/' . str_replace('-', '_', $slug),
            'acf/' . str_replace('_', '-', $slug),
        ]));

        $groups = [];
        foreach ($candidates as $cand) {
            $found = acf_get_field_groups(['block' => $cand]);
            if (is_array($found) && !empty($found)) {
                foreach ($found as $g) {
                    $groups[$g['key'] ?? $g['ID']] = $g;
                }
            }
        }

        $fields = [];
        foreach ($groups as $group) {
            $raw_fields = acf_get_fields($group);
            if (!is_array($raw_fields)) {
                continue;
            }
            foreach ($raw_fields as $f) {
                if (empty($f['name'])) {
                    continue;
                }
                $entry = [
                    'name'         => (string) $f['name'],
                    'label'        => (string) ($f['label'] ?? $f['name']),
                    'type'         => (string) ($f['type'] ?? 'text'),
                    'instructions' => trim((string) ($f['instructions'] ?? '')),
                    'choices'      => is_array($f['choices'] ?? null) ? $f['choices'] : [],
                    'post_type'    => (array) ($f['post_type'] ?? []),
                    'taxonomy'     => (string) ($f['taxonomy'] ?? ''),
                    'multiple'     => !empty($f['multiple']) || ($f['type'] ?? '') === 'relationship',
                ];
                if (!empty($f['sub_fields']) && is_array($f['sub_fields'])) {
                    $subs = [];
                    foreach ($f['sub_fields'] as $sf) {
                        if (!empty($sf['name'])) {
                            $subs[(string) $sf['name']] = [
                                'name'         => (string) $sf['name'],
                                'label'        => (string) ($sf['label'] ?? $sf['name']),
                                'type'         => (string) ($sf['type'] ?? 'text'),
                                'instructions' => trim((string) ($sf['instructions'] ?? '')),
                                'choices'      => is_array($sf['choices'] ?? null) ? $sf['choices'] : [],
                            ];
                        }
                    }
                    $entry['sub_fields'] = $subs;
                }
                $fields[$entry['name']] = $entry;
            }
        }

        return $fields;
    }

    /**
     * Extract `[templates.add <name>]...[/templates.add]` inner content.
     */
    public static function extract_named_template(string $content, string $template_name): string
    {
        $pattern = '/\[templates\.add\s+[\'"]?' . preg_quote($template_name, '/') . '[\'"]?\s*\](.*?)\[\/templates\.add\]/is';
        if (preg_match($pattern, $content, $m)) {
            return trim($m[1]);
        }
        return '';
    }

    /**
     * Extract field names referenced as `[template.data.<field> /]` or `[php.get_field p1="<field>" ...]`.
     *
     * @return string[]
     */
    public static function extract_template_data_fields(string $body): array
    {
        $fields = [];
        if (preg_match_all('/\[template\.data\.([a-zA-Z0-9_-]+)(?:\.[a-zA-Z0-9_-]+)?\s*\/?\]/', $body, $m)) {
            foreach ($m[1] as $f) {
                if ($f !== '') {
                    $fields[] = $f;
                }
            }
        }
        if (preg_match_all('/\[php\.get_field\b[^\]]*?\bp1=[\'"]([a-zA-Z0-9_-]+)[\'"][^\]]*\]/i', $body, $pm)) {
            foreach ($pm[1] as $f) {
                if ($f !== '') {
                    $fields[] = $f;
                }
            }
        }
        return array_values(array_unique($fields));
    }

    /**
     * Rewrite a legacy `gt_block.*` template body so `[template.data.<field> /]` and
     * `[php.get_field p1="<field>" set="<var>" /]` read from DGB's flat `[template.get content.<field> /]`.
     */
    public static function rewrite_legacy_render_template(string $legacy_body, array $field_map = []): string
    {
        $resolve_attr = function (string $field) use ($field_map): string {
            $mapped = $field_map[$field] ?? '';
            if ($mapped === '' || $mapped === '_skip') {
                return 'content.' . sanitize_key($field);
            }
            return $mapped;
        };

        $rewritten = preg_replace_callback(
            '/\[template\.data\.([a-zA-Z0-9_-]+)(\.[a-zA-Z0-9_-]+)?\s*(\/?)\]/',
            function ($m) use ($resolve_attr) {
                $attr = $resolve_attr($m[1]);
                $sub  = $m[2] ?? '';
                return '[template.get ' . $attr . $sub . ' /]';
            },
            trim($legacy_body)
        );

        // Rewrite [php.get_field p1="fields" set="template.fields" /] -> [template.get content.fields o.set="template.fields" /]
        $rewritten = preg_replace_callback(
            '/\[php\.get_field\b([^\]]*)\]/i',
            function ($m) use ($resolve_attr) {
                $attrs_str = $m[1];
                if (!preg_match('/\bp1=[\'"]([a-zA-Z0-9_-]+)[\'"]/i', $attrs_str, $pm)) {
                    return $m[0];
                }
                $attr = $resolve_attr($pm[1]);
                if (preg_match('/\b(?:o\.)?set=[\'"]([^\'"]+)[\'"]/i', $attrs_str, $sm)) {
                    return '[template.get ' . $attr . ' o.set="' . $sm[1] . '" /]';
                }
                return '[template.get ' . $attr . ' /]';
            },
            (string) $rewritten
        );

        $indented = preg_replace('/^/m', '  ', (string) $rewritten);
        return "<div [template.get wp.wrapper_attributes /]>\n{$indented}\n</div>";
    }

    /**
     * Infer flat `content.*` / `style.*` attribute mapping from ACF field names.
     */
    public static function infer_dgb_attribute_mapping(array $scalar_keys, array $repeaters = []): array
    {
        $mapping = [];
        foreach ($scalar_keys as $key) {
            $clean = sanitize_key($key);
            $ns = in_array(strtolower($clean), self::STYLE_KEYS, true) ? 'style' : 'content';
            $mapping[$key] = "{$ns}.{$clean}";
        }
        foreach (array_keys($repeaters) as $rep) {
            $clean = sanitize_key($rep);
            $mapping[$rep] = "content.{$clean}";
        }
        return $mapping;
    }

    /**
     * Map an ACF Pro field type (or infer from field name) to a DGB control field type.
     */
    public static function map_acf_type_to_dgb(string $acf_type, string $field_name = ''): string
    {
        switch (strtolower(trim($acf_type))) {
            case 'relationship':
            case 'post_object':
                return 'post-select';
            case 'taxonomy':
                return 'taxonomy-select';
            case 'select':
                return 'select';
            case 'radio':
            case 'button_group':
                return 'radio';
            case 'checkbox':
                return 'checkbox';
            case 'true_false':
                return 'toggle';
            case 'image':
                return 'image';
            case 'file':
                return 'file';
            case 'number':
            case 'range':
                return 'number';
            case 'textarea':
            case 'wysiwyg':
                return 'textarea';
            case 'repeater':
                return 'row_repeater';
            case 'text':
            case 'url':
            case 'email':
                return 'text';
        }

        if (preg_match('/(desc|description|text|body|content|html)/i', $field_name)) {
            return 'textarea';
        }
        if (preg_match('/(image|img|logo|photo|icon|media)/i', $field_name)) {
            return 'image';
        }
        return 'text';
    }

    /**
     * Generate a complete Awesome XP Single-File Component (SFC) for `aw_gb_blocks`.
     *
     * @param string $slug         Target dgb block slug (without `dgb/`)
     * @param string $title        Human-readable block title
     * @param array  $field_map    Map of old_key => target_attr (e.g. `content.title`, `style.variant`)
     * @param array  $repeaters    Map of repeater_key => subkeys[]
     * @param array  $extra_params Extra consolidation parameters (e.g. `['style.variant' => ['default' => 'standard', 'options' => ['standard','compact']]]`)
     */
    public static function generate_dgb_sfc(
        string $slug,
        string $title,
        array $field_map = [],
        array $repeaters = [],
        array $extra_params = [],
        string $legacy_template = '',
        array $meta = [],
        array $acf_fields = []
    ): string {
        $slug = self::sanitize_block_slug($slug);
        $title_esc = str_replace('"', "'", $title);
        $desc_esc = str_replace('"', "'", (string) ($meta['description'] ?? "Migrated from acf/{$slug}"));

        $content_fields = [];
        $style_fields = [];

        foreach ($field_map as $old_key => $target_attr) {
            $target_attr = trim((string) $target_attr);
            if ($target_attr === '' || $target_attr === '_skip') {
                continue;
            }
            $acf_meta = $acf_fields[$old_key] ?? [];
            $label = !empty($acf_meta['label']) ? (string) $acf_meta['label'] : ucwords(str_replace(['_', '-'], ' ', $old_key));
            $parts = explode('.', $target_attr, 2);
            $ns = $parts[0] ?? 'content';
            $name = $parts[1] ?? sanitize_key($old_key);

            if (isset($repeaters[$old_key]) || ($acf_meta['type'] ?? '') === 'repeater') {
                $sub_fields = [];
                $sub_meta_map = $acf_meta['sub_fields'] ?? [];
                $sub_keys = !empty($repeaters[$old_key]) ? $repeaters[$old_key] : array_keys($sub_meta_map);
                foreach ($sub_keys as $sub) {
                    $sf_meta = $sub_meta_map[$sub] ?? [];
                    $sf_type = self::map_acf_type_to_dgb((string) ($sf_meta['type'] ?? 'text'), (string) $sub);
                    $sub_def = [
                        'type'    => $sf_type,
                        'name'    => sanitize_key($sub),
                        'label'   => !empty($sf_meta['label']) ? (string) $sf_meta['label'] : ucwords(str_replace(['_', '-'], ' ', $sub)),
                        'default' => '',
                    ];
                    if (!empty($sf_meta['instructions'])) {
                        $sub_def['help'] = (string) $sf_meta['instructions'];
                    }
                    $sub_fields[] = $sub_def;
                }
                $def = [
                    'type'            => 'row_repeater',
                    'name'            => $name,
                    'label'           => $label,
                    'attr_name'       => $target_attr,
                    'repeater_fields' => $sub_fields,
                ];
                if (!empty($acf_meta['instructions'])) {
                    $def['help'] = (string) $acf_meta['instructions'];
                }
            } else {
                $acf_type = (string) ($acf_meta['type'] ?? '');
                $type = self::map_acf_type_to_dgb($acf_type, $old_key);
                $def = [
                    'type'      => $type,
                    'name'      => $name,
                    'label'     => $label,
                    'attr_name' => $target_attr,
                    'default'   => ($type === 'toggle') ? false : '',
                ];
                if (!empty($acf_meta['instructions'])) {
                    $def['help'] = (string) $acf_meta['instructions'];
                }
                if ($type === 'post-select') {
                    $pts = array_values(array_filter((array) ($acf_meta['post_type'] ?? [])));
                    $pt  = $pts[0] ?? 'post';
                    $def['post_type'] = $pt;
                    $def['multiple']  = !empty($acf_meta['multiple']);
                    if (function_exists('get_post_type_object')) {
                        $pto = get_post_type_object($pt);
                        if ($pto && !empty($pto->show_in_rest)) {
                            $def['rest_base'] = !empty($pto->rest_base) ? (string) $pto->rest_base : $pt;
                        }
                    }
                } elseif ($type === 'taxonomy-select') {
                    $def['taxonomy'] = !empty($acf_meta['taxonomy']) ? (string) $acf_meta['taxonomy'] : 'category';
                    $def['multiple'] = !empty($acf_meta['multiple']);
                } elseif (in_array($type, ['select', 'radio', 'checkbox'], true) && !empty($acf_meta['choices'])) {
                    $opts = [];
                    foreach ($acf_meta['choices'] as $val => $lbl) {
                        $opts[] = ['label' => (string) $lbl, 'value' => (string) $val];
                    }
                    $def['options'] = $opts;
                }
            }

            if ($ns === 'style') {
                $def['show_in_sidebar'] = true;
                $style_fields[] = $def;
            } else {
                $content_fields[] = $def;
            }
        }

        // Add any extra consolidation parameters (e.g. style.variant)
        foreach ($extra_params as $attr => $cfg) {
            $parts = explode('.', $attr, 2);
            $ns = $parts[0] ?? 'style';
            $name = $parts[1] ?? sanitize_key($attr);
            $options = [];
            foreach ((array) ($cfg['options'] ?? []) as $opt) {
                $opt_val = trim((string) $opt);
                if ($opt_val !== '') {
                    $options[] = ['label' => ucwords(str_replace(['-', '_'], ' ', $opt_val)), 'value' => $opt_val];
                }
            }
            $def = [
                'type'      => !empty($options) ? 'select' : 'text',
                'name'      => $name,
                'label'     => ucwords(str_replace(['-', '_'], ' ', $name)),
                'attr_name' => $attr,
                'default'   => (string) ($cfg['default'] ?? ''),
            ];
            if (!empty($options)) {
                $def['options'] = $options;
            }
            if ($ns === 'style') {
                $def['show_in_sidebar'] = true;
                $style_fields[] = $def;
            } else {
                $content_fields[] = $def;
            }
        }

        // Build controls XML/shortcode blocks
        $controls_xml = [];
        $controls_xml[] = "    [sections new]";
        $controls_xml[] = "      [name _value='section_content' /]";
        $controls_xml[] = "      [title _value=\"Content\" /]";
        foreach ($content_fields as $f) {
            $json = wp_json_encode($f, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
            $controls_xml[] = "      [fields new]\n{$json}\n      [/fields]";
        }
        $controls_xml[] = "    [/sections]";

        if (!empty($style_fields)) {
            $controls_xml[] = "    [sections new]";
            $controls_xml[] = "      [name _value='section_style' /]";
            $controls_xml[] = "      [title _value=\"Appearance\" /]";
            $controls_xml[] = "      [sidebar _value=\"true\" /]";
            foreach ($style_fields as $f) {
                $json = wp_json_encode($f, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
                $controls_xml[] = "      [fields new]\n{$json}\n      [/fields]";
            }
            $controls_xml[] = "    [/sections]";
        }

        // Build render template: preserve legacy service_handler template if available
        if (trim($legacy_template) !== '') {
            $render_str = self::rewrite_legacy_render_template($legacy_template, $field_map);
        } else {
            $render_lines = [];
            $render_lines[] = '<div [template.get wp.wrapper_attributes /]>';
            foreach ($content_fields as $f) {
                $attr = $f['attr_name'];
                if ($f['type'] === 'row_repeater') {
                    $render_lines[] = "  [loop.@item template.{$attr}]";
                    $render_lines[] = "    <div class=\"awx-item\">";
                    foreach ($f['repeater_fields'] ?? [] as $sf) {
                        $render_lines[] = "      <span>[env.@item.item.{$sf['name']} /]</span>";
                    }
                    $render_lines[] = "    </div>";
                    $render_lines[] = "  [/loop.@item]";
                } elseif ($f['type'] === 'image') {
                    $render_lines[] = "  [c.not_empty template.{$attr}.url]";
                    $render_lines[] = "    <img src=\"[template.get {$attr}.url /]\" alt=\"[template.get {$attr}.alt /]\" loading=\"lazy\" />";
                    $render_lines[] = "  [/c.not_empty]";
                } else {
                    $render_lines[] = "  <div class=\"awx-field-{$f['name']}\">[template.get {$attr} /]</div>";
                }
            }
            $render_lines[] = '  [template.get content.innerblocks /]';
            $render_lines[] = '</div>';
            $render_str = implode("\n", $render_lines);
        }

        $controls_str = implode("\n", $controls_xml);

        return <<<SFC
[templates.add register]
  [gt_blocks.register]
    [config]
      [name]{$slug}[/name]
      [title]{$title_esc}[/title]
      [icon]layout[/icon]
      [category]awesome-blocks[/category]
      [description]{$desc_esc}[/description]
      [sidebar_tabs]section_style,section_advanced[/sidebar_tabs]
    [/config]
    [render_service   _value="gb_blocks.{$slug}.render" /]
    [controls_service _value="gb_blocks.{$slug}.controls" /]
    [styles_service   _value="gb_blocks.{$slug}.styles" /]
    [scripts_service  _value="gb_blocks.{$slug}.scripts" /]
  [/gt_blocks.register]
[/templates.add]

[templates.add controls]
  [arr.create o.set='template.controls']
{$controls_str}
  [/arr.create]
  [template.return template.controls /]
[/templates.add]

[templates.add styles]
@layer blocks {
  .wp-block-dgb-{$slug} {
    padding: var(--awx-space-block-padding, 2rem);
    color: var(--awx-color-text);
  }
}
[/templates.add]

[templates.add render]
{$render_str}
[/templates.add]
SFC;
    }

    /**
     * Create or update a `dgb/` block post in `aw_gb_blocks`.
     *
     * @return array{ok:bool, post_id:int, action:string, message:string}
     */
    public static function create_dgb_block_post(string $slug, string $title, string $sfc, string $migrated_from = '', bool $recompile = true): array
    {
        $slug = self::sanitize_block_slug($slug);
        if ($slug === '') {
            return ['ok' => false, 'post_id' => 0, 'action' => 'error', 'message' => 'Invalid block slug (must contain [a-z0-9-]).'];
        }
        $existing = self::find_post_by_slug_and_type($slug, 'aw_gb_blocks');
        $slashed_sfc = function_exists('wp_slash') ? wp_slash($sfc) : $sfc;

        if ($existing && ($existing->post_type ?? '') === 'aw_gb_blocks') {
            $res = wp_update_post([
                'ID'           => $existing->ID,
                'post_title'   => $title,
                'post_content' => $slashed_sfc,
                'post_status'  => 'publish',
            ], true);
            $action = 'updated';
        } else {
            $res = wp_insert_post([
                'post_type'    => 'aw_gb_blocks',
                'post_name'    => $slug,
                'post_title'   => $title,
                'post_status'  => 'publish',
                'post_content' => $slashed_sfc,
            ], true);
            $action = 'created';
        }

        if (is_wp_error($res)) {
            return ['ok' => false, 'post_id' => 0, 'action' => 'error', 'message' => $res->get_error_message()];
        }

        $post_id = (int) $res;
        if ($migrated_from !== '') {
            update_post_meta($post_id, '_awx_migrated_from_acf', $migrated_from);
        }

        if ($recompile && function_exists('\DynamicGutenbergBlocks\dgb')) {
            $dgb = \DynamicGutenbergBlocks\dgb();
            $dgb->invalidate_registry();
            $dgb->recompile_single_block_assets($slug);
        }

        return [
            'ok'      => true,
            'post_id' => $post_id,
            'action'  => $action,
            'message' => "DGB block `dgb/{$slug}` {$action} (Post #{$post_id}).",
        ];
    }

    /**
     * Scan posts/pages/patterns that contain `<!-- wp:acf/... -->` blocks.
     */
    public static function scan_pages_with_acf_blocks(array $post_types = ['page', 'post', 'wp_block']): array
    {
        global $wpdb;
        if (!isset($wpdb) || empty($post_types)) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($post_types), '%s'));
        $sql = $wpdb->prepare(
            "SELECT ID, post_title, post_type, post_status, post_content FROM {$wpdb->posts}
             WHERE post_type IN ({$placeholders})
             AND post_status IN ('publish', 'draft', 'pending', 'private', 'future')
             AND post_content LIKE %s
             ORDER BY post_type ASC, ID ASC",
            array_merge($post_types, ['%<!-- wp:acf/%'])
        );

        $rows = $wpdb->get_results($sql);
        $pages = [];
        if (!is_array($rows)) {
            return [];
        }

        foreach ($rows as $row) {
            $blocks = parse_blocks($row->post_content);
            $found = [];
            self::collect_block_names($blocks, $found);
            if (empty($found)) {
                continue;
            }
            $has_backup = get_post_meta((int) $row->ID, '_awx_pre_migration_content', true) !== '';
            $pages[] = [
                'ID'          => (int) $row->ID,
                'title'       => $row->post_title ?: "(Untitled #{$row->ID})",
                'post_type'   => $row->post_type,
                'post_status' => $row->post_status,
                'edit_url'    => function_exists('get_edit_post_link') ? get_edit_post_link((int) $row->ID, 'raw') : '',
                'acf_blocks'  => array_count_values($found),
                'has_backup'  => $has_backup,
            ];
        }

        return $pages;
    }

    private static function collect_block_names(array $blocks, array &$found): void
    {
        foreach ($blocks as $block) {
            $name = $block['blockName'] ?? '';
            if (is_string($name) && strpos($name, 'acf/') === 0) {
                $found[] = $name;
            }
            if (!empty($block['innerBlocks'])) {
                self::collect_block_names($block['innerBlocks'], $found);
            }
        }
    }

    /**
     * Convert ACF block `data` array into flat DGB attributes using field_map and extra_params.
     */
    public static function convert_acf_attrs_to_dgb(array $acf_data, array $field_map, array $extra_params = []): array
    {
        $parsed = self::extract_clean_acf_fields($acf_data);
        $values = $parsed['values'];
        $attrs = [];

        foreach ($values as $old_key => $val) {
            if (isset($field_map[$old_key])) {
                $target = trim((string) $field_map[$old_key]);
                if ($target === '' || $target === '_skip') {
                    continue;
                }
            } else {
                $clean = sanitize_key($old_key);
                $ns = in_array(strtolower($clean), self::STYLE_KEYS, true) ? 'style' : 'content';
                $target = "{$ns}.{$clean}";
            }
            $attrs[$target] = $val;
        }

        foreach ($extra_params as $attr => $val) {
            if ($val !== '' && !isset($attrs[$attr])) {
                $attrs[$attr] = $val;
            }
        }

        return $attrs;
    }

    /**
     * Migrate (or dry-run preview) all `acf/` blocks on a given post to `dgb/` blocks.
     *
     * @param array<string, array> $block_mappings Keyed by `acf/<slug>` => ['target' => 'dgb/<slug>', 'field_map' => [...], 'extra_attrs' => [...]]
     */
    public static function migrate_post_blocks(int $post_id, array $block_mappings, bool $dry_run = true): array
    {
        $post = get_post($post_id);
        if (!$post) {
            return ['ok' => false, 'changed' => 0, 'message' => "Post #{$post_id} not found."];
        }

        $blocks = parse_blocks($post->post_content);
        $changed = 0;
        $migrated_tree = self::walk_and_replace_blocks($blocks, $block_mappings, $changed);
        $new_content = serialize_blocks($migrated_tree);

        if ($dry_run) {
            return [
                'ok'          => true,
                'dry_run'     => true,
                'post_id'     => $post_id,
                'changed'     => $changed,
                'old_content' => $post->post_content,
                'new_content' => $new_content,
                'message'     => "Dry-run: {$changed} block(s) would be replaced in Post #{$post_id}.",
            ];
        }

        if ($changed === 0) {
            return [
                'ok'      => true,
                'dry_run' => false,
                'post_id' => $post_id,
                'changed' => 0,
                'message' => "No matching `acf/` blocks replaced in Post #{$post_id}.",
            ];
        }

        // Save one-time pre-migration backup
        if (get_post_meta($post_id, '_awx_pre_migration_content', true) === '') {
            update_post_meta($post_id, '_awx_pre_migration_content', wp_slash($post->post_content));
        }

        $res = wp_update_post([
            'ID'           => $post_id,
            'post_content' => wp_slash($new_content),
        ], true);

        if (is_wp_error($res)) {
            return ['ok' => false, 'changed' => 0, 'message' => $res->get_error_message()];
        }

        return [
            'ok'      => true,
            'dry_run' => false,
            'post_id' => $post_id,
            'changed' => $changed,
            'message' => "Replaced {$changed} block(s) in Post #{$post_id} (backup saved).",
        ];
    }

    private static function walk_and_replace_blocks(array $blocks, array $block_mappings, int &$changed): array
    {
        foreach ($blocks as &$block) {
            $name = $block['blockName'] ?? '';
            $map = null;
            if (is_string($name) && strpos($name, 'acf/') === 0) {
                if (isset($block_mappings[$name])) {
                    $map = $block_mappings[$name];
                } else {
                    // Fallback: match by normalized slug (handles _ vs - differences in CPT content)
                    $norm_name = self::sanitize_block_slug($name);
                    foreach ($block_mappings as $m_key => $m_cfg) {
                        if (self::sanitize_block_slug((string) $m_key) === $norm_name) {
                            $map = $m_cfg;
                            break;
                        }
                    }
                }
            }

            if ($map !== null) {
                $target = trim((string) ($map['target'] ?? ''));
                $target_slug = self::sanitize_block_slug($target);
                if ($target_slug !== '') {
                    $target = 'dgb/' . $target_slug;
                    $orig_attrs = is_array($block['attrs'] ?? null) ? $block['attrs'] : [];
                    $acf_data = $orig_attrs['data'] ?? [];
                    $new_attrs = self::convert_acf_attrs_to_dgb(
                        is_array($acf_data) ? $acf_data : [],
                        $map['field_map'] ?? [],
                        $map['extra_attrs'] ?? []
                    );
                    // Preserve standard Gutenberg wrapper attributes if present
                    foreach (['align', 'className', 'anchor'] as $wp_attr) {
                        if (!empty($orig_attrs[$wp_attr]) && !isset($new_attrs[$wp_attr])) {
                            $new_attrs[$wp_attr] = $orig_attrs[$wp_attr];
                        }
                    }
                    $block['blockName'] = $target;
                    $block['attrs'] = $new_attrs;
                    $block['innerHTML'] = '';
                    $block['innerContent'] = [];
                    $changed++;
                }
            }

            if (!empty($block['innerBlocks'])) {
                $block['innerBlocks'] = self::walk_and_replace_blocks($block['innerBlocks'], $block_mappings, $changed);
            }
        }
        unset($block);
        return $blocks;
    }

    /**
     * Rollback a migrated post using its `_awx_pre_migration_content` backup.
     */
    public static function rollback_post(int $post_id): array
    {
        $backup = get_post_meta($post_id, '_awx_pre_migration_content', true);
        if ($backup === '') {
            return ['ok' => false, 'message' => "No pre-migration backup found for Post #{$post_id}."];
        }

        $res = wp_update_post([
            'ID'           => $post_id,
            'post_content' => wp_slash($backup),
        ], true);

        if (is_wp_error($res)) {
            return ['ok' => false, 'message' => $res->get_error_message()];
        }

        delete_post_meta($post_id, '_awx_pre_migration_content');
        return ['ok' => true, 'message' => "Restored Post #{$post_id} to pre-migration content."];
    }
}
