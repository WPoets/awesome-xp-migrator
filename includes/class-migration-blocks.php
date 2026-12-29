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
    public static function discover_acf_blocks(array $post_types = ['page', 'post', 'wp_block'], bool $include_backup_schema = false): array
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

        // 3b. Optionally enrich schema metadata (fields, repeaters, nested_repeaters, array_fields,
        //     observed field_xxx keys) from `_awx_pre_migration_content` backups so regenerating blocks
        //     after Step 7 page migration never drops repeater/array/field-key definitions.
        if ($include_backup_schema && isset($wpdb)) {
            $backup_sql = $wpdb->prepare(
                "SELECT p.ID, pm.meta_value AS backup_content
                 FROM {$wpdb->posts} p
                 INNER JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id
                 WHERE pm.meta_key = %s
                 AND pm.meta_value LIKE %s
                 AND p.post_status != 'trash'",
                '_awx_pre_migration_content',
                '%<!-- wp:acf/%'
            );
            $backup_rows = $wpdb->get_results($backup_sql);
            if (is_array($backup_rows)) {
                $backup_inv = [];
                foreach ($backup_rows as $brow) {
                    $b_blocks = parse_blocks((string) $brow->backup_content);
                    self::collect_acf_usage_from_tree($b_blocks, (int) $brow->ID, $backup_inv);
                }
                foreach ($backup_inv as $bfull => $bentry) {
                    if (!isset($inventory[$bfull])) {
                        $inventory[$bfull] = [
                            'name'            => $bfull,
                            'slug'            => $bentry['slug'],
                            'title'           => $bentry['title'],
                            'description'     => '',
                            'icon'            => 'layout',
                            'service_handler' => '',
                            'legacy_template' => '',
                            'registered'      => false,
                            'post_count'      => 0,
                            'post_ids'        => [],
                            'fields'          => $bentry['fields'] ?? [],
                            'repeaters'       => $bentry['repeaters'] ?? [],
                            'array_fields'    => $bentry['array_fields'] ?? [],
                            'nested_repeaters' => $bentry['nested_repeaters'] ?? [],
                            '_observed_field_keys' => $bentry['_observed_field_keys'] ?? [],
                        ];
                    } else {
                        $inventory[$bfull]['fields'] = array_values(array_unique(array_merge(
                            $inventory[$bfull]['fields'] ?? [],
                            $bentry['fields'] ?? []
                        )));
                        $inventory[$bfull]['array_fields'] = array_values(array_unique(array_merge(
                            $inventory[$bfull]['array_fields'] ?? [],
                            $bentry['array_fields'] ?? []
                        )));
                        foreach (($bentry['repeaters'] ?? []) as $rep_k => $rep_subs) {
                            $inventory[$bfull]['repeaters'][$rep_k] = array_values(array_unique(array_merge(
                                $inventory[$bfull]['repeaters'][$rep_k] ?? [],
                                $rep_subs
                            )));
                        }
                        foreach (($bentry['nested_repeaters'] ?? []) as $rep_k => $n_map) {
                            foreach ($n_map as $n_sub => $n_keys) {
                                $inventory[$bfull]['nested_repeaters'][$rep_k][$n_sub] = array_values(array_unique(array_merge(
                                    $inventory[$bfull]['nested_repeaters'][$rep_k][$n_sub] ?? [],
                                    $n_keys
                                )));
                            }
                        }
                        foreach (($bentry['_observed_field_keys'] ?? []) as $ok => $ov) {
                            if (!isset($inventory[$bfull]['_observed_field_keys'][$ok])) {
                                $inventory[$bfull]['_observed_field_keys'][$ok] = $ov;
                            }
                        }
                    }
                }
            }
        }

        // Share registered metadata (e.g. `service_handler`, `description`) with slug-equivalent entries
        // such as `acf/why-choose-us-block-` (from post_content) vs `acf/why-choose-us-block` (registered).
        $meta_by_norm = [];
        foreach ($inventory as $full => $entry) {
            $norm = self::sanitize_block_slug($full);
            if ($norm !== '' && !empty($entry['service_handler'])) {
                $meta_by_norm[$norm] = $entry;
            }
        }
        foreach ($inventory as $full => &$entry) {
            $norm = self::sanitize_block_slug($full);
            if ($norm !== '' && isset($meta_by_norm[$norm])) {
                $src_entry = $meta_by_norm[$norm];
                if (empty($entry['service_handler']) && !empty($src_entry['service_handler'])) {
                    $entry['service_handler'] = $src_entry['service_handler'];
                }
                if (empty($entry['description']) && !empty($src_entry['description'])) {
                    $entry['description'] = $src_entry['description'];
                }
                if (!empty($src_entry['registered']) && !empty($src_entry['title'])) {
                    $entry['title'] = $src_entry['title'];
                }
            }
        }
        unset($entry);

        // Enrich from ACF Pro field groups + service_handler templates and mark whether `dgb/<slug>` exists
        foreach ($inventory as $full => &$item) {
            $item['acf_fields'] = self::fetch_acf_pro_fields_for_block($full);

            // Collect known repeater subfield names/keys so observed companion keys from repeater rows
            // never leak into top-level `fields` or `acf_fields`.
            $repeater_sub_names = [];
            $repeater_sub_keys = [];
            $collect_rep_subs = function (array $sub_map) use (&$collect_rep_subs, &$repeater_sub_names, &$repeater_sub_keys): void {
                foreach ($sub_map as $sn => $sm) {
                    $repeater_sub_names[] = (string) $sn;
                    if (!empty($sm['key'])) {
                        $repeater_sub_keys[] = (string) $sm['key'];
                    }
                    if (!empty($sm['sub_fields']) && is_array($sm['sub_fields'])) {
                        $collect_rep_subs($sm['sub_fields']);
                    }
                }
            };
            foreach ($item['acf_fields'] as $f_name => $f_meta) {
                if (($f_meta['type'] ?? '') === 'repeater' && !empty($f_meta['sub_fields'])) {
                    $collect_rep_subs($f_meta['sub_fields']);
                    $sub_names = array_keys($f_meta['sub_fields']);
                    $item['repeaters'][$f_name] = array_values(array_unique(
                        array_merge($item['repeaters'][$f_name] ?? [], $sub_names)
                    ));
                }
            }
            foreach ($item['repeaters'] as $rep_subs) {
                foreach ($rep_subs as $sn) {
                    $repeater_sub_names[] = (string) $sn;
                }
            }
            $repeater_sub_names = array_values(array_unique($repeater_sub_names));
            $repeater_sub_keys  = array_values(array_unique($repeater_sub_keys));

            // Also resolve any field_<key> references observed directly in block data (handles
            // blocks stored with raw field_xxx keys or field groups missed by block location lookup).
            foreach (($item['_observed_field_keys'] ?? []) as $obs_name => $obs_key) {
                if (in_array($obs_key, $repeater_sub_keys, true)) {
                    continue;
                }
                if (!isset($item['acf_fields'][$obs_name])) {
                    $resolved = self::resolve_acf_field_by_key($obs_key);
                    if ($resolved) {
                        if (in_array($resolved['name'], $repeater_sub_names, true) && !isset($item['acf_fields'][$resolved['name']])) {
                            continue;
                        }
                        $item['acf_fields'][$resolved['name']] = $resolved;
                        if ($obs_name !== $resolved['name']) {
                            $item['acf_fields'][$obs_name] = $resolved;
                        }
                    }
                }
            }
            unset($item['_observed_field_keys']);

            $top_acf_names = [];
            foreach ($item['acf_fields'] as $f_name => $f_meta) {
                if (($f_meta['type'] ?? '') === 'repeater' && !empty($f_meta['sub_fields'])) {
                    $sub_names = array_keys($f_meta['sub_fields']);
                    $item['repeaters'][$f_name] = array_values(array_unique(
                        array_merge($item['repeaters'][$f_name] ?? [], $sub_names)
                    ));
                } elseif (!in_array($f_name, $repeater_sub_names, true)) {
                    $item['fields'][] = $f_name;
                    $top_acf_names[] = $f_name;
                }
            }

            if (!empty($item['service_handler'])) {
                $src = self::fetch_service_handler_source($item['service_handler']);
                if ($src['found']) {
                    $item['legacy_template'] = $src['template_body'];
                    foreach ($src['fields'] as $f) {
                        if (!isset($item['repeaters'][$f]) && !in_array($f, $repeater_sub_names, true)) {
                            $item['fields'][] = $f;
                        }
                    }
                }
            }

            // Prune any repeater count keys, repeater-row flattened keys (`<rep>_<idx>_...`),
            // or pure repeater subfield names from top-level `fields`.
            $rep_names = array_keys($item['repeaters']);
            $item['fields'] = array_values(array_filter(array_unique($item['fields']), function ($f) use ($rep_names, $repeater_sub_names, $top_acf_names) {
                if (in_array($f, $rep_names, true)) {
                    return false;
                }
                if (in_array($f, $repeater_sub_names, true) && !in_array($f, $top_acf_names, true)) {
                    return false;
                }
                foreach ($rep_names as $rn) {
                    if (preg_match('/^' . preg_quote($rn, '/') . '_\d+_/', (string) $f)) {
                        return false;
                    }
                }
                return true;
            }));

            $dgb_slug = self::sanitize_block_slug($item['slug']);
            $existing = $dgb_slug !== '' ? self::find_post_by_slug_and_type($dgb_slug, 'aw_gb_blocks') : null;
            $item['dgb_slug'] = $dgb_slug;
            $item['dgb_exists'] = (bool) $existing;
            $item['array_fields'] = array_values(array_unique($item['array_fields'] ?? []));
            $item['nested_repeaters'] = $item['nested_repeaters'] ?? [];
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
                        if (isset($parsed['values'][$k]) && is_array($parsed['values'][$k])) {
                            $inventory[$name]['array_fields'][] = $k;
                        }
                    }
                    foreach (($parsed['field_keys'] ?? []) as $fk_name => $fk_key) {
                        $inventory[$name]['_observed_field_keys'][$fk_name] = $fk_key;
                    }
                    foreach ($parsed['repeaters'] as $rep_name => $subkeys) {
                        if (!isset($inventory[$name]['repeaters'][$rep_name])) {
                            $inventory[$name]['repeaters'][$rep_name] = [];
                        }
                        $inventory[$name]['repeaters'][$rep_name] = array_values(array_unique(
                            array_merge($inventory[$name]['repeaters'][$rep_name], $subkeys)
                        ));
                    }
                    foreach (($parsed['nested_repeaters'] ?? []) as $rep_name => $nested_map) {
                        foreach ($nested_map as $nested_sub => $nested_keys) {
                            $inventory[$name]['nested_repeaters'][$rep_name][$nested_sub] = array_values(array_unique(
                                array_merge($inventory[$name]['nested_repeaters'][$rep_name][$nested_sub] ?? [], $nested_keys)
                            ));
                        }
                    }
                }
            }

            if (!empty($block['innerBlocks'])) {
                self::collect_acf_usage_from_tree($block['innerBlocks'], $post_id, $inventory);
            }
        }
    }

    /**
     * In-memory cache of resolved ACF fields keyed by `field_...` key.
     *
     * @var array<string, ?array>
     */
    private static array $acf_field_cache = [];

    /**
     * Normalize an ACF Pro field array into migrator metadata.
     */
    private static function normalize_acf_field_meta(array $f): array
    {
        $ftype  = (string) ($f['type'] ?? 'text');
        $tax_ft = (string) ($f['field_type'] ?? '');
        $is_multi = !empty($f['multiple'])
            || $ftype === 'relationship'
            || $ftype === 'checkbox'
            || ($ftype === 'taxonomy' && in_array($tax_ft, ['multi_select', 'checkbox'], true));

        $entry = [
            'key'          => (string) ($f['key'] ?? ''),
            'name'         => (string) $f['name'],
            'label'        => (string) ($f['label'] ?? $f['name']),
            'type'         => $ftype,
            'instructions' => trim((string) ($f['instructions'] ?? '')),
            'choices'      => is_array($f['choices'] ?? null) ? $f['choices'] : [],
            'post_type'    => (array) ($f['post_type'] ?? []),
            'taxonomy'      => (string) ($f['taxonomy'] ?? ''),
            'multiple'      => $is_multi,
            'return_format' => strtolower((string) ($f['return_format'] ?? '')),
        ];

        if (!empty($f['sub_fields']) && is_array($f['sub_fields'])) {
            $subs = [];
            foreach ($f['sub_fields'] as $sf) {
                if (!empty($sf['name'])) {
                    $subs[(string) $sf['name']] = self::normalize_acf_field_meta($sf);
                }
            }
            $entry['sub_fields'] = $subs;
        }

        return $entry;
    }

    /**
     * Check whether a string looks like an ACF field key (`field_...`).
     */
    private static function is_acf_field_key(string $key): bool
    {
        return preg_match('/^field_[a-zA-Z0-9_-]+$/', $key) === 1;
    }

    /**
     * Resolve an ACF `field_...` key to its normalized field metadata via `acf_get_field()`.
     */
    public static function resolve_acf_field_by_key(string $field_key): ?array
    {
        if (!self::is_acf_field_key($field_key)) {
            return null;
        }
        if (array_key_exists($field_key, self::$acf_field_cache)) {
            return self::$acf_field_cache[$field_key];
        }
        if (!function_exists('acf_get_field')) {
            self::$acf_field_cache[$field_key] = null;
            return null;
        }
        $f = acf_get_field($field_key);
        if (!is_array($f) || empty($f['name'])) {
            self::$acf_field_cache[$field_key] = null;
            return null;
        }
        $meta = self::normalize_acf_field_meta($f);
        self::$acf_field_cache[$field_key] = $meta;
        return $meta;
    }

    /**
     * Clean ACF block `data` array by removing `_field` keys, resolving raw `field_<key>` keys,
     * and recursively parsing 1-level and nested ACF repeaters (including underscore repeater names).
     *
     * @return array{scalar_keys:string[], repeaters:array<string, string[]>, nested_repeaters:array<string, array<string, string[]>>, values:array, field_keys:array<string, string>, raw_aliases:array<string, string>}
     */
    public static function extract_clean_acf_fields(array $data): array
    {
        $scalar_keys = [];
        $repeaters = [];
        $nested_repeaters = [];
        $values = [];
        $raw_repeater_rows = [];
        $field_keys = [];
        $key_to_name = [];
        $raw_aliases = [];

        // Identify prefixes that correspond to ACF repeaters (count key `<rep>` or row 0 `<rep>_0_...`)
        $is_repeater_prefix = function (string $prefix) use ($data): bool {
            if (isset($data[$prefix]) && is_numeric($data[$prefix])) {
                return true;
            }
            $head = $prefix . '_0_';
            foreach ($data as $dk => $_dv) {
                if (is_string($dk) && strpos($dk, $head) === 0) {
                    return true;
                }
            }
            return false;
        };

        // Match `<repeater>_<row_index>_<sub_key>` while supporting repeater names ending in `_<digits>`
        // (e.g. `block_1_0_icon` -> `block_1`, row `0`, `icon`) AND nested repeaters
        // (e.g. `parent_tabs_0_child_tabs_1_name` -> `parent_tabs`, row `0`, `child_tabs_1_name`).
        // Uses a positive lookahead so overlapping `_1_0_` tokens are ALL considered.
        $match_repeater_row = function (string $key) use ($is_repeater_prefix): ?array {
            if (!preg_match_all('/(?=(_(\d+)_))/', $key, $matches, PREG_OFFSET_CAPTURE)) {
                return null;
            }
            $candidates = [];
            foreach ($matches[1] as $i => $full_hit) {
                $offset = (int) $full_hit[1];
                $token_len = strlen($full_hit[0]);
                $prefix = substr($key, 0, $offset);
                $idx = (string) $matches[2][$i][0];
                $sub = substr($key, $offset + $token_len);
                if ($prefix === '' || $sub === '') {
                    continue;
                }
                if ($is_repeater_prefix($prefix)) {
                    $candidates[] = ['rep' => $prefix, 'idx' => (int) $idx, 'sub' => $sub];
                }
            }
            if (empty($candidates)) {
                return null;
            }
            // Prefer the leftmost valid split whose subkey does not begin with `<digits>_`
            // (so if both `block` and `block_1` exist, `block_1_0_icon` resolves to `block_1[0][icon]`).
            foreach ($candidates as $cand) {
                if (preg_match('/^\d+_/', $cand['sub']) !== 1) {
                    return $cand;
                }
            }
            return $candidates[0];
        };

        // First pass: extract top-level companion `_fieldname => field_xxx` pairs (skip repeater-row keys)
        foreach ($data as $k => $v) {
            if (is_string($k) && strpos($k, '_') === 0 && is_string($v) && self::is_acf_field_key($v)) {
                $clean_name = substr($k, 1);
                if ($clean_name === '') {
                    continue;
                }
                if ($match_repeater_row($clean_name) !== null) {
                    continue;
                }
                $field_keys[$clean_name] = $v;
                $key_to_name[$v] = $clean_name;
            }
        }

        $resolve_key = function (string $k) use ($key_to_name, &$field_keys): string {
            if (self::is_acf_field_key($k)) {
                if (isset($key_to_name[$k])) {
                    return $key_to_name[$k];
                }
                $resolved = self::resolve_acf_field_by_key($k);
                if ($resolved && !empty($resolved['name'])) {
                    $field_keys[$resolved['name']] = $k;
                    return $resolved['name'];
                }
                // Still record raw field_... key so Step 4/5 can look up its ACF metadata if available
                $field_keys[$k] = $k;
            }
            return $k;
        };

        foreach ($data as $k => $v) {
            if (!is_string($k)) {
                continue;
            }
            $is_meta_underscore = strpos($k, '_') === 0;
            $check_k = $is_meta_underscore ? substr($k, 1) : $k;

            // Detect ACF repeater pattern (supports underscores, digit-suffixed names, and nested repeaters)
            $rep_match = $match_repeater_row($check_k);
            if ($rep_match !== null) {
                $rep = $resolve_key($rep_match['rep']);
                $idx = $rep_match['idx'];
                $sub_key = ($is_meta_underscore ? '_' : '') . $rep_match['sub'];
                $raw_repeater_rows[$rep][$idx][$sub_key] = $v;
                continue;
            }

            if ($is_meta_underscore) {
                continue;
            }

            $resolved_k = $resolve_key($k);
            if ($resolved_k !== $k) {
                $raw_aliases[$resolved_k] = $k;
            }
            $scalar_keys[] = $resolved_k;
            if (!array_key_exists($resolved_k, $values) || ($values[$resolved_k] === '' || $values[$resolved_k] === null || $values[$resolved_k] === [])) {
                $values[$resolved_k] = $v;
            }
        }

        // Recursively parse repeater rows (supports 2+ level nested repeaters like parent_tabs -> child_tabs)
        foreach ($raw_repeater_rows as $rep => $rows) {
            ksort($rows);
            $parsed_rows = [];
            $subkeys = [];
            foreach ($rows as $row_data) {
                $sub_parsed = self::extract_clean_acf_fields($row_data);
                $parsed_rows[] = $sub_parsed['values'];
                foreach (array_keys($sub_parsed['values']) as $sk) {
                    if (!in_array($sk, $subkeys, true)) {
                        $subkeys[] = $sk;
                    }
                }
                foreach ($sub_parsed['repeaters'] as $nested_rep => $nested_subs) {
                    $nested_repeaters[$rep][$nested_rep] = array_values(array_unique(
                        array_merge($nested_repeaters[$rep][$nested_rep] ?? [], $nested_subs)
                    ));
                }
                foreach (($sub_parsed['nested_repeaters'] ?? []) as $nr_k => $nr_map) {
                    foreach ($nr_map as $nr_sub => $nr_subs) {
                        $nested_repeaters[$nr_k][$nr_sub] = array_values(array_unique(
                            array_merge($nested_repeaters[$nr_k][$nr_sub] ?? [], $nr_subs)
                        ));
                    }
                }
            }
            $repeaters[$rep] = $subkeys;
            $values[$rep] = $parsed_rows;
            $scalar_keys = array_values(array_diff($scalar_keys, [$rep]));
        }

        return [
            'scalar_keys'      => array_values(array_unique($scalar_keys)),
            'repeaters'        => $repeaters,
            'nested_repeaters' => $nested_repeaters,
            'values'           => $values,
            'field_keys'       => $field_keys,
            'raw_aliases'      => $raw_aliases,
        ];
    }

    /**
     * Built-in Awesome Enterprise / Awesome XP namespaces that are NOT CPT-backed delegated service handlers.
     */
    private const BUILTIN_HANDLER_PREFIXES = [
        'template', 'templates', 'aw2', 'arr', 'str', 'int', 'num', 'float', 'bool',
        'date', 'cond', 'if', 'c', 'loop', 'while', 'arr_each', 'do', 'env', 'module',
        'php', 'wp', 'query', 'mysqli', 'css', 'js', 'esc', 'request2', 'clean',
        'unique', 'cookie', 'global_cache', 'redis', 'mysql', 'curl', 'session_ticket',
        'gt_blocks', 'gb_blocks', 'awx', 'acf', 'json', 'math', 'file', 'url', 'html',
        'http', 'mail', 'user', 'post', 'term', 'meta', 'options', 'app',
    ];

    /**
     * Determine whether a shortcode handler prefix is a CPT-backed delegated service handler
     * (e.g. `v3uiblocks`, `gt_block`, `aw_elements`, `awesome_core`, or custom app handlers).
     */
    private static function is_delegated_service_handler(string $handler_slug): bool
    {
        $slug = strtolower(trim($handler_slug));
        if ($slug === '' || in_array($slug, self::BUILTIN_HANDLER_PREFIXES, true)) {
            return false;
        }
        if (class_exists('\aw2_library')) {
            $handlers = &\aw2_library::get_array_ref('handlers');
            if (is_array($handlers) && isset($handlers[$handler_slug])) {
                return !empty($handlers[$handler_slug]['post_type']);
            }
        }
        return true;
    }

    /**
     * Shared helper to rewrite `[<handler>.<mod>.<tpl> ...]` calls whose target template uses
     * block-level ACF `php.get_field` / `php.the_field`, inlining them so `rewrite_legacy_render_template()`
     * can map those fields to DGB `content.*` / `style.*` attributes.
     *
     * @param string[] $fields Collected field names (appended by reference)
     */
    private static function inline_delegated_acf_services(
        string $body,
        array &$fields = [],
        int $depth = 0,
        array $visited = [],
        array &$inlined_services = []
    ): string {
        if ($depth >= 3) {
            return $body;
        }
        return (string) preg_replace_callback(
            '/\[([a-zA-Z0-9_-]+)\.([a-zA-Z0-9_-]+)\.([a-zA-Z0-9_-]+)\b([^\]]*?)\/?\](?:\s*\[\/\1\.\2\.\3\])?/i',
            function ($m) use (&$fields, $depth, $visited, &$inlined_services) {
                $handler   = $m[1];
                $mod       = $m[2];
                $tpl       = $m[3];
                $attrs_str = $m[4] ?? '';

                if (!self::is_delegated_service_handler($handler)) {
                    return $m[0];
                }

                $svc_key = "{$handler}.{$mod}.{$tpl}";
                $ui_src = self::fetch_service_handler_source($svc_key, $depth + 1, $visited);
                if (!$ui_src['found']) {
                    return $m[0];
                }
                foreach ($ui_src['fields'] as $uf) {
                    $fields[] = $uf;
                }

                $acf_calls = self::find_block_acf_calls($ui_src['template_body']);
                $rewritable = array_intersect($acf_calls, ['php.get_field', 'php.the_field']);
                if (empty($rewritable)) {
                    return $m[0];
                }

                $inlined = $ui_src['template_body'];
                $inlined = (string) preg_replace('/\[module\.get\s+data\b/i', '[template.get data', $inlined);
                $inlined = (string) preg_replace('/\bmodule\.data\b/i', 'template.data', $inlined);

                $ui_post_content = (string) ($ui_src['post_content'] ?? '');
                if ($ui_post_content !== '') {
                    $inlined = (string) preg_replace_callback(
                        '/\[templates\.get\s+([a-zA-Z0-9_-]+)([^\]]*?)\/?\]/i',
                        function ($tm) use ($handler, $mod, $ui_post_content) {
                            $sub_tpl = $tm[1];
                            if (self::extract_named_template($ui_post_content, $sub_tpl) === '') {
                                return $tm[0];
                            }
                            return "[{$handler}.{$mod}.{$sub_tpl}{$tm[2]} /]";
                        },
                        $inlined
                    );
                }

                if (preg_match('/\bdata=[\'"]\{([^\}]+)\}[\'"]/i', $attrs_str, $dm)) {
                    $data_path = trim($dm[1]);
                    if ($data_path !== '' && $data_path !== 'template.data') {
                        $inlined = "[aw2.get {$data_path} o.set=\"template.data\" /]\n" . $inlined;
                    }
                }

                $inlined_services[] = $svc_key;
                return $inlined;
            },
            $body
        );
    }

    /**
     * Fetch the legacy template body and `template.data.*` fields from an ACF block's
     * `service_handler` (e.g. `gt_block.career.working_at_wpoets`).
     *
     * When the template delegates to CPT-backed services (such as `[v3uiblocks.<mod>.<tpl> ...]`)
     * that directly call ACF `[php.get_field ...]` / `[php.the_field ...]` for block fields,
     * those templates are inlined so their ACF calls can be rewritten to DGB `content.*` attributes.
     *
     * @return array{found:bool, template_body:string, fields:string[], post_content?:string}
     */
    public static function fetch_service_handler_source(string $service_handler, int $depth = 0, array $visited = []): array
    {
        $parts = array_values(array_filter(array_map('trim', explode('.', $service_handler))));
        if (count($parts) < 2) {
            return ['found' => false, 'template_body' => '', 'fields' => []];
        }

        $visit_key = strtolower(implode('.', $parts));
        if (isset($visited[$visit_key])) {
            return ['found' => false, 'template_body' => '', 'fields' => []];
        }
        $visited[$visit_key] = true;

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
                     WHERE post_name = %s
                     AND post_status = 'publish'
                     AND post_type LIKE %s
                     AND post_type NOT IN ('post', 'page', 'attachment', 'revision', 'aw_gb_blocks', 'nav_menu_item')
                     LIMIT 1",
                    $module_slug,
                    $like
                ));
            }
        }

        if (!$post || empty($post->post_content)) {
            return ['found' => false, 'template_body' => '', 'fields' => []];
        }

        $post_content = (string) $post->post_content;
        $body = self::extract_named_template($post_content, $template_name);
        if ($body === '') {
            $body = trim($post_content);
        }

        $fields = self::extract_template_data_fields($body);

        // Expand internal [templates.get <sub_tpl>] calls that exist in the same service post
        // if that sub-template uses block-level ACF calls, so the delegated inliner handles them uniformly.
        if ($depth < 3 && stripos($body, '[templates.get') !== false) {
            $body = (string) preg_replace_callback(
                '/\[templates\.get\s+([a-zA-Z0-9_-]+)([^\]]*?)\/?\]/i',
                function ($tm) use ($handler_slug, $module_slug, $post_content) {
                    $sub_tpl = $tm[1];
                    $sub_body = self::extract_named_template($post_content, $sub_tpl);
                    if ($sub_body === '') {
                        return $tm[0];
                    }
                    $sub_acf = self::find_block_acf_calls($sub_body);
                    $sub_delegated = self::scan_delegated_services_for_acf($sub_body);
                    if (empty($sub_acf) && empty($sub_delegated)) {
                        return $tm[0];
                    }
                    return "[{$handler_slug}.{$module_slug}.{$sub_tpl}{$tm[2]} /]";
                },
                $body
            );
        }

        $inlined_services = [];
        $body = self::inline_delegated_acf_services($body, $fields, $depth, $visited, $inlined_services);

        return [
            'found'         => true,
            'template_body' => $body,
            'fields'        => array_values(array_unique($fields)),
            'post_content'  => $post_content,
        ];
    }

    /**
     * Find all block-context ACF `php.*` calls inside a template body (ignoring ACF Options calls like `p2="option"`).
     *
     * @return string[] Unique service names e.g. `['php.get_field', 'php.have_rows']`
     */
    private static function find_block_acf_calls(string $body): array
    {
        $found = [];
        if (preg_match_all('/\[(php\.(?:get_field|the_field|get_fields|get_field_object|get_field_objects|have_rows|the_row|get_sub_field|the_sub_field|has_sub_field))\b([^\]]*)\]/i', $body, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $m) {
                $fn = strtolower($m[1]);
                $attrs_str = $m[2] ?? '';
                if (in_array($fn, ['php.get_field', 'php.the_field', 'php.get_fields', 'php.get_field_object', 'php.get_field_objects', 'php.have_rows'], true)
                    && preg_match('/\bp2=(?:[\'"]options?[\'"]|options?\b)/i', $attrs_str)) {
                    continue;
                }
                if (in_array($fn, ['php.get_field', 'php.the_field'], true)
                    && !preg_match('/\bp1=(?:[\'"][a-zA-Z0-9_-]+[\'"]|[a-zA-Z0-9_-]+)/i', $attrs_str)) {
                    continue;
                }
                $found[$fn] = true;
            }
        }
        return array_keys($found);
    }

    /**
     * Determine whether a template body calls ACF `[php.get_field ...]` / `[php.the_field ...]` for block-level
     * fields (ignoring site-wide ACF Options lookups like `p2="option"`).
     */
    private static function has_block_acf_get_field(string $body): bool
    {
        $calls = self::find_block_acf_calls($body);
        return !empty(array_intersect($calls, ['php.get_field', 'php.the_field']));
    }

    /**
     * Recursively scan all delegated service calls (`[<handler>.<mod>.<tpl> ...]`) and internal
     * `[templates.get ...]` helpers inside a template body for `php.get_field`-like ACF calls.
     *
     * @return array<int, array{service:string, path:string, functions:string[], auto_fixable:bool}>
     */
    private static function scan_delegated_services_for_acf(
        string $body,
        int $depth = 0,
        array $visited = [],
        string $parent_path = ''
    ): array {
        if ($depth >= 3) {
            return [];
        }

        $hits = [];
        if (!preg_match_all('/\[([a-zA-Z0-9_-]+)\.([a-zA-Z0-9_-]+)\.([a-zA-Z0-9_-]+)\b[^\]]*\]/i', $body, $matches, PREG_SET_ORDER)) {
            return [];
        }

        foreach ($matches as $m) {
            $handler = $m[1];
            $mod     = $m[2];
            $tpl     = $m[3];
            if (!self::is_delegated_service_handler($handler)) {
                continue;
            }
            $svc_key = "{$handler}.{$mod}.{$tpl}";
            $vkey = strtolower($svc_key);
            if (isset($visited[$vkey])) {
                continue;
            }
            $visited[$vkey] = true;

            // Fetch raw service template without inlining so we accurately report which service calls ACF functions
            $src = self::fetch_raw_service_template($handler, $mod, $tpl);
            if (!$src['found']) {
                continue;
            }
            $path = $parent_path !== '' ? "{$parent_path} -> {$svc_key}" : $svc_key;
            $acf_calls = self::find_block_acf_calls($src['body']);
            if (!empty($acf_calls)) {
                $non_auto = array_diff($acf_calls, ['php.get_field', 'php.the_field']);
                $hits[] = [
                    'service'      => $svc_key,
                    'path'         => $path,
                    'functions'    => $acf_calls,
                    'auto_fixable' => empty($non_auto),
                ];
            }

            // Also inspect internal [templates.get <sub_tpl>] helpers in the same service post
            if ($src['post_content'] !== '' && preg_match_all('/\[templates\.get\s+([a-zA-Z0-9_-]+)[^\]]*\]/i', $src['body'], $tm)) {
                foreach ($tm[1] as $sub_tpl) {
                    $sub_body = self::extract_named_template($src['post_content'], $sub_tpl);
                    if ($sub_body === '') {
                        continue;
                    }
                    $sub_svc = "{$handler}.{$mod}.{$sub_tpl}";
                    $sub_acf = self::find_block_acf_calls($sub_body);
                    if (!empty($sub_acf)) {
                        $non_auto = array_diff($sub_acf, ['php.get_field', 'php.the_field']);
                        $hits[] = [
                            'service'      => $sub_svc,
                            'path'         => "{$path} -> {$sub_svc}",
                            'functions'    => $sub_acf,
                            'auto_fixable' => empty($non_auto),
                        ];
                    }
                    foreach (self::scan_delegated_services_for_acf($sub_body, $depth + 1, $visited, "{$path} -> {$sub_svc}") as $nested_hit) {
                        $hits[] = $nested_hit;
                    }
                }
            }

            // Recurse into any further delegated services called from this service
            foreach (self::scan_delegated_services_for_acf($src['body'], $depth + 1, $visited, $path) as $nested_hit) {
                $hits[] = $nested_hit;
            }
        }

        return $hits;
    }

    /**
     * Fetch the raw (un-inlined) template body and full post_content for `<handler>.<module>.<template>`.
     *
     * @return array{found:bool, body:string, post_content:string}
     */
    private static function fetch_raw_service_template(string $handler_slug, string $module_slug, string $template_name): array
    {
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
                     WHERE post_name = %s
                     AND post_status = 'publish'
                     AND post_type LIKE %s
                     AND post_type NOT IN ('post', 'page', 'attachment', 'revision', 'aw_gb_blocks', 'nav_menu_item')
                     LIMIT 1",
                    $module_slug,
                    $like
                ));
            }
        }
        if (!$post || empty($post->post_content)) {
            return ['found' => false, 'body' => '', 'post_content' => ''];
        }
        $post_content = (string) $post->post_content;
        $body = self::extract_named_template($post_content, $template_name);
        if ($body === '') {
            $body = trim($post_content);
        }
        return ['found' => true, 'body' => $body, 'post_content' => $post_content];
    }

    /**
     * Inspect delegated services called in a template (`[<handler>.<mod>.<tpl> ...]`) to infer
     * whether each `template.data.<key>` media input is consumed as an attachment `id`
     * (e.g. `php.wp_get_attachment_image_*`, `wp.image_resize id=`) or a `url`
     * (e.g. `<img src="...">`, `image_url=`).
     *
     * @return array<string, array{format:string, service:string}> Keyed by `template.data` key name
     */
    private static function detect_delegated_media_expectations(string $render_body, int $depth = 0, array $visited = []): array
    {
        if ($depth >= 2) {
            return [];
        }
        $expectations = [];
        if (!preg_match_all('/\[([a-zA-Z0-9_-]+)\.([a-zA-Z0-9_-]+)\.([a-zA-Z0-9_-]+)\b[^\]]*\]/i', $render_body, $matches, PREG_SET_ORDER)) {
            return [];
        }

        $scan_tpl = static function (string $tpl_body, string $svc) use (&$expectations): void {
            // Expects ID: wp_get_attachment_*(p1="{template.data.<key>}"), get_post_thumbnail_*(p1="..."), wp.image_resize(id="...")
            if (preg_match_all('/\[(?:php\.wp_get_attachment_[a-z0-9_]+|php\.get_post_thumbnail_[a-z0-9_]+)\b[^\]]*?\bp1=[\'"]\{\{?(?:template\.data|module\.data|data)\.([a-zA-Z0-9_-]+)\s*\}\}?[\'"]/i', $tpl_body, $idm)) {
                foreach ($idm[1] as $key) {
                    $expectations[$key] = ['format' => 'id', 'service' => $svc];
                }
            }
            if (preg_match_all('/\[wp\.image_resize\b[^\]]*?\bid=[\'"]\{\{?(?:template\.data|module\.data|data)\.([a-zA-Z0-9_-]+)\s*\}\}?[\'"]/i', $tpl_body, $irm)) {
                foreach ($irm[1] as $key) {
                    $expectations[$key] = ['format' => 'id', 'service' => $svc];
                }
            }
            // Expects URL: <img src="[template.data.<key> /]">, <img src="[template.get data.<key> /]">, image_url="{template.data.<key>}"
            if (preg_match_all('/\bsrc=[\'"](?:\[(?:template\.data|module\.data|data)\.([a-zA-Z0-9_-]+)\s*\/?\]|\[(?:template|module)\.get\s+data\.([a-zA-Z0-9_-]+)\s*\/?\])[\'"]/i', $tpl_body, $um)) {
                foreach ($um[1] as $i => $k1) {
                    $key = $k1 !== '' ? $k1 : ($um[2][$i] ?? '');
                    if ($key !== '' && !isset($expectations[$key])) {
                        $expectations[$key] = ['format' => 'url', 'service' => $svc];
                    }
                }
            }
            if (preg_match_all('/\b(?:image_url|media_url)=[\'"]\{\{?(?:template\.data|module\.data|data)\.([a-zA-Z0-9_-]+)\s*\}\}?[\'"]/i', $tpl_body, $ium)) {
                foreach ($ium[1] as $key) {
                    if (!isset($expectations[$key])) {
                        $expectations[$key] = ['format' => 'url', 'service' => $svc];
                    }
                }
            }
        };

        foreach ($matches as $m) {
            $handler = $m[1];
            $mod     = $m[2];
            $tpl     = $m[3];
            if (!self::is_delegated_service_handler($handler)) {
                continue;
            }
            $svc_key = "{$handler}.{$mod}.{$tpl}";
            $vkey = strtolower($svc_key);
            if (isset($visited[$vkey])) {
                continue;
            }
            $visited[$vkey] = true;

            $src = self::fetch_raw_service_template($handler, $mod, $tpl);
            if (!$src['found']) {
                continue;
            }
            $scan_tpl($src['body'], $svc_key);

            if ($src['post_content'] !== '' && preg_match_all('/\[templates\.get\s+([a-zA-Z0-9_-]+)[^\]]*\]/i', $src['body'], $tm)) {
                foreach ($tm[1] as $sub_tpl) {
                    $sub_body = self::extract_named_template($src['post_content'], $sub_tpl);
                    if ($sub_body !== '') {
                        $scan_tpl($sub_body, "{$handler}.{$mod}.{$sub_tpl}");
                    }
                }
            }

            foreach (self::detect_delegated_media_expectations($src['body'], $depth + 1, $visited) as $k => $exp) {
                if (!isset($expectations[$k])) {
                    $expectations[$k] = $exp;
                }
            }
        }

        return $expectations;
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
        $trimmed = trim((string) $slug, '-_');
        $candidates = array_values(array_unique(array_filter([
            'acf/' . $slug,
            'acf/' . str_replace('-', '_', $slug),
            'acf/' . str_replace('_', '-', $slug),
            $trimmed !== '' ? 'acf/' . $trimmed : '',
            $trimmed !== '' ? 'acf/' . str_replace('-', '_', $trimmed) : '',
            $trimmed !== '' ? 'acf/' . str_replace('_', '-', $trimmed) : '',
        ])));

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
        $collect_recursive = function (array $raw_fields) use (&$collect_recursive, &$fields): void {
            foreach ($raw_fields as $f) {
                if (!is_array($f)) {
                    continue;
                }
                $ftype = (string) ($f['type'] ?? '');
                if (in_array($ftype, ['clone', 'group'], true) && !empty($f['sub_fields']) && is_array($f['sub_fields'])) {
                    $collect_recursive($f['sub_fields']);
                    if ($ftype === 'clone') {
                        continue;
                    }
                }
                if (empty($f['name'])) {
                    continue;
                }
                $entry = self::normalize_acf_field_meta($f);
                if ($entry['key'] !== '') {
                    self::$acf_field_cache[$entry['key']] = $entry;
                }
                $fields[$entry['name']] = $entry;
            }
        };

        foreach ($groups as $group) {
            $raw_fields = acf_get_fields($group);
            if (is_array($raw_fields)) {
                $collect_recursive($raw_fields);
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
        if (preg_match_all('/\[php\.(?:get_field|the_field)\b([^\]]*)\]/i', $body, $pm)) {
            foreach ($pm[1] as $attrs_str) {
                if (preg_match('/\bp2=(?:[\'"]options?[\'"]|options?\b)/i', $attrs_str)) {
                    continue;
                }
                if (preg_match('/\bp1=(?:[\'"]([a-zA-Z0-9_-]+)[\'"]|([a-zA-Z0-9_-]+))/i', $attrs_str, $p1m)) {
                    $f = $p1m[1] !== '' ? $p1m[1] : ($p1m[2] ?? '');
                    if ($f !== '') {
                        $fields[] = $f;
                    }
                }
            }
        }
        return array_values(array_unique($fields));
    }

    /**
     * Rewrite a legacy `gt_block.*` template body for DGB:
     * - Rewrites `[template.data.<field> /]` and `[php.get_field p1="<field>" ...]` to DGB `content.*` / `style.*`.
     * - Rewrites remaining `template.data.<field>` and bare `template.data` references to `template.content`.
     * - Removes unpopulated `[template.unique_class /]` and `[template.get data.section_classes /]`.
     * - Adapts `post-select` / `WP_Post` loops (`@iter.item.ID`, `.post_title`, `.post_content`, `.meta.*`)
     *   to DGB's `{id, title, url}` items plus `[query.get_post]` / `[query.get_post_meta]`.
     */
    public static function rewrite_legacy_render_template(string $legacy_body, array $field_map = [], array $acf_fields = []): string
    {
        $resolve_attr = function (string $field) use ($field_map): string {
            $mapped = $field_map[$field] ?? '';
            if (($mapped === '' || $mapped === '_skip') && self::is_acf_field_key($field)) {
                $resolved = self::resolve_acf_field_by_key($field);
                if ($resolved && !empty($resolved['name']) && isset($field_map[$resolved['name']])) {
                    $mapped = $field_map[$resolved['name']];
                }
            }
            if ($mapped === '' || $mapped === '_skip') {
                return 'content.' . sanitize_key($field);
            }
            return $mapped;
        };

        $rewritten = trim($legacy_body);

        // Strip unpopulated `[template.unique_class /]` wrapper tags (handled by wp.wrapper_attributes on root div),
        // but preserve `[template.unique_class /]` when the template explicitly sets it (e.g. `[aw2.get token set="template.unique_class" /]`)
        // and never turn `.[template.unique_class /]{` inside `[css.style]` into invalid `.{` LESS syntax.
        $has_local_unique_class = (bool) preg_match(
            '/\b(?:o\.)?set\s*=\s*[\'"]template\.unique_class[\'"]/i',
            $rewritten
        );
        if (!$has_local_unique_class) {
            $rewritten = preg_replace_callback(
                '/(\[css\.style\b[^\]]*\])(.*?)(\[\/css\.style\])/is',
                function ($cm) {
                    $inner = preg_replace('/\[template\.unique_class\s*\/?\]/i', 'awx-legacy-scope', $cm[2]);
                    return $cm[1] . $inner . $cm[3];
                },
                $rewritten
            );
            $rewritten = preg_replace('/\[template\.unique_class\s*\/?\]/i', '', (string) $rewritten);
        }
        if (!isset($field_map['section_classes'])) {
            $rewritten = preg_replace('/\[template\.get\s+data\.section_classes\s*\/?\]/i', '', (string) $rewritten);
            $rewritten = preg_replace('/\[template\.data\.section_classes\s*\/?\]/i', '', (string) $rewritten);
        }

        // Detect whether the template explicitly constructs its own local `template.data` array
        // (e.g. `[arr.create set="template.data"]` or `o.set="template.data"`). If so, preserve
        // writes/reads of that local `template.data` (like `[aw2.set template.data.fields.new ...]`
        // and `data="{template.data}"`) so `template.content` attributes are never overwritten.
        $has_local_template_data = (bool) preg_match(
            '/\b(?:o\.)?set\s*=\s*[\'"]template\.data[\'"]/i',
            (string) $rewritten
        );

        // Collect local keys constructed inside `[arr.create set="template.data"]...[/arr.create]`
        // and `[aw2.set ... template.data.<key>]`, plus their character ranges so `[template.data.<field> /]`
        // inside `arr.create` reads DGB `content.*` while reads after `arr.create` preserve local keys.
        $arr_create_spans = [];
        $local_data_keys = [];
        if ($has_local_template_data) {
            if (preg_match_all('/\[arr\.create\b[^\]]*\b(?:o\.)?set\s*=\s*[\'"]template\.data[\'"][^\]]*\](.*?)\[\/arr\.create\]/is', (string) $rewritten, $am, PREG_OFFSET_CAPTURE)) {
                foreach ($am[0] as $idx => $full_match) {
                    $start = (int) $full_match[1];
                    $end = $start + strlen($full_match[0]);
                    $arr_create_spans[] = [$start, $end];
                    $inner = $am[1][$idx][0] ?? '';
                    if (preg_match_all('/\[([a-zA-Z0-9_-]+)(?:\s+[^\]]*)?\]/', $inner, $km)) {
                        foreach ($km[1] as $lk) {
                            $local_data_keys[$lk] = true;
                        }
                    }
                }
            }
            if (preg_match_all('/\[aw2\.set\b[^\]]*?\btemplate\.data\.([a-zA-Z0-9_-]+)/i', (string) $rewritten, $awm)) {
                foreach ($awm[1] as $lk) {
                    $local_data_keys[$lk] = true;
                }
            }
            if (preg_match_all('/\b(?:o\.)?set\s*=\s*[\'"]template\.data\.([a-zA-Z0-9_-]+)/i', (string) $rewritten, $osm)) {
                foreach ($osm[1] as $lk) {
                    $local_data_keys[$lk] = true;
                }
            }
        }

        $rewritten = preg_replace_callback(
            '/\[template\.data\.([a-zA-Z0-9_-]+)(\.[a-zA-Z0-9_-]+)?(\s+[^\]]*?)?(\/?)\]/',
            function ($m) use ($resolve_attr, $has_local_template_data, $arr_create_spans, $local_data_keys) {
                $offset = (int) $m[0][1];
                $field  = (string) $m[1][0];
                $sub    = isset($m[2][0]) ? (string) $m[2][0] : '';
                $extra  = isset($m[3][0]) ? rtrim((string) $m[3][0]) : '';
                // Avoid double-wrapping closing brackets when extra attributes already end with `/`
                if ($extra !== '' && substr($extra, -1) === '/') {
                    $extra = rtrim(substr($extra, 0, -1));
                }
                if ($has_local_template_data && isset($local_data_keys[$field])) {
                    $inside_arr_create = false;
                    foreach ($arr_create_spans as [$s, $e]) {
                        if ($offset >= $s && $offset <= $e) {
                            $inside_arr_create = true;
                            break;
                        }
                    }
                    if (!$inside_arr_create) {
                        return '[template.get data.' . $field . $sub . $extra . ' /]';
                    }
                }
                $attr = $resolve_attr($field);
                return '[template.get ' . $attr . $sub . $extra . ' /]';
            },
            (string) $rewritten,
            -1,
            $unused_count,
            PREG_OFFSET_CAPTURE
        );

        // Rewrite [php.get_field / php.the_field p1="fields" set="template.fields" /] -> [template.get content.fields o.set="template.fields" /]
        // (preserving ACF Options lookups like p2="option").
        $rewritten = preg_replace_callback(
            '/\[php\.(?:get_field|the_field)\b([^\]]*)\]/i',
            function ($m) use ($resolve_attr) {
                $attrs_str = $m[1];
                if (preg_match('/\bp2=(?:[\'"]options?[\'"]|options?\b)/i', $attrs_str)) {
                    return $m[0];
                }
                if (!preg_match('/\bp1=(?:[\'"]([a-zA-Z0-9_-]+)[\'"]|([a-zA-Z0-9_-]+))/i', $attrs_str, $pm)) {
                    return $m[0];
                }
                $field = $pm[1] !== '' ? $pm[1] : ($pm[2] ?? '');
                $attr = $resolve_attr($field);
                if (preg_match('/\b(?:o\.)?set=(?:[\'"]([^\'"]+)[\'"]|([^\s\/\]]+))/i', $attrs_str, $sm)) {
                    $target_var = $sm[1] !== '' ? $sm[1] : ($sm[2] ?? '');
                    return '[template.get ' . $attr . ' o.set="' . $target_var . '" /]';
                }
                return '[template.get ' . $attr . ' /]';
            },
            (string) $rewritten
        );

        if (!$has_local_template_data) {
            // Rewrite `[template.get data.<field> ...]` -> `[template.get content.<field> ...]`
            $rewritten = preg_replace_callback(
                '/\[template\.get\s+data\.([a-zA-Z0-9_-]+)([^\]]*?)\/?\]/i',
                function ($m) use ($resolve_attr) {
                    return '[template.get ' . $resolve_attr($m[1]) . $m[2] . ' /]';
                },
                (string) $rewritten
            );

            // Rewrite remaining attribute/expression references like `template.data.select_post` -> `template.content.select_post`
            $rewritten = preg_replace_callback(
                '/\btemplate\.data\.([a-zA-Z0-9_-]+)/',
                function ($m) use ($resolve_attr) {
                    return 'template.' . $resolve_attr($m[1]);
                },
                (string) $rewritten
            );

            // Rewrite bare `template.data` reads (e.g. data="{template.data}") -> `template.content`,
            // preserving output targets like `set="template.data"` / `o.set="template.data"`.
            $rewritten = preg_replace_callback(
                '/(?:(\b(?:o\.)?set|\bmain)\s*=\s*[\'"])?\btemplate\.data\b(?!\.)/i',
                function ($m) {
                    return !empty($m[1]) ? $m[0] : 'template.content';
                },
                (string) $rewritten
            );
            $rewritten = preg_replace('/\[template\.get\s+data\s*\/?\]/i', '[template.get content /]', (string) $rewritten);
        } else {
            // Inside `[arr.create set="template.data"]...[/arr.create]`, `template.data` is STILL being
            // constructed — any read of `template.data.<field>` or `[template.get data.<field>]` inside
            // that block MUST read from DGB `content.<field>` / `style.<field>` instead of itself.
            $rewritten = preg_replace_callback(
                '/(\[arr\.create\b[^\]]*\b(?:o\.)?set\s*=\s*[\'"]template\.data[\'"][^\]]*\])(.*?)(\[\/arr\.create\])/is',
                function ($am) use ($resolve_attr) {
                    $inner = preg_replace_callback(
                        '/\[template\.get\s+data\.([a-zA-Z0-9_-]+)([^\]]*?)\/?\]/i',
                        function ($m) use ($resolve_attr) {
                            return '[template.get ' . $resolve_attr($m[1]) . $m[2] . ' /]';
                        },
                        $am[2]
                    );
                    $inner = preg_replace_callback(
                        '/\btemplate\.data\.([a-zA-Z0-9_-]+)/',
                        function ($m) use ($resolve_attr) {
                            return 'template.' . $resolve_attr($m[1]);
                        },
                        (string) $inner
                    );
                    return $am[1] . $inner . $am[3];
                },
                (string) $rewritten
            );
        }

        // Collect known post-select sources and query-result variables so we ONLY rewrite
        // loops iterating DGB `post-select` `{id, title, url}` items — never `query.posts_builder`
        // (`*.posts`) or `mysqli`/`query.get_posts` WP_Post loops.
        $post_select_sources = [];
        $single_ps_attrs = [];
        $taxonomy_sources = [];
        $non_ps_sources = [];
        foreach ($acf_fields as $fname => $fmeta) {
            $ftype = $fmeta['type'] ?? '';
            $attr  = $resolve_attr((string) $fname);
            if (in_array($ftype, ['post_object', 'relationship'], true)) {
                $post_select_sources[] = $attr;
                $post_select_sources[] = 'template.' . $attr;
                if (empty($fmeta['multiple'])) {
                    $single_ps_attrs[$attr] = strtolower((string) ($fmeta['return_format'] ?? ''));
                }
            } elseif (in_array($ftype, ['taxonomy', 'repeater'], true)) {
                $non_ps_sources[] = $attr;
                $non_ps_sources[] = 'template.' . $attr;
                if ($ftype === 'taxonomy') {
                    $taxonomy_sources[] = $attr;
                    $taxonomy_sources[] = 'template.' . $attr;
                }
            }
        }
        foreach ($post_select_sources as $ps_attr) {
            if (preg_match_all('/\[(?:template|aw2)\.get\s+(?:template\.)?' . preg_quote($ps_attr, '/') . '\b[^\]]*\b(?:o\.)?set=[\'"]([^\'"]+)[\'"]/i', (string) $rewritten, $am)) {
                foreach ($am[1] as $var) {
                    $post_select_sources[] = $var;
                }
            }
        }
        foreach ($non_ps_sources as $nps_attr) {
            if (preg_match_all('/\[(?:template|aw2)\.get\s+(?:template\.)?' . preg_quote($nps_attr, '/') . '\b[^\]]*\b(?:o\.)?set=[\'"]([^\'"]+)[\'"]/i', (string) $rewritten, $am)) {
                foreach ($am[1] as $var) {
                    $non_ps_sources[] = $var;
                }
            }
        }
        foreach ($taxonomy_sources as $tax_attr) {
            if (preg_match_all('/\[(?:template|aw2)\.get\s+(?:template\.)?' . preg_quote($tax_attr, '/') . '\b[^\]]*\b(?:o\.)?set=[\'"]([^\'"]+)[\'"]/i', (string) $rewritten, $am)) {
                foreach ($am[1] as $var) {
                    $taxonomy_sources[] = $var;
                }
            }
        }

        // Normalize single-select post-object references (`multiple: false`) to DGB `{id, title, url}`
        foreach ($single_ps_attrs as $sp_attr => $sp_rf) {
            $rewritten = str_replace(
                ["{$sp_attr}.ID", "{$sp_attr}.post_title", "{$sp_attr}.permalink"],
                ["{$sp_attr}.id", "{$sp_attr}.title", "{$sp_attr}.url"],
                (string) $rewritten
            );
        }

        $query_result_vars = [];
        if (preg_match_all('/\[(?:query\.(?:posts_builder|get_posts|get_post_terms)|mysqli\.[^\s\]]+)\b[^\]]*\b(?:o\.)?set=[\'"]([^\'"]+)[\'"]/i', (string) $rewritten, $qm)) {
            foreach ($qm[1] as $qv) {
                $query_result_vars[] = $qv;
            }
        }

        // Track locally-built array paths (e.g. `template.data.blogs`, `template.content.slides`,
        // `template.data.tab`, `template.content.items`) so reader loops over those custom arrays
        // are NEVER misclassified as DGB `post-select` loops.
        $local_built_arrays = [];
        if (preg_match_all('/\[aw2\.set\b[^\]]*\b(?:main\s*=\s*)?[\'"]?(template\.(?:data|content)\.([a-zA-Z0-9_-]+))\.(?:\{[^}]+\}|\d+|new)(?=\.|\s|[\'"\/\]])/i', (string) $rewritten, $lbm)) {
            foreach ($lbm[1] as $arr_path) {
                $local_built_arrays[] = $arr_path;
                $non_ps_sources[] = $arr_path;
            }
        }
        if (preg_match_all('/\b(?:o\.)?set\s*=\s*[\'"](template\.(?:data|content)\.([a-zA-Z0-9_-]+))\.(?:\{[^}]+\}|\d+|new)(?=\.|\s|[\'"\/\]])/i', (string) $rewritten, $lobm)) {
            foreach ($lobm[1] as $arr_path) {
                $local_built_arrays[] = $arr_path;
                $non_ps_sources[] = $arr_path;
            }
        }
        if (preg_match_all('/\[arr\.create\b[^\]]*\b(?:o\.)?set\s*=\s*[\'"](template\.(?:data|content)\.([a-zA-Z0-9_-]+))\.new[\'"]/i', (string) $rewritten, $lcm)) {
            foreach ($lcm[1] as $arr_path) {
                $local_built_arrays[] = $arr_path;
                $non_ps_sources[] = $arr_path;
            }
        }
        $local_built_arrays = array_values(array_unique($local_built_arrays));
        $non_ps_sources = array_values(array_unique($non_ps_sources));

        // Rewrite post-select (and taxonomy-select) loops to use DGB's {id, title, url} / {id, name, slug}
        // plus query.get_post / query.get_post_meta / get_the_post_thumbnail_url / get_post_thumbnail_id.
        $rewritten = preg_replace_callback(
            '/\[loop\.@([a-zA-Z0-9_-]+)\s+([^\]]+)\](.*?)\[\/loop\.@\1\]/is',
            function ($m) use ($post_select_sources, $non_ps_sources, $taxonomy_sources, $query_result_vars) {
                $iter   = $m[1];
                $source = trim($m[2]);
                $body   = $m[3];
                $iq     = preg_quote($iter, '/');

                if (preg_match('/\.posts\b/', $source)) {
                    return $m[0];
                }
                foreach ($query_result_vars as $qv) {
                    if ($source === $qv || strpos($source, $qv . '.') === 0) {
                        return $m[0];
                    }
                }

                // Taxonomy-select loop: normalize `.term_id` -> `.id`
                $is_tax_loop = false;
                foreach ($taxonomy_sources as $ts) {
                    if ($source === $ts || strpos($source, $ts . '.') === 0) {
                        $is_tax_loop = true;
                        break;
                    }
                }
                if ($is_tax_loop || strpos($body, "@{$iter}.item.term_id") !== false) {
                    $body = str_replace("@{$iter}.item.term_id", "@{$iter}.item.id", $body);
                    return "[loop.@{$iter} {$source}]{$body}[/loop.@{$iter}]";
                }

                foreach ($non_ps_sources as $nps) {
                    if ($source === $nps || strpos($source, $nps . '.') === 0) {
                        return $m[0];
                    }
                }

                $is_ps_loop = false;
                foreach ($post_select_sources as $ps_src) {
                    if ($source === $ps_src || strpos($source, $ps_src . '.') === 0) {
                        $is_ps_loop = true;
                        break;
                    }
                }
                $uncommented_body = (string) preg_replace('/\/\/\*\*.*?\*\*\/\//s', '', $body);
                if (!$is_ps_loop && preg_match('/@' . $iq . '\.item\.(post_title|post_content|post_excerpt|post_name|post_date|featured_image_url|featured_image_id|thumbnail_id|post_thumbnail_id|featured_image|permalink|meta\.)|\bphp\.get_post_thumbnail_id\b|\bphp\.get_the_post_thumbnail_url\b|\bphp\.get_(?:the_)?permalink\b/i', $uncommented_body)) {
                    $is_ps_loop = true;
                }

                if (!$is_ps_loop) {
                    return $m[0];
                }

                // Detect indent inside loop body
                $indent = '  ';
                if (preg_match('/\n([ \t]+)\S/', $body, $im)) {
                    $indent = $im[1];
                }

                $body = str_replace("@{$iter}.item.ID", "@{$iter}.item.id", $body);
                $body = str_replace("@{$iter}.item.post_title", "@{$iter}.item.title", $body);
                $body = str_replace("@{$iter}.item.permalink", "@{$iter}.item.url", $body);
                $body = preg_replace(
                    '/\[php\.get_(?:the_)?permalink\s+p1=[\'"]\{@' . $iq . '\.item\.id\}[\'"]\s*\/?\]/i',
                    "[aw2.get @{$iter}.item.url /]",
                    $body
                );

                // Rewrite `[aw2.get @iter.item.featured_image_url size='...' /]` -> `[php.get_the_post_thumbnail_url p1="{@iter.item.id}" p2="size" /]`
                $body = (string) preg_replace_callback(
                    '/\[aw2\.get\s+@' . $iq . '\.item\.featured_image_url\b([^\]]*)\]/i',
                    function ($fm) use ($iter) {
                        $fattrs = $fm[1];
                        $size = 'full';
                        if (preg_match('/\bsize=(?:[\'"]([a-zA-Z0-9_-]+)[\'"]|([a-zA-Z0-9_-]+))/i', $fattrs, $szm)) {
                            $size = $szm[1] !== '' ? $szm[1] : ($szm[2] ?? 'full');
                        }
                        $set_attr = '';
                        if (preg_match('/\b(?:o\.)?set=(?:[\'"]([^\'"]+)[\'"]|([^\s\/\]]+))/i', $fattrs, $sm)) {
                            $target_var = $sm[1] !== '' ? $sm[1] : ($sm[2] ?? '');
                            if ($target_var !== '') {
                                $set_attr = ' o.set="' . $target_var . '"';
                            }
                        }
                        return '[php.get_the_post_thumbnail_url p1="{@' . $iter . '.item.id}" p2="' . $size . '"' . $set_attr . ' /]';
                    },
                    $body
                );

                $uncommented_after = (string) preg_replace('/\/\/\*\*.*?\*\*\/\//s', '', $body);
                $prepends = [];
                if (preg_match('/@' . $iq . '\.item\.(?:featured_image_url|featured_image\.url)\b/', $uncommented_after)) {
                    if (strpos($body, 'o.set="do.@featured_image_url"') === false) {
                        $prepends[] = "{$indent}[php.get_the_post_thumbnail_url p1=\"{@{$iter}.item.id}\" p2=\"full\" o.set=\"do.@featured_image_url\" /]";
                    }
                    $body = preg_replace(
                        '/@' . $iq . '\.item\.(?:featured_image_url|featured_image\.url)\b/',
                        'do.@featured_image_url',
                        $body
                    );
                }

                if (preg_match('/@' . $iq . '\.item\.(?:featured_image_id|thumbnail_id|post_thumbnail_id|featured_image\.id)\b/', $uncommented_after)) {
                    if (strpos($body, 'o.set="do.@featured_image_id"') === false) {
                        $prepends[] = "{$indent}[php.get_post_thumbnail_id p1=\"{@{$iter}.item.id}\" o.set=\"do.@featured_image_id\" /]";
                    }
                    $body = preg_replace(
                        '/@' . $iq . '\.item\.(?:featured_image_id|thumbnail_id|post_thumbnail_id|featured_image\.id)\b/',
                        'do.@featured_image_id',
                        (string) $body
                    );
                }

                if (preg_match('/@' . $iq . '\.item\.(post_content|post_excerpt|post_name|post_date|post_status|post_type|post_author)\b/', $uncommented_after)) {
                    if (strpos((string) $body, '[query.get_post ') === false) {
                        $prepends[] = "{$indent}[query.get_post post_id=\"{@{$iter}.item.id}\" o.set=\"do.@post\" /]";
                    }
                    $body = preg_replace(
                        '/@' . $iq . '\.item\.(post_content|post_excerpt|post_name|post_date|post_status|post_type|post_author)\b/',
                        'do.@post.$1',
                        (string) $body
                    );
                }

                if (preg_match_all('/@' . $iq . '\.item\.meta\.([a-zA-Z0-9_-]+)/', $uncommented_after, $mm)) {
                    $meta_keys = array_values(array_unique($mm[1]));
                    foreach ($meta_keys as $mk) {
                        if (strpos((string) $body, "o.set=\"do.@{$mk}\"") === false) {
                            $prepends[] = "{$indent}[query.get_post_meta post_id=\"{@{$iter}.item.id}\" key=\"{$mk}\" o.set=\"do.@{$mk}\" /]";
                        }
                        $body = str_replace("@{$iter}.item.meta.{$mk}", "do.@{$mk}", (string) $body);
                    }
                }

                if (!empty($prepends)) {
                    $body = "\n" . implode("\n", $prepends) . ltrim((string) $body, "\r");
                    if (strpos($body, "\n\n") === 0) {
                        $body = "\n" . ltrim($body, "\n");
                    }
                }

                return "[loop.@{$iter} {$source}]{$body}[/loop.@{$iter}]";
            },
            (string) $rewritten
        );

        // Normalize invalid single-brace `{aw2.get <path>}` attribute lookups to `{<path>}`
        // (preserving valid double-brace `{{aw2.get ...}}` inline shortcode calls).
        $rewritten = preg_replace(
            '/(?<!\{)\{aw2\.get\s+([a-zA-Z0-9_@.-]+)\s*\}(?!\})/i',
            '{$1}',
            (string) $rewritten
        );

        // Adapt `[php.attachment_url_to_postid p1="{<image_path>}" set="template.id" /]` for hydrated
        // DGB image objects (`{id, url, alt}`), avoiding nested `[if.*]` tags inside outer conditions.
        $rewritten = preg_replace_callback(
            '/\[php\.attachment_url_to_postid\s+p1=[\'"]\{([^\}]+?)\}[' . "'" . '"]\s+(?:o\.)?set=[\'"]([^\'"]+)[\'"]\s*\/?\]/i',
            function ($m) {
                $raw = trim($m[1]);
                $tag = 'aw2.get';
                if (preg_match('/^(aw2\.get|template\.get)\s+(.+)$/i', $raw, $gm)) {
                    $tag = strtolower($gm[1]);
                    $raw = trim($gm[2]);
                }
                $path = preg_replace('/\.url$/', '', $raw);
                return '[' . $tag . ' ' . $path . '.id o.set="' . $m[2] . '" /]';
            },
            (string) $rewritten
        );

        // Unwrap `.id` / `.url` for hydrated DGB `{id, url, alt}` media fields when forwarding into
        // `[v3uiblocks.* data="{template.data}" /]` or when an inlined template expects ACF `return_format` (`id` / `url`).
        $media_formats = [];
        $media_all_names = [];
        $collect_media_formats = function (array $fields) use (&$collect_media_formats, &$media_formats, &$media_all_names): void {
            foreach ($fields as $fname => $fmeta) {
                if (!is_array($fmeta)) {
                    continue;
                }
                $ftype = (string) ($fmeta['type'] ?? '');
                $rf    = strtolower((string) ($fmeta['return_format'] ?? ''));
                $key   = (string) ($fmeta['name'] ?? $fname);
                if (in_array($ftype, ['image', 'file'], true) && $key !== '') {
                    $media_all_names[$key] = true;
                    if (in_array($rf, ['id', 'url'], true)) {
                        $media_formats[$key] = $rf;
                    }
                }
                if (!empty($fmeta['sub_fields']) && is_array($fmeta['sub_fields'])) {
                    $collect_media_formats($fmeta['sub_fields']);
                }
            }
        };
        if (!empty($acf_fields)) {
            $collect_media_formats($acf_fields);
        }
        foreach (array_keys($field_map) as $fm_key) {
            if (!isset($media_all_names[$fm_key]) && in_array(self::map_acf_type_to_dgb('', (string) $fm_key), ['image', 'file'], true)) {
                $media_all_names[(string) $fm_key] = true;
            }
        }

        if (!empty($media_all_names)) {
            // Normalize uppercase `.ID` on DGB `{id, url, alt}` media objects
            foreach (array_keys($media_all_names) as $mname) {
                $rewritten = preg_replace(
                    '/\b' . preg_quote($mname, '/') . '\.ID\b/',
                    $mname . '.id',
                    (string) $rewritten
                );
            }

            // Rewrite `[php.wp_get_attachment_* p1="{<media_path>}" ...]` -> `p1="{<media_path>.id}"`
            $rewritten = preg_replace_callback(
                '/(\[php\.wp_get_attachment_[a-z0-9_]+\b[^\]]*?\bp1=[\'"]\{\{?)([^\}]+?)(\}\}?[\'"][^\]]*\])/i',
                function ($m) use ($media_all_names) {
                    $path = trim($m[2]);
                    if (preg_match('/\.(?:id|url)$/i', $path) || strpos($path, 'do.@') === 0) {
                        return $m[0];
                    }
                    $leaf = preg_replace('/^.*\./', '', $path);
                    if (!isset($media_all_names[$leaf])) {
                        return $m[0];
                    }
                    return $m[1] . $path . '.id' . $m[3];
                },
                (string) $rewritten
            );

            // Rewrite `attachment_id="{<media_path>}"` (e.g. `[aw2.get attachment_url attachment_id="{...}"]`)
            // and `[wp.attachment.image id="{<media_path>}"]` -> append `.id` for DGB `{id, url, alt}` media objects.
            $rewritten = preg_replace_callback(
                '/(\battachment_id=[\'"]\{\{?(?:aw2\.get\s+)?)([^\}]+?)(\}\}?[\'"])/i',
                function ($m) use ($media_all_names) {
                    $path = trim($m[2]);
                    if (preg_match('/\.(?:id|url)$/i', $path) || strpos($path, 'do.@') === 0) {
                        return $m[0];
                    }
                    $leaf = preg_replace('/^.*\./', '', $path);
                    if (!isset($media_all_names[$leaf])) {
                        return $m[0];
                    }
                    return $m[1] . $path . '.id' . $m[3];
                },
                (string) $rewritten
            );
            $rewritten = preg_replace_callback(
                '/(\[wp\.attachment\.image\b[^\]]*?\bid=[\'"]\{\{?(?:aw2\.get\s+)?)([^\}]+?)(\}\}?[\'"][^\]]*\])/i',
                function ($m) use ($media_all_names) {
                    $path = trim($m[2]);
                    if (preg_match('/\.(?:id|url)$/i', $path) || strpos($path, 'do.@') === 0) {
                        return $m[0];
                    }
                    $leaf = preg_replace('/^.*\./', '', $path);
                    if (!isset($media_all_names[$leaf])) {
                        return $m[0];
                    }
                    return $m[1] . $path . '.id' . $m[3];
                },
                (string) $rewritten
            );

            // Quote unquoted `<img src=[...]>` attributes so empty URLs emit `src=""` instead of eating the next attribute (e.g. `width="100"`).
            $rewritten = preg_replace_callback(
                '/(<img\b[^>]*?\bsrc=)(\[[^\]]+\])/i',
                static fn($m) => $m[1] . '"' . $m[2] . '"',
                (string) $rewritten
            );

            // Unwrap `.url` when a DGB `{id, url, alt}` media field is passed to `image_url=` / `media_url=`
            // or HTML `<img src="...">` attributes, preventing array-to-string errors.
            $rewritten = preg_replace_callback(
                '/(\b(?:image_url|media_url)=[\'"]\{\{?)([^\}]+?)(\}\}?[\'"])/i',
                function ($m) use ($media_all_names) {
                    $path = trim($m[2]);
                    $leaf = preg_replace('/^.*\./', '', $path);
                    if (!isset($media_all_names[$leaf])) {
                        return $m[0];
                    }
                    return $m[1] . $path . '.url' . $m[3];
                },
                (string) $rewritten
            );

            $media_attr_all = [];
            foreach (array_keys($media_all_names) as $mk_name) {
                $media_attr_all[$resolve_attr($mk_name)] = $media_formats[$mk_name] ?? 'url';
            }
            $delegated_media_exp = $has_local_template_data ? self::detect_delegated_media_expectations((string) $rewritten) : [];

            // Inside `[arr.create set="template.data"]...[/arr.create]`, bare `[template.get <media_attr> /]`
            // outputs into a scalar array key and MUST unwrap `.url` (or `.id` when expected by a delegated service).
            if ($has_local_template_data) {
                $rewritten = preg_replace_callback(
                    '/(\[arr\.create\b[^\]]*\b(?:o\.)?set\s*=\s*[\'"]template\.data[\'"][^\]]*\])(.*?)(\[\/arr\.create\])/is',
                    function ($am) use ($media_attr_all, $delegated_media_exp) {
                        $inner = preg_replace_callback(
                            '/\[([a-zA-Z0-9_-]+)\](\[template\.get\s+)([a-zA-Z0-9_.-]+?)(\.(?:id|url))?(\s*\/?\])\[\/\1\]/i',
                            function ($km) use ($media_attr_all, $delegated_media_exp) {
                                $data_key = $km[1];
                                $attr     = $km[3];
                                $cur_ext  = $km[4] ?? '';
                                $exp_fmt  = $delegated_media_exp[$data_key]['format'] ?? '';
                                if ($exp_fmt !== '' && (isset($media_attr_all[$attr]) || $cur_ext !== '')) {
                                    return "[{$data_key}]{$km[2]}{$attr}.{$exp_fmt}{$km[5]}[/{$data_key}]";
                                }
                                if ($cur_ext === '' && isset($media_attr_all[$attr])) {
                                    return "[{$data_key}]{$km[2]}{$attr}.{$media_attr_all[$attr]}{$km[5]}[/{$data_key}]";
                                }
                                return $km[0];
                            },
                            $am[2]
                        );
                        $inner = preg_replace_callback(
                            '/(\[template\.get\s+)([a-zA-Z0-9_.-]+)(\s*\/?\])/i',
                            function ($tm) use ($media_attr_all) {
                                $attr = $tm[2];
                                if (!isset($media_attr_all[$attr])) {
                                    return $tm[0];
                                }
                                return $tm[1] . $attr . '.' . $media_attr_all[$attr] . $tm[3];
                            },
                            (string) $inner
                        );
                        return $am[1] . $inner . $am[3];
                    },
                    (string) $rewritten
                );
            }

            // Inside `<img ... src="[template.get <media> /]">` or `src="[aw2.get @iter.item.<media> /]"`, unwrap `.url`
            $rewritten = preg_replace_callback(
                '/(\bsrc=[\'"]\[template\.get\s+)([a-zA-Z0-9_.-]+)(\s*\/?\][\'"])/i',
                function ($m) use ($media_attr_all) {
                    if (!isset($media_attr_all[$m[2]])) {
                        return $m[0];
                    }
                    return $m[1] . $m[2] . '.url' . $m[3];
                },
                (string) $rewritten
            );
            $rewritten = preg_replace_callback(
                '/(\bsrc=[\'"]\[aw2\.get\s+@[a-zA-Z0-9_-]+\.item\.)([a-zA-Z0-9_-]+)(\s*\/?\][\'"])/i',
                function ($m) use ($media_all_names) {
                    if (!isset($media_all_names[$m[2]])) {
                        return $m[0];
                    }
                    return $m[1] . $m[2] . '.url' . $m[3];
                },
                (string) $rewritten
            );
        } else {
            $rewritten = preg_replace_callback(
                '/(<img\b[^>]*?\bsrc=)(\[[^\]]+\])/i',
                static fn($m) => $m[1] . '"' . $m[2] . '"',
                (string) $rewritten
            );
        }

        // Track keys written as URL/ID strings inside local `[arr.create set="template.(data|content).<arr>.new"]`
        // (and `[aw2.set main="template.(data|content).<arr>.{...}.<key>"]`) so later loops reading those
        // arrays do NOT double-append `.url` / `.id` (e.g. `drupal-whychhose`, `drupal-timeline-block`).
        $local_string_media_keys = [];
        $uncommented_for_local = (string) preg_replace('/\/\/\*.*?\*\/\/|\/\/\*\*.*?\*\*\/\//s', '', (string) $rewritten);
        if (preg_match_all('/\[arr\.create\b[^\]]*\b(?:o\.)?set\s*=\s*[\'"](template\.(?:data|content)\.[a-zA-Z0-9_-]+)\.new[\'"][^\]]*\](.*?)\[\/arr\.create\]/is', $uncommented_for_local, $lam, PREG_SET_ORDER)) {
            foreach ($lam as $la) {
                $arr_path = $la[1];
                $la_body  = $la[2];
                if (preg_match_all('/\[([a-zA-Z0-9_-]+)\]((?:(?!\[\/\1\]).)*)\[\/\1\]/is', $la_body, $km, PREG_SET_ORDER)) {
                    foreach ($km as $kv) {
                        $sub_k = $kv[1];
                        $sub_v = $kv[2];
                        if (preg_match('/\battachment_url\b|\bwp_get_attachment_image_url\b|\bget_the_post_thumbnail_url\b|\bwp_get_attachment_url\b|\bget_post_thumbnail_id\b|\.(?:url|id)\s*\/?\]/i', $sub_v)) {
                            $local_string_media_keys[$arr_path][$sub_k] = true;
                        }
                    }
                }
            }
        }
        if (preg_match_all('/\[aw2\.set\b[^\]]*\bmain\s*=\s*[\'"](template\.(?:data|content)\.[a-zA-Z0-9_-]+)\.(?:\{[^}]+\}|\d+)\.([a-zA-Z0-9_-]+)[\'"][^\]]*\](.*?)\[\/aw2\.set\]/is', $uncommented_for_local, $lsm, PREG_SET_ORDER)) {
            foreach ($lsm as $ls) {
                if (preg_match('/\battachment_url\b|\bwp_get_attachment_image_url\b|\bget_the_post_thumbnail_url\b|\bwp_get_attachment_url\b|\bget_post_thumbnail_id\b|\.(?:url|id)\s*\/?\]/i', $ls[3])) {
                    $local_string_media_keys[$ls[1]][$ls[2]] = true;
                }
            }
        }
        if (preg_match_all('/\[(php\.(?:get_the_post_thumbnail_url|wp_get_attachment_url|wp_get_attachment_image_url|get_post_thumbnail_id)|aw2\.get)\b([^\]]*?)\b(?:o\.)?set\s*=\s*[\'"](template\.(?:data|content)\.[a-zA-Z0-9_-]+)\.(?:\{[^}]+\}|\d+)\.([a-zA-Z0-9_-]+)[\'"][^\]]*\]/i', $uncommented_for_local, $losm, PREG_SET_ORDER)) {
            foreach ($losm as $los) {
                $is_php_media = stripos($los[1], 'php.') === 0;
                if ($is_php_media || preg_match('/\battachment_url\b|\.(?:url|id)(?=\s|$)/i', $los[2])) {
                    $local_string_media_keys[$los[3]][$los[4]] = true;
                }
            }
        }

        // Strip erroneous trailing `.url` / `.id` on loops over local arrays whose keys are already URL/ID strings
        if (!empty($local_string_media_keys)) {
            $rewritten = (string) preg_replace_callback(
                '/(\[loop\.@([a-zA-Z0-9_-]+)\s+([^\]]+)\])(.*?)(\[\/loop\.@\2\])/is',
                function ($lm) use ($local_string_media_keys) {
                    $iter = $lm[2];
                    $src  = trim($lm[3]);
                    $body = $lm[4];
                    if (!isset($local_string_media_keys[$src])) {
                        return $lm[0];
                    }
                    $str_keys = array_keys($local_string_media_keys[$src]);
                    foreach ($str_keys as $sk) {
                        $body = (string) preg_replace(
                            '/(@' . preg_quote($iter, '/') . '\.item\.' . preg_quote($sk, '/') . ')\.(?:url|id)\b/',
                            '$1',
                            $body
                        );
                    }
                    return $lm[1] . $body . $lm[5];
                },
                (string) $rewritten
            );
        }

        if (!empty($media_formats)) {
            $media_attr_formats = [];
            foreach ($media_formats as $mf_name => $mf_rf) {
                $media_attr_formats[$resolve_attr($mf_name)] = $mf_rf;
            }
            $rewritten = preg_replace_callback(
                '/(\[template\.get\s+)([a-zA-Z0-9_.-]+)(\s*(?:[^\]]*?)?\/?\])/i',
                function ($m) use ($media_attr_formats) {
                    $attr = $m[2];
                    if (!isset($media_attr_formats[$attr])) {
                        return $m[0];
                    }
                    return $m[1] . $attr . '.' . $media_attr_formats[$attr] . $m[3];
                },
                (string) $rewritten
            );
            // Build character-offset skip spans for loops over locally-built string-media arrays
            // so nested loops (e.g. parent_tabs -> child_tabs) still unwrap properly.
            $skip_iter_spans = [];
            if (!empty($local_string_media_keys) && preg_match_all('/\[loop\.@([a-zA-Z0-9_-]+)\s+([^\]]+)\](.*?)\[\/loop\.@\1\]/is', (string) $rewritten, $slm, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
                foreach ($slm as $sl) {
                    $s_iter = $sl[1][0];
                    $s_src  = trim($sl[2][0]);
                    if (isset($local_string_media_keys[$s_src])) {
                        $s_start = (int) $sl[0][1];
                        $s_end   = $s_start + strlen($sl[0][0]);
                        $skip_iter_spans[] = [$s_iter, $s_start, $s_end, $local_string_media_keys[$s_src]];
                    }
                }
            }
            $should_skip_iter_field = static function (string $iter, string $field, int $offset) use ($skip_iter_spans): bool {
                foreach ($skip_iter_spans as [$s_iter, $s_start, $s_end, $s_keys]) {
                    if ($iter === $s_iter && isset($s_keys[$field]) && $offset >= $s_start && $offset <= $s_end) {
                        return true;
                    }
                }
                return false;
            };

            $rewritten = (string) preg_replace_callback(
                '/(\[aw2\.get\s+@([a-zA-Z0-9_-]+)\.item\.)([a-zA-Z0-9_-]+)(\s*\/?\s*\]|\s+[^\]]*\])/i',
                function ($m) use ($media_formats, $should_skip_iter_field) {
                    $iter   = (string) $m[2][0];
                    $field  = (string) $m[3][0];
                    $offset = (int) $m[0][1];
                    if (!isset($media_formats[$field]) || $should_skip_iter_field($iter, $field, $offset)) {
                        return $m[0][0];
                    }
                    return $m[1][0] . $field . '.' . $media_formats[$field] . $m[4][0];
                },
                (string) $rewritten,
                -1,
                $unused_cnt1,
                PREG_OFFSET_CAPTURE
            );
            $rewritten = (string) preg_replace_callback(
                '/(\{\{?(?:aw2\.get\s+)?@([a-zA-Z0-9_-]+)\.item\.)([a-zA-Z0-9_-]+)(\s*\}\}?)/i',
                function ($m) use ($media_formats, $should_skip_iter_field) {
                    $iter   = (string) $m[2][0];
                    $field  = (string) $m[3][0];
                    $offset = (int) $m[0][1];
                    if (!isset($media_formats[$field]) || $should_skip_iter_field($iter, $field, $offset)) {
                        return $m[0][0];
                    }
                    return $m[1][0] . $field . '.' . $media_formats[$field] . $m[4][0];
                },
                (string) $rewritten,
                -1,
                $unused_cnt2,
                PREG_OFFSET_CAPTURE
            );
        }

        // Strip uncommented debug `[path.dump/]` tags (e.g. `casestudy-block-case-study-by-industry` line 205),
        // leaving `//**...**//` comments untouched.
        $rewritten = (string) preg_replace_callback(
            '/(\/\/\*\*.*?\*\*\/\/)|[ \t]*\[[a-zA-Z0-9_.@-]+\.dump\s*\/?\][ \t]*\r?\n?/is',
            static fn($m) => (isset($m[1]) && $m[1] !== '') ? $m[1] : '',
            (string) $rewritten
        );

        // Deduplicate exact identical `[key]...[/key]` entries inside `[arr.create ...]`
        // (e.g. `campaign-banner`'s duplicate `[content]...[/content]`).
        $rewritten = (string) preg_replace_callback(
            '/(\[arr\.create\b[^\]]*\])(.*?)(\[\/arr\.create\])/is',
            static function ($am) {
                $body = $am[2];
                $seen = [];
                $new_body = (string) preg_replace_callback(
                    '/([ \t]*)\[([a-zA-Z0-9_-]+)\]((?:(?!\[\/\2\]).)*)\[\/\2\]([ \t]*\r?\n?)/is',
                    static function ($em) use (&$seen) {
                        $sig = strtolower($em[2]) . "\0" . trim($em[3]);
                        if (isset($seen[$sig])) {
                            return '';
                        }
                        $seen[$sig] = true;
                        return $em[0];
                    },
                    $body
                );
                return $am[1] . $new_body . $am[3];
            },
            (string) $rewritten
        );

        // Simplify verbose `[aw2.set main="X"][aw2.get Y /][/aw2.set]` wrappers into
        // `[aw2.get Y o.set="X" /]` (avoiding captured trailing whitespace and mismatched `[/aw2.set]` tags).
        $rewritten = (string) preg_replace_callback(
            '/\[aw2\.set\b[^\]]*\b(?:main\s*=\s*)?([\'"])([^\'"]+)\1\s*\]\s*\[aw2\.get\s+([^\]]+?)\s*\/?\s*\]\s*\[\/aw2\.set\]/is',
            static function ($m) {
                $target = trim($m[2]);
                $inner  = rtrim(trim($m[3]));
                if (preg_match('/\b(?:o\.)?set\s*=/i', $inner) || strpos($inner, '[') !== false) {
                    return $m[0];
                }
                return '[aw2.get ' . $inner . ' o.set="' . $target . '" /]';
            },
            (string) $rewritten
        );

        // Ensure ACF `wysiwyg` / rich-body `textarea` fields output directly inside `<div>...</div>`
        // preserve paragraph breaks via `the_content="true"` (DGB maps `wysiwyg` -> `textarea`, losing
        // ACF's automatic `wpautop()` formatting, e.g. `drupal-timeline-block`).
        $rich_top_fields = [];
        $rich_sub_fields = [];
        foreach ($acf_fields as $af_name => $af_meta) {
            if (!is_array($af_meta)) {
                continue;
            }
            $af_type = strtolower((string) ($af_meta['type'] ?? ''));
            if ($af_type === 'wysiwyg') {
                $rich_top_fields[(string) $af_name] = true;
            }
            if ($af_type === 'repeater' && !empty($af_meta['sub_fields']) && is_array($af_meta['sub_fields'])) {
                foreach ($af_meta['sub_fields'] as $sf_name => $sf_meta) {
                    $sf_type = strtolower((string) ($sf_meta['type'] ?? ''));
                    if (
                        $sf_type === 'wysiwyg'
                        || ($sf_type === 'textarea' && in_array(strtolower((string) $sf_name), ['content', 'description', 'body', 'year_detail', 'answer'], true))
                    ) {
                        $rich_sub_fields[(string) $sf_name] = true;
                    }
                }
            }
        }
        if (!empty($rich_sub_fields)) {
            $sub_alt = implode('|', array_map(static fn($k) => preg_quote($k, '/'), array_keys($rich_sub_fields)));
            $rewritten = (string) preg_replace(
                '/(<div\b[^>]*>\s*\[aw2\.get\s+@[a-zA-Z0-9_-]+\.item\.(?:' . $sub_alt . '))(\s*\/?\s*\]\s*<\/div>)/is',
                '$1 the_content="true"$2',
                (string) $rewritten
            );
        }
        if (!empty($rich_top_fields)) {
            $top_alt = implode('|', array_map(static fn($k) => preg_quote($k, '/'), array_keys($rich_top_fields)));
            $rewritten = (string) preg_replace(
                '/(<div\b[^>]*>\s*\[template\.get\s+(?:content|data)\.(?:' . $top_alt . '))(\s*\/?\s*\]\s*<\/div>)/is',
                '$1 the_content="true"$2',
                (string) $rewritten
            );
        }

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

        if (preg_match('/(select_?post|post_?select|related_?posts?)/i', $field_name)) {
            return 'post-select';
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
     * Build a single DGB control definition array (recursing into nested `row_repeater` controls)
     * with proper array/boolean/string defaults and type-specific properties.
     */
    private static function build_dgb_control_def(
        string $name,
        string $label,
        string $type,
        array $acf_meta = [],
        bool $is_observed_array = false,
        string $attr_name = '',
        array $repeater_subkeys = [],
        array $nested_repeaters = []
    ): array {
        if ($type === 'row_repeater') {
            $sub_fields = [];
            $sub_meta_map = $acf_meta['sub_fields'] ?? [];
            $sub_keys = !empty($repeater_subkeys) ? $repeater_subkeys : array_keys($sub_meta_map);
            foreach ($sub_keys as $sub) {
                $sf_meta = $sub_meta_map[$sub] ?? [];
                $sf_type = self::map_acf_type_to_dgb((string) ($sf_meta['type'] ?? 'text'), (string) $sub);
                if ($sf_type === 'text' && isset($nested_repeaters[$sub])) {
                    $sf_type = 'row_repeater';
                }
                $sf_label = !empty($sf_meta['label']) ? (string) $sf_meta['label'] : ucwords(str_replace(['_', '-'], ' ', $sub));
                $sub_fields[] = self::build_dgb_control_def(
                    sanitize_key($sub),
                    $sf_label,
                    $sf_type,
                    $sf_meta,
                    false,
                    '',
                    $nested_repeaters[$sub] ?? [],
                    $nested_repeaters
                );
            }
            $def = [
                'type'            => 'row_repeater',
                'name'            => $name,
                'label'           => $label,
                'repeater_fields' => $sub_fields,
            ];
            if ($attr_name !== '') {
                $def['attr_name'] = $attr_name;
            }
            if (!empty($acf_meta['instructions'])) {
                $def['help'] = (string) $acf_meta['instructions'];
            }
            return $def;
        }

        $is_multi = ($type === 'checkbox')
            || (in_array($type, ['post-select', 'taxonomy-select', 'select'], true)
                && (!empty($acf_meta['multiple']) || $is_observed_array));

        $default = '';
        if ($type === 'toggle') {
            $default = false;
        } elseif ($type === 'number') {
            $dv = $acf_meta['default_value'] ?? null;
            $default = is_numeric($dv) ? (0 + $dv) : 0;
        } elseif ($is_multi || $type === 'taxonomy-select') {
            $default = [];
        }

        $def = [
            'type'    => $type,
            'name'    => $name,
            'label'   => $label,
            'default' => $default,
        ];
        if ($attr_name !== '') {
            $def['attr_name'] = $attr_name;
        }
        if (!empty($acf_meta['instructions'])) {
            $def['help'] = (string) $acf_meta['instructions'];
        }

        if ($type === 'post-select') {
            $pts = array_values(array_filter((array) ($acf_meta['post_type'] ?? [])));
            $pt  = $pts[0] ?? 'post';
            $def['post_type'] = $pt;
            $def['multiple']  = $is_multi;
            if (function_exists('get_post_type_object')) {
                $pto = get_post_type_object($pt);
                if ($pto && !empty($pto->show_in_rest)) {
                    $def['rest_base'] = !empty($pto->rest_base) ? (string) $pto->rest_base : $pt;
                }
            }
        } elseif ($type === 'taxonomy-select') {
            $def['taxonomy'] = !empty($acf_meta['taxonomy']) ? (string) $acf_meta['taxonomy'] : 'category';
            $def['multiple'] = $is_multi;
        } elseif (in_array($type, ['select', 'radio', 'checkbox'], true)) {
            if ($type === 'select' && $is_multi) {
                $def['multiple'] = true;
            }
            if (!empty($acf_meta['choices'])) {
                $opts = [];
                foreach ($acf_meta['choices'] as $val => $lbl) {
                    $opts[] = ['label' => (string) $lbl, 'value' => (string) $val];
                }
                $def['options'] = $opts;
            }
        }

        return $def;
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
        $array_fields = array_flip((array) ($meta['array_fields'] ?? []));
        $nested_repeaters_map = (array) ($meta['nested_repeaters'] ?? []);
        $existing_controls = is_array($meta['existing_controls'] ?? null) ? $meta['existing_controls'] : [];
        $template_list_hints = self::infer_list_controls_from_template($legacy_template);

        // Index known acf_fields by raw `field_...` key as well so raw keys find their metadata
        $acf_by_key = [];
        foreach ($acf_fields as $af) {
            if (!empty($af['key'])) {
                $acf_by_key[$af['key']] = $af;
            }
        }

        foreach ($field_map as $old_key => $target_attr) {
            $target_attr = trim((string) $target_attr);
            if ($target_attr === '' || $target_attr === '_skip') {
                continue;
            }
            $acf_meta = $acf_fields[$old_key] ?? ($acf_by_key[$old_key] ?? null);
            if ($acf_meta === null && self::is_acf_field_key((string) $old_key)) {
                $acf_meta = self::resolve_acf_field_by_key((string) $old_key);
            }
            $acf_meta = is_array($acf_meta) ? $acf_meta : [];
            $label = !empty($acf_meta['label']) ? (string) $acf_meta['label'] : ucwords(str_replace(['_', '-'], ' ', $old_key));
            $parts = explode('.', $target_attr, 2);
            $ns = $parts[0] ?? 'content';
            $name = $parts[1] ?? sanitize_key($old_key);

            $existing_ctrl = $existing_controls[$target_attr] ?? ($existing_controls[$name] ?? ($existing_controls[$old_key] ?? null));
            $existing_type = is_array($existing_ctrl) ? strtolower((string) ($existing_ctrl['type'] ?? '')) : '';
            $tpl_hint = $template_list_hints[$old_key] ?? ($template_list_hints[$name] ?? null);
            $is_tpl_repeater = is_array($tpl_hint) && ($tpl_hint['type'] ?? '') === 'row_repeater';
            $is_tpl_post_select = is_array($tpl_hint) && ($tpl_hint['type'] ?? '') === 'post-select';

            $is_repeater = isset($repeaters[$old_key])
                || ($acf_meta['type'] ?? '') === 'repeater'
                || ($existing_type === 'row_repeater' && empty($acf_meta['type']))
                || ($is_tpl_repeater && empty($acf_meta['type']));

            if ($is_repeater) {
                $sub_keys = !empty($repeaters[$old_key])
                    ? $repeaters[$old_key]
                    : array_keys($acf_meta['sub_fields'] ?? []);
                $nested_for_rep = $nested_repeaters_map[$old_key] ?? [];
                if (empty($sub_keys) && is_array($existing_ctrl) && !empty($existing_ctrl['repeater_fields']) && is_array($existing_ctrl['repeater_fields'])) {
                    // Preserve existing repeater_fields verbatim when ACF/backup metadata is absent
                    $sub_fields_from_existing = $existing_ctrl['repeater_fields'];
                    $def = [
                        'type'            => 'row_repeater',
                        'name'            => $name,
                        'label'           => !empty($existing_ctrl['label']) ? (string) $existing_ctrl['label'] : $label,
                        'repeater_fields' => $sub_fields_from_existing,
                        'attr_name'       => $target_attr,
                    ];
                    if (!empty($acf_meta['instructions'])) {
                        $def['help'] = (string) $acf_meta['instructions'];
                    } elseif (!empty($existing_ctrl['help'])) {
                        $def['help'] = (string) $existing_ctrl['help'];
                    }
                } else {
                    if (empty($sub_keys) && $is_tpl_repeater && !empty($tpl_hint['sub_keys'])) {
                        $sub_keys = $tpl_hint['sub_keys'];
                    }
                    if (empty($nested_for_rep) && $is_tpl_repeater && !empty($tpl_hint['nested_repeaters'])) {
                        $nested_for_rep = $tpl_hint['nested_repeaters'];
                    }
                    $def = self::build_dgb_control_def(
                        $name,
                        $label,
                        'row_repeater',
                        $acf_meta,
                        true,
                        $target_attr,
                        $sub_keys,
                        $nested_for_rep
                    );
                }
            } else {
                $acf_type = (string) ($acf_meta['type'] ?? '');
                $is_obs_array = isset($array_fields[$old_key]) || (!empty($acf_meta['name']) && isset($array_fields[$acf_meta['name']]));
                $type = self::map_acf_type_to_dgb($acf_type, $old_key);
                if ($acf_type === '' && $is_tpl_post_select) {
                    $type = 'post-select';
                    $is_obs_array = true;
                } elseif ($acf_type === '' && $is_obs_array) {
                    if (preg_match('/(post|posts|casestudy|faq|related|testimonial)/i', (string) $old_key)) {
                        $type = 'post-select';
                    } elseif (preg_match('/(tax|term|cat|category|tag)/i', (string) $old_key)) {
                        $type = 'taxonomy-select';
                    } else {
                        $type = 'select';
                    }
                }
                // Never silently downgrade an existing richer control type to text/textarea when ACF metadata is missing
                $rich_types = ['post-select', 'taxonomy-select', 'select', 'radio', 'checkbox', 'toggle', 'image', 'file', 'number'];
                if ($acf_type === '' && in_array($type, ['text', 'textarea'], true) && in_array($existing_type, $rich_types, true)) {
                    $type = $existing_type;
                }
                if (is_array($existing_ctrl) && $type === $existing_type) {
                    if (!empty($existing_ctrl['multiple']) && empty($acf_meta['multiple'])) {
                        $is_obs_array = true;
                    }
                    if ($type === 'post-select' && empty($acf_meta['post_type']) && !empty($existing_ctrl['post_type'])) {
                        $acf_meta['post_type'] = [(string) $existing_ctrl['post_type']];
                    }
                    if ($type === 'taxonomy-select' && empty($acf_meta['taxonomy']) && !empty($existing_ctrl['taxonomy'])) {
                        $acf_meta['taxonomy'] = (string) $existing_ctrl['taxonomy'];
                    }
                    if (in_array($type, ['select', 'radio', 'checkbox'], true) && empty($acf_meta['choices']) && !empty($existing_ctrl['options']) && is_array($existing_ctrl['options'])) {
                        $choices = [];
                        foreach ($existing_ctrl['options'] as $opt) {
                            if (is_array($opt) && isset($opt['value'])) {
                                $choices[(string) $opt['value']] = (string) ($opt['label'] ?? $opt['value']);
                            }
                        }
                        if (!empty($choices)) {
                            $acf_meta['choices'] = $choices;
                        }
                    }
                    if ($type === 'number' && !isset($acf_meta['default_value']) && isset($existing_ctrl['default']) && is_numeric($existing_ctrl['default'])) {
                        $acf_meta['default_value'] = 0 + $existing_ctrl['default'];
                    }
                }
                // If template loops a post-select control, it MUST be multiple: true
                if ($type === 'post-select' && $is_tpl_post_select) {
                    $is_obs_array = true;
                }
                $def = self::build_dgb_control_def($name, $label, $type, $acf_meta, $is_obs_array, $target_attr);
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
            $render_str = self::rewrite_legacy_render_template($legacy_template, $field_map, $acf_fields);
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
                } elseif ($f['type'] === 'post-select' && !empty($f['multiple'])) {
                    $render_lines[] = "  [loop.@item template.{$attr}]";
                    $render_lines[] = "    <a class=\"awx-post-item\" href=\"[env.@item.item.url /]\">[env.@item.item.title /]</a>";
                    $render_lines[] = "  [/loop.@item]";
                } else {
                    $render_lines[] = "  <div class=\"awx-field-{$f['name']}\">[template.get {$attr} /]</div>";
                }
            }
            $render_lines[] = '  [template.get content.innerblocks /]';
            $render_lines[] = '</div>';
            $render_str = implode("\n", $render_lines);
        }

        $has_legacy = trim($legacy_template) !== '';
        $styles_body = $has_legacy
            ? "  .wp-block-dgb-{$slug} {\n    color: var(--awx-color-text);\n  }"
            : "  .wp-block-dgb-{$slug} {\n    padding: var(--awx-space-block-padding, 2rem);\n    color: var(--awx-color-text);\n  }";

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
{$styles_body}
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
     * In-memory cache of parsed `aw_gb_blocks` control definitions keyed by DGB slug.
     *
     * @var array<string, array<string, array>>
     */
    private static array $dgb_controls_cache = [];

    /**
     * In-memory cache of ACF fields keyed by `acf/<slug>` block name.
     *
     * @var array<string, array<string, array>>
     */
    private static array $block_acf_fields_cache = [];

    /**
     * Parse control field definitions from an existing `aw_gb_blocks` SFC post,
     * indexed by both `attr_name` (e.g. `content.select_post`) and `name` (`select_post`).
     *
     * @return array<string, array>
     */
    public static function get_dgb_block_controls(string $slug): array
    {
        $slug = self::sanitize_block_slug($slug);
        if ($slug === '') {
            return [];
        }
        if (isset(self::$dgb_controls_cache[$slug])) {
            return self::$dgb_controls_cache[$slug];
        }

        $controls = [];
        $post = self::find_post_by_slug_and_type($slug, 'aw_gb_blocks');
        if ($post && !empty($post->post_content)) {
            if (preg_match_all('/\[fields\s+new\](.*?)\[\/fields\]/is', (string) $post->post_content, $matches)) {
                foreach ($matches[1] as $raw_json) {
                    $def = json_decode(trim($raw_json), true);
                    if (!is_array($def)) {
                        continue;
                    }
                    if (!empty($def['attr_name'])) {
                        $controls[(string) $def['attr_name']] = $def;
                    }
                    if (!empty($def['name'])) {
                        $controls[(string) $def['name']] = $def;
                    }
                }
            }
        }

        self::$dgb_controls_cache[$slug] = $controls;
        return $controls;
    }

    /**
     * Hydrate a post ID (or partial object) into DGB's `{id, title, url}` post-select shape.
     *
     * @param mixed $raw
     * @return array{id:int, title:string, url:string}|null
     */
    private static function hydrate_dgb_post_item($raw): ?array
    {
        if (is_array($raw) && isset($raw['id'])) {
            $id = (int) $raw['id'];
        } elseif (is_numeric($raw)) {
            $id = (int) $raw;
        } else {
            return null;
        }

        if ($id <= 0) {
            return null;
        }

        $post = function_exists('get_post') ? get_post($id) : null;
        if ($post) {
            $title = function_exists('get_the_title')
                ? html_entity_decode((string) get_the_title($post), ENT_QUOTES, 'UTF-8')
                : (string) ($post->post_title ?? '');
            $url = function_exists('get_permalink') ? (string) get_permalink($post) : '';
            return [
                'id'    => $id,
                'title' => $title,
                'url'   => $url,
            ];
        }

        return [
            'id'    => $id,
            'title' => (is_array($raw) && isset($raw['title'])) ? (string) $raw['title'] : "Post #{$id}",
            'url'   => (is_array($raw) && isset($raw['url'])) ? (string) $raw['url'] : '',
        ];
    }

    /**
     * Hydrate an ACF post-select/relationship value (single ID or array of IDs)
     * into DGB's `{id, title, url}` object(s).
     *
     * @param mixed $val
     * @return mixed
     */
    private static function hydrate_post_select_value($val, bool $is_multi)
    {
        if ($is_multi) {
            if (!is_array($val)) {
                $val = ($val === '' || $val === null) ? [] : [$val];
            }
            $items = [];
            foreach ($val as $entry) {
                $hydrated = self::hydrate_dgb_post_item($entry);
                if ($hydrated !== null) {
                    $items[] = $hydrated;
                }
            }
            return $items;
        }

        if (is_array($val)) {
            $val = $val[0] ?? '';
        }
        if ($val === '' || $val === null) {
            return '';
        }
        $hydrated = self::hydrate_dgb_post_item($val);
        return $hydrated ?? '';
    }

    /**
     * Hydrate a term ID (or partial object / slug) into DGB's `{id, name, slug}` taxonomy-select shape.
     *
     * @param mixed $raw
     * @return array{id:int, name:string, slug:string}|null
     */
    private static function hydrate_dgb_term_item($raw, string $taxonomy = ''): ?array
    {
        $term = null;
        $id = 0;

        if (is_array($raw) && isset($raw['id'])) {
            $id = (int) $raw['id'];
        } elseif (is_numeric($raw)) {
            $id = (int) $raw;
        } elseif (is_string($raw) && $raw !== '' && $taxonomy !== '' && function_exists('get_term_by')) {
            $found = get_term_by('slug', $raw, $taxonomy);
            if ($found && !is_wp_error($found)) {
                $term = $found;
                $id = (int) $found->term_id;
            }
        }

        if ($id <= 0 && !$term) {
            return null;
        }

        if (!$term && function_exists('get_term')) {
            $found = ($taxonomy !== '') ? get_term($id, $taxonomy) : get_term($id);
            if ($found && !is_wp_error($found) && !empty($found->term_id)) {
                $term = $found;
            }
        }

        if ($term) {
            return [
                'id'   => (int) $term->term_id,
                'name' => html_entity_decode((string) $term->name, ENT_QUOTES, 'UTF-8'),
                'slug' => (string) $term->slug,
            ];
        }

        return [
            'id'   => $id,
            'name' => (is_array($raw) && isset($raw['name'])) ? (string) $raw['name'] : "Term #{$id}",
            'slug' => (is_array($raw) && isset($raw['slug'])) ? (string) $raw['slug'] : '',
        ];
    }

    /**
     * Hydrate an ACF taxonomy value (single ID or array of IDs) into DGB's array of
     * `{id, name, slug}` objects (matching `taxonomy-select`'s `default: []` schema).
     *
     * @param mixed $val
     * @return array<int, array{id:int, name:string, slug:string}>
     */
    private static function hydrate_taxonomy_select_value($val, string $taxonomy = ''): array
    {
        if ($val === '' || $val === null || $val === []) {
            return [];
        }
        if (!is_array($val)) {
            $val = [$val];
        }
        $items = [];
        foreach ($val as $entry) {
            $hydrated = self::hydrate_dgb_term_item($entry, $taxonomy);
            if ($hydrated !== null) {
                $items[] = $hydrated;
            }
        }
        return $items;
    }

    /**
     * Hydrate an attachment ID or URL into DGB's `{id, url, alt}` media object shape.
     *
     * @param mixed $raw
     * @return array{id:int, url:string, alt:string}|string
     */
    private static function hydrate_dgb_media_item($raw)
    {
        $id  = 0;
        $url = '';
        $alt = '';

        if (is_array($raw)) {
            $id  = (int) ($raw['id'] ?? 0);
            $url = (string) ($raw['url'] ?? '');
            $alt = (string) ($raw['alt'] ?? '');
        } elseif (is_numeric($raw)) {
            $id = (int) $raw;
        } elseif (is_string($raw) && trim($raw) !== '') {
            $url = trim($raw);
        }

        if ($id <= 0 && $url === '') {
            return '';
        }

        if ($id <= 0 && $url !== '' && function_exists('attachment_url_to_postid')) {
            $id = (int) attachment_url_to_postid($url);
        }
        if ($id > 0 && $url === '' && function_exists('wp_get_attachment_url')) {
            $resolved_url = wp_get_attachment_url($id);
            if (is_string($resolved_url)) {
                $url = $resolved_url;
            }
        }
        if ($id > 0 && $alt === '' && function_exists('get_post_meta')) {
            $alt = (string) get_post_meta($id, '_wp_attachment_image_alt', true);
        }

        return [
            'id'  => $id,
            'url' => $url,
            'alt' => $alt,
        ];
    }

    /**
     * Check whether a value looks like a parsed repeater row list (a 0-indexed list of associative row arrays).
     *
     * @param mixed $val
     */
    private static function is_repeater_rows_array($val): bool
    {
        if (!is_array($val) || empty($val)) {
            return false;
        }
        $expected = 0;
        foreach ($val as $idx => $row) {
            if ($idx !== $expected++ || !is_array($row) || empty($row)) {
                return false;
            }
            foreach (array_keys($row) as $rk) {
                if (!is_string($rk) || $rk === '') {
                    return false;
                }
            }
        }
        return true;
    }

    /**
     * Coerce an ACF `true_false` / DGB `toggle` value ("1", "0", "", true, false) to a strict PHP bool.
     *
     * @param mixed $val
     */
    private static function coerce_toggle_bool($val): bool
    {
        if (is_bool($val)) {
            return $val;
        }
        if (is_numeric($val)) {
            return ((float) $val) !== 0.0;
        }
        $str = strtolower(trim((string) $val));
        return in_array($str, ['1', 'true', 'yes', 'on'], true);
    }

    /**
     * Recursively hydrate `image`, `file`, `post-select`, `taxonomy-select`, `toggle`, and nested
     * `row_repeater` fields inside repeater rows.
     */
    private static function hydrate_repeater_rows(
        array $rows,
        array $dgb_repeater_fields = [],
        array $acf_sub_fields = [],
        array $nested_repeaters = []
    ): array {
        $dgb_by_name = [];
        foreach ($dgb_repeater_fields as $df) {
            if (is_array($df) && !empty($df['name'])) {
                $dgb_by_name[(string) $df['name']] = $df;
            }
        }

        $out = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            foreach ($row as $sub_key => $sub_val) {
                $sf_dgb = $dgb_by_name[$sub_key] ?? null;
                $sf_acf = $acf_sub_fields[$sub_key] ?? null;
                $sf_type = $sf_dgb['type'] ?? self::map_acf_type_to_dgb((string) ($sf_acf['type'] ?? ''), (string) $sub_key);

                $is_nested_rep = is_array($sub_val) && (
                    $sf_type === 'row_repeater'
                    || ($sf_acf && ($sf_acf['type'] ?? '') === 'repeater')
                    || isset($nested_repeaters[$sub_key])
                    || (!in_array($sf_type, ['post-select', 'taxonomy-select', 'image', 'file'], true) && self::is_repeater_rows_array($sub_val))
                );

                if ($is_nested_rep) {
                    $row[$sub_key] = self::hydrate_repeater_rows(
                        $sub_val,
                        $sf_dgb['repeater_fields'] ?? [],
                        $sf_acf['sub_fields'] ?? [],
                        $nested_repeaters
                    );
                } elseif (in_array($sf_type, ['image', 'file'], true)) {
                    $row[$sub_key] = self::hydrate_dgb_media_item($sub_val);
                } elseif ($sf_type === 'post-select') {
                    $is_multi = is_array($sub_val) || !empty($sf_dgb['multiple']) || !empty($sf_acf['multiple']);
                    $row[$sub_key] = self::hydrate_post_select_value($sub_val, $is_multi);
                } elseif ($sf_type === 'taxonomy-select') {
                    $tax = (string) ($sf_dgb['taxonomy'] ?? ($sf_acf['taxonomy'] ?? ''));
                    $row[$sub_key] = self::hydrate_taxonomy_select_value($sub_val, $tax);
                } elseif ($sf_type === 'toggle' || ($sf_acf && ($sf_acf['type'] ?? '') === 'true_false')) {
                    $row[$sub_key] = self::coerce_toggle_bool($sub_val);
                }
            }
            $out[] = $row;
        }
        return $out;
    }

    /**
     * Convert ACF block `data` array into flat DGB attributes using field_map and extra_params.
     *
     * @param array $context Optional context (`acf_block`, `target_slug`, `acf_fields`, `dgb_controls`, `dgb_fields`)
     *                       used to hydrate `post-select` fields into `{id, title, url}` + `_data`.
     */
    public static function convert_acf_attrs_to_dgb(array $acf_data, array $field_map, array $extra_params = [], array $context = []): array
    {
        $parsed = self::extract_clean_acf_fields($acf_data);
        $values = $parsed['values'];
        $field_keys = $parsed['field_keys'] ?? [];
        $raw_aliases = $parsed['raw_aliases'] ?? [];
        $nested_repeaters = $parsed['nested_repeaters'] ?? [];
        $attrs = [];

        $block_acf_fields = is_array($context['acf_fields'] ?? null) ? $context['acf_fields'] : [];
        if (empty($block_acf_fields) && !empty($context['acf_block'])) {
            $blk_name = (string) $context['acf_block'];
            if (!isset(self::$block_acf_fields_cache[$blk_name])) {
                self::$block_acf_fields_cache[$blk_name] = self::fetch_acf_pro_fields_for_block($blk_name);
            }
            $block_acf_fields = self::$block_acf_fields_cache[$blk_name];
        }

        $dgb_controls = is_array($context['dgb_controls'] ?? null) ? $context['dgb_controls'] : [];
        if (empty($dgb_controls) && is_array($context['dgb_fields'] ?? null)) {
            foreach ($context['dgb_fields'] as $df) {
                if (!is_array($df)) {
                    continue;
                }
                if (!empty($df['attr_name'])) {
                    $dgb_controls[(string) $df['attr_name']] = $df;
                }
                if (!empty($df['name'])) {
                    $dgb_controls[(string) $df['name']] = $df;
                }
            }
        }
        if (empty($dgb_controls) && !empty($context['target_slug'])) {
            $dgb_controls = self::get_dgb_block_controls((string) $context['target_slug']);
        }

        foreach ($values as $old_key => $val) {
            $raw_key = $raw_aliases[$old_key] ?? null;
            if (isset($field_map[$old_key])) {
                $target = trim((string) $field_map[$old_key]);
            } elseif ($raw_key !== null && isset($field_map[$raw_key])) {
                $target = trim((string) $field_map[$raw_key]);
            } else {
                $clean = sanitize_key($old_key);
                $ns = in_array(strtolower($clean), self::STYLE_KEYS, true) ? 'style' : 'content';
                $target = "{$ns}.{$clean}";
            }
            if ($target === '' || $target === '_skip') {
                continue;
            }

            $bare_name = (strpos($target, '.') !== false) ? explode('.', $target, 2)[1] : $target;
            $dgb_ctrl = $dgb_controls[$target] ?? ($dgb_controls[$bare_name] ?? null);

            $acf_meta = $block_acf_fields[$old_key] ?? null;
            if ($acf_meta === null && !empty($field_keys[$old_key])) {
                $acf_meta = self::resolve_acf_field_by_key((string) $field_keys[$old_key]);
            }

            $is_post_select = ($dgb_ctrl && ($dgb_ctrl['type'] ?? '') === 'post-select')
                || ($acf_meta && in_array($acf_meta['type'] ?? '', ['post_object', 'relationship'], true))
                || (!$dgb_ctrl && !$acf_meta && self::map_acf_type_to_dgb('', (string) $old_key) === 'post-select');

            $is_taxonomy_select = !$is_post_select && (
                ($dgb_ctrl && ($dgb_ctrl['type'] ?? '') === 'taxonomy-select')
                || ($acf_meta && ($acf_meta['type'] ?? '') === 'taxonomy')
            );

            $is_repeater = ($dgb_ctrl && ($dgb_ctrl['type'] ?? '') === 'row_repeater')
                || ($acf_meta && ($acf_meta['type'] ?? '') === 'repeater')
                || isset($parsed['repeaters'][$old_key]);

            $is_media = !$is_post_select && !$is_taxonomy_select && !$is_repeater && (
                ($dgb_ctrl && in_array($dgb_ctrl['type'] ?? '', ['image', 'file'], true))
                || ($acf_meta && in_array($acf_meta['type'] ?? '', ['image', 'file'], true))
                || (!$dgb_ctrl && !$acf_meta && in_array(self::map_acf_type_to_dgb('', (string) $old_key), ['image', 'file'], true))
            );

            $is_toggle = !$is_post_select && !$is_taxonomy_select && !$is_repeater && !$is_media && (
                ($dgb_ctrl && ($dgb_ctrl['type'] ?? '') === 'toggle')
                || ($acf_meta && ($acf_meta['type'] ?? '') === 'true_false')
            );

            if ($is_post_select || $is_taxonomy_select) {
                if ($is_post_select) {
                    $is_multi = is_array($val)
                        || ($dgb_ctrl && !empty($dgb_ctrl['multiple']))
                        || ($acf_meta && !empty($acf_meta['multiple']));
                    $hydrated = self::hydrate_post_select_value($val, $is_multi);
                } else {
                    $taxonomy = (string) ($dgb_ctrl['taxonomy'] ?? ($acf_meta['taxonomy'] ?? ''));
                    $hydrated = self::hydrate_taxonomy_select_value($val, $taxonomy);
                }
                $attrs[$target] = $hydrated;
                if (!isset($attrs['_data']) || !is_array($attrs['_data'])) {
                    $attrs['_data'] = [];
                }
                $attrs['_data'][$target] = $hydrated;
                $attrs['_data'][$bare_name] = $hydrated;
            } elseif ($is_repeater) {
                $attrs[$target] = is_array($val)
                    ? self::hydrate_repeater_rows(
                        $val,
                        $dgb_ctrl['repeater_fields'] ?? [],
                        $acf_meta['sub_fields'] ?? [],
                        $nested_repeaters[$old_key] ?? []
                    )
                    : [];
            } elseif ($is_media) {
                $attrs[$target] = self::hydrate_dgb_media_item($val);
            } elseif ($is_toggle) {
                $attrs[$target] = self::coerce_toggle_bool($val);
            } else {
                $attrs[$target] = $val;
            }
        }

        foreach ($extra_params as $attr => $val) {
            if ($val !== '' && !isset($attrs[$attr])) {
                $attrs[$attr] = $val;
            }
        }

        return $attrs;
    }

    /**
     * List all non-trashed posts that currently have a `_awx_pre_migration_content` ACF backup.
     *
     * @return array<int, array>
     */
    public static function scan_migrated_backups(): array
    {
        global $wpdb;
        if (!isset($wpdb)) {
            return [];
        }

        $sql = $wpdb->prepare(
            "SELECT p.ID, p.post_title, p.post_type, p.post_status, p.post_content, pm.meta_value AS backup_content
             FROM {$wpdb->posts} p
             INNER JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id
             WHERE pm.meta_key = %s
             AND pm.meta_value != ''
             AND p.post_status != 'trash'
             ORDER BY p.post_type ASC, p.ID ASC",
            '_awx_pre_migration_content'
        );

        $rows = $wpdb->get_results($sql);
        if (!is_array($rows)) {
            return [];
        }

        $pages = [];
        foreach ($rows as $row) {
            $backup_blocks = parse_blocks((string) $row->backup_content);
            $acf_found = [];
            self::collect_block_names($backup_blocks, $acf_found);

            $has_acf = strpos((string) $row->post_content, '<!-- wp:acf/') !== false;
            $has_dgb = strpos((string) $row->post_content, '<!-- wp:dgb/') !== false;
            if ($has_dgb && !$has_acf) {
                $status_label = 'Migrated (dgb/)';
            } elseif ($has_acf && !$has_dgb) {
                $status_label = 'Contains acf/';
            } elseif ($has_acf && $has_dgb) {
                $status_label = 'Mixed (acf/ + dgb/)';
            } else {
                $status_label = 'Updated';
            }

            $pages[] = [
                'ID'            => (int) $row->ID,
                'title'         => $row->post_title ?: "(Untitled #{$row->ID})",
                'post_type'     => (string) $row->post_type,
                'post_status'   => (string) $row->post_status,
                'edit_url'      => function_exists('get_edit_post_link') ? get_edit_post_link((int) $row->ID, 'raw') : '',
                'acf_blocks'    => array_count_values($acf_found),
                'current_state' => $status_label,
            ];
        }

        return $pages;
    }

    /**
     * Migrate (or dry-run preview) all `acf/` blocks on a given post to `dgb/` blocks.
     *
     * @param array<string, array> $block_mappings Keyed by `acf/<slug>` => ['target' => 'dgb/<slug>', 'field_map' => [...], 'extra_attrs' => [...]]
     */
    public static function migrate_post_blocks(int $post_id, array $block_mappings, bool $dry_run = true, bool $from_backup = false): array
    {
        $post = get_post($post_id);
        if (!$post) {
            return ['ok' => false, 'changed' => 0, 'message' => "Post #{$post_id} not found."];
        }

        $source_content = (string) $post->post_content;
        if ($from_backup) {
            $backup = get_post_meta($post_id, '_awx_pre_migration_content', true);
            if ($backup === '') {
                return ['ok' => false, 'changed' => 0, 'message' => "No pre-migration ACF backup found for Post #{$post_id}."];
            }
            $source_content = (string) $backup;
        }

        $blocks = parse_blocks($source_content);
        $changed = 0;
        $migrated_tree = self::walk_and_replace_blocks($blocks, $block_mappings, $changed);
        $new_content = serialize_blocks($migrated_tree);

        if ($dry_run) {
            $prefix = $from_backup ? 'Dry-run (from ACF backup)' : 'Dry-run';
            return [
                'ok'          => true,
                'dry_run'     => true,
                'post_id'     => $post_id,
                'changed'     => $changed,
                'old_content' => $source_content,
                'new_content' => $new_content,
                'message'     => "{$prefix}: {$changed} block(s) would be replaced in Post #{$post_id}.",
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
            'message' => $from_backup
                ? "Re-migrated {$changed} block(s) from ACF backup in Post #{$post_id}."
                : "Replaced {$changed} block(s) in Post #{$post_id} (backup saved).",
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
                        $map['extra_attrs'] ?? [],
                        [
                            'acf_block'   => $name,
                            'target_slug' => $target_slug,
                        ]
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

    /**
     * Extract field_map and ACF-equivalent field metadata from a DGB SFC's `[templates.add controls]` JSON.
     *
     * @return array{field_map:array<string, string>, acf_fields:array<string, array>}
     */
    private static function extract_acf_like_fields_from_sfc(string $sfc): array
    {
        $field_map = [];
        $acf_fields = [];

        $convert_ctrl = function (array $def) use (&$convert_ctrl): array {
            $type = strtolower((string) ($def['type'] ?? 'text'));
            $name = (string) ($def['name'] ?? '');
            $acf_type = 'text';
            switch ($type) {
                case 'image':
                    $acf_type = 'image';
                    break;
                case 'file':
                    $acf_type = 'file';
                    break;
                case 'post-select':
                    $acf_type = 'post_object';
                    break;
                case 'taxonomy-select':
                    $acf_type = 'taxonomy';
                    break;
                case 'row_repeater':
                    $acf_type = 'repeater';
                    break;
                case 'textarea':
                    $acf_type = 'textarea';
                    break;
                case 'toggle':
                    $acf_type = 'true_false';
                    break;
                default:
                    $acf_type = $type;
            }
            $meta = [
                'name'          => $name,
                'label'         => (string) ($def['label'] ?? $name),
                'type'          => $acf_type,
                'multiple'      => !empty($def['multiple']),
                'taxonomy'      => (string) ($def['taxonomy'] ?? ''),
                'post_type'     => !empty($def['post_type']) ? [(string) $def['post_type']] : [],
                'return_format' => '',
            ];
            if ($acf_type === 'repeater' && !empty($def['repeater_fields']) && is_array($def['repeater_fields'])) {
                $subs = [];
                foreach ($def['repeater_fields'] as $rf) {
                    if (is_array($rf) && !empty($rf['name'])) {
                        $subs[(string) $rf['name']] = $convert_ctrl($rf);
                    }
                }
                $meta['sub_fields'] = $subs;
            }
            return $meta;
        };

        if (preg_match_all('/\[fields\s+new\](.*?)\[\/fields\]/is', $sfc, $fm)) {
            foreach ($fm[1] as $raw_json) {
                $def = json_decode(trim($raw_json), true);
                if (!is_array($def) || empty($def['name'])) {
                    continue;
                }
                $name = (string) $def['name'];
                $attr = (string) ($def['attr_name'] ?? ('content.' . $name));
                $field_map[$name] = $attr;
                $acf_fields[$name] = $convert_ctrl($def);
            }
        }

        return [
            'field_map'  => $field_map,
            'acf_fields' => $acf_fields,
        ];
    }

    /**
     * Audit a generated or saved DGB SFC (`aw_gb_blocks`) and return structured issues
     * with specific fix suggestions and auto-fixability flags.
     *
     * @return array<int, array{code:string, severity:string, message:string, suggestion:string, auto_fixable:bool}>
     */
    public static function audit_dgb_sfc_detailed(string $sfc, string $slug = ''): array
    {
        $issues = [];
        $add_issue = static function (string $code, string $severity, string $message, string $suggestion, bool $auto_fixable) use (&$issues): void {
            foreach ($issues as $existing) {
                if ($existing['code'] === $code && $existing['message'] === $message) {
                    return;
                }
            }
            $issues[] = [
                'code'         => $code,
                'severity'     => $severity,
                'message'      => $message,
                'suggestion'   => $suggestion,
                'auto_fixable' => $auto_fixable,
            ];
        };

        // 1. Validate controls JSON definitions
        $media_names = [];
        $media_attrs = [];
        if (preg_match_all('/\[fields\s+new\](.*?)\[\/fields\]/is', $sfc, $fm)) {
            $collect_media_ctrl = function (array $def) use (&$collect_media_ctrl, &$media_names, &$media_attrs): void {
                $t = (string) ($def['type'] ?? '');
                if (in_array($t, ['image', 'file'], true)) {
                    $ctrl_name = (string) ($def['name'] ?? '');
                    // Scalar attachment ID controls (e.g. core `awx-*` / `wpoets-*` blocks with `name: "image_id"`, `default: 0`)
                    // store an integer ID rather than a DGB `{id, url, alt}` media object.
                    $is_scalar_id_ctrl = ($ctrl_name !== '' && preg_match('/_id$/i', $ctrl_name) === 1)
                        && array_key_exists('default', $def)
                        && is_int($def['default']);
                    if (!$is_scalar_id_ctrl) {
                        if ($ctrl_name !== '') {
                            $media_names[$ctrl_name] = true;
                        }
                        if (!empty($def['attr_name'])) {
                            $media_attrs[(string) $def['attr_name']] = true;
                        }
                    }
                }
                if (!empty($def['repeater_fields']) && is_array($def['repeater_fields'])) {
                    foreach ($def['repeater_fields'] as $rf) {
                        if (is_array($rf)) {
                            $collect_media_ctrl($rf);
                        }
                    }
                }
            };
            foreach ($fm[1] as $idx => $raw_json) {
                $def = json_decode(trim($raw_json), true);
                if (!is_array($def)) {
                    $add_issue(
                        'invalid_controls_json',
                        'error',
                        'Invalid JSON in controls field #' . ($idx + 1) . ' (' . json_last_error_msg() . ').',
                        'Fix the JSON syntax inside `[fields new]...[/fields]` for field #' . ($idx + 1) . '.',
                        false
                    );
                    continue;
                }
                $collect_media_ctrl($def);
            }
        }

        $render = self::extract_named_template($sfc, 'render');
        if ($render === '') {
            return $issues;
        }
        $render_clean = (string) preg_replace('/\/\/\*.*?\*\//s', '', $render);

        // 2. Unconverted ACF block-context calls ([php.get_field], [php.the_field], [php.get_fields], [php.have_rows], etc.)
        $direct_acf = self::find_block_acf_calls($render_clean);
        if (!empty($direct_acf)) {
            $rewritable_only = empty(array_diff($direct_acf, ['php.get_field', 'php.the_field']));
            $fn_list = implode(', ', array_map(static fn($f) => "[{$f}]", $direct_acf));
            $add_issue(
                $rewritable_only ? 'php_get_field' : 'acf_block_context_calls',
                'error',
                "Contains unconverted ACF block call(s): {$fn_list} (ACF block context is unavailable in DGB).",
                $rewritable_only
                    ? 'Rewrite `[php.get_field p1="<field>" ...]` / `[php.the_field ...]` to `[template.get content.<field> ...]` using the block controls mapping.'
                    : 'Replace ACF loop/object helpers (`php.have_rows`, `php.get_sub_field`, `php.get_fields`) with `[template.get content.<field> o.set=...]` + `[loop.@item ...]`.',
                $rewritable_only
            );
        }

        // 3. Delegated service calls ([v3uiblocks.*], [aw_elements.*], [gt_block.*], custom handlers, or nested helpers)
        //    that call php.get_field-like ACF functions at runtime.
        foreach (self::scan_delegated_services_for_acf($render_clean) as $hit) {
            $fn_list = implode(', ', array_map(static fn($f) => "[{$f}]", $hit['functions']));
            $add_issue(
                'delegated_service_acf_call',
                'error',
                "Service `[{$hit['service']}]` ({$hit['path']}) calls {$fn_list} which returns empty inside DGB blocks.",
                $hit['auto_fixable']
                    ? "Inline `{$hit['service']}` into `[templates.add render]` and rewrite its {$fn_list} calls to `content.*`."
                    : "Inline `{$hit['service']}` (or pass its needed fields in `data=\"{template.data}\"`) and replace {$fn_list} with DGB `content.*` attributes.",
                $hit['auto_fixable']
            );
        }

        // 4. Broken LESS `.{` in [css.style]
        if (preg_match('/\[css\.style\b[^\]]*\].*?(?:^|[\s;\}])\.\{/is', $render_clean)) {
            $has_uc = (bool) preg_match('/\b(?:o\.)?set\s*=\s*[\'"]template\.unique_class[\'"]/i', $render_clean);
            $add_issue(
                'broken_css_style_selector',
                'error',
                'Invalid `.{` selector inside [css.style] (throws Less_Exception_Chunk fatal error).',
                $has_uc
                    ? 'Restore `.[template.unique_class /]{` inside `[css.style]` and `[template.unique_class /]` on the target section class.'
                    : 'Replace `.{` inside `[css.style]` with a valid selector (`.awx-legacy-scope{`).',
                true
            );
        }

        // 5. Invalid `[aw2.get aw2.get ...]` or single-brace `{aw2.get ...}`
        if (stripos($render_clean, '[aw2.get aw2.get') !== false) {
            $add_issue(
                'double_aw2_get',
                'error',
                'Malformed `[aw2.get aw2.get ...]` tag detected.',
                'Collapse duplicate `aw2.get` to `[aw2.get <path> ...]`.',
                true
            );
        }
        if (preg_match('/(?<!\{)\{aw2\.get\s+[^\}]+\}(?!\})/i', $render_clean)) {
            $add_issue(
                'single_brace_aw2_get',
                'error',
                'Single-brace `{aw2.get ...}` attribute lookup detected.',
                'Replace single-brace `{aw2.get <path>}` with `{<path>}` (or `{{aw2.get ...}}`).',
                true
            );
        }

        // 6. Unconverted WP_Post / aw2 properties inside non-query loops
        $query_vars = [];
        if (preg_match_all('/\[(?:query\.(?:posts_builder|get_posts|get_post_terms)|mysqli\.[^\s\]]+)\b[^\]]*\b(?:o\.)?set=[\'"]([^\'"]+)[\'"]/i', $render_clean, $qm)) {
            foreach ($qm[1] as $qv) {
                $query_vars[] = $qv;
            }
        }
        // Also skip locally-built arrays (e.g. `template.data.blogs`, `template.content.slides`)
        // whose keys are populated manually via `aw2.set`, `o.set=`, or `arr.create` rather than DGB post-select.
        if (preg_match_all('/\[aw2\.set\b[^\]]*\b(?:main\s*=\s*)?[\'"]?(template\.(?:data|content)\.[a-zA-Z0-9_-]+)\.(?:\{[^}]+\}|\d+|new)(?=\.|\s|[\'"\/\]])/i', $render_clean, $albm)) {
            foreach ($albm[1] as $ab) {
                $query_vars[] = $ab;
            }
        }
        if (preg_match_all('/\b(?:o\.)?set\s*=\s*[\'"](template\.(?:data|content)\.[a-zA-Z0-9_-]+)\.(?:\{[^}]+\}|\d+|new)(?=\.|\s|[\'"\/\]])/i', $render_clean, $alobm)) {
            foreach ($alobm[1] as $aob) {
                $query_vars[] = $aob;
            }
        }
        if (preg_match_all('/\[arr\.create\b[^\]]*\b(?:o\.)?set\s*=\s*[\'"](template\.(?:data|content)\.[a-zA-Z0-9_-]+)\.new[\'"]/i', $render_clean, $alcm)) {
            foreach ($alcm[1] as $ac) {
                $query_vars[] = $ac;
            }
        }
        $query_vars = array_values(array_unique($query_vars));
        if (preg_match_all('/\[loop\.@([a-zA-Z0-9_-]+)\s+([^\]]+)\](.*?)\[\/loop\.@\1\]/is', $render_clean, $lm, PREG_SET_ORDER)) {
            foreach ($lm as $loop) {
                $iter = $loop[1];
                $src  = trim($loop[2]);
                $body = $loop[3];
                if (preg_match('/\.posts\b/', $src)) {
                    continue;
                }
                $is_qv = false;
                foreach ($query_vars as $qv) {
                    if ($src === $qv || strpos($src, $qv . '.') === 0) {
                        $is_qv = true;
                        break;
                    }
                }
                if ($is_qv) {
                    continue;
                }
                if (preg_match('/@' . preg_quote($iter, '/') . '\.item\.(featured_image_url|featured_image_id|thumbnail_id|post_thumbnail_id|featured_image\.url|featured_image\.id|post_title|post_content|post_excerpt|post_name|post_date|permalink|ID|term_id|meta\.)/', $body, $pm)) {
                    $prop = $pm[1];
                    $is_repeater_loop = false;
                    $rep_attr = '';
                    $rep_fields_map = [];
                    if (preg_match_all('/\[fields\s+new\](.*?)\[\/fields\]/is', $sfc, $rfm_ps)) {
                        foreach ($rfm_ps[1] as $raw_rf) {
                            $rfd = json_decode(trim($raw_rf), true);
                            if (is_array($rfd) && strtolower((string) ($rfd['type'] ?? '')) === 'row_repeater' && !empty($rfd['name'])) {
                                $rep_fields_map[(string) $rfd['name']] = (string) ($rfd['attr_name'] ?? ('content.' . $rfd['name']));
                            }
                        }
                    }
                    foreach ($rep_fields_map as $rname => $rattr) {
                        $rname_q = preg_quote($rname, '/');
                        $rattr_q = preg_quote($rattr, '/');
                        if (
                            preg_match('/^(?:template\.)?(?:' . $rattr_q . '|(?:data|content)\.' . $rname_q . ')$/i', $src)
                            || preg_match('/\[(?:template|aw2)\.get\s+(?:template\.)?(?:' . $rattr_q . '|(?:data|content)\.' . $rname_q . ')\b[^\]]*\b(?:o\.)?set=[\'"]?' . preg_quote($src, '/') . '[\'"]?/i', $render_clean)
                        ) {
                            $is_repeater_loop = true;
                            $rep_attr = $rattr;
                            break;
                        }
                    }
                    if ($is_repeater_loop) {
                        $add_issue(
                            'post_select_legacy_prop',
                            'error',
                            "Loop `loop.@{$iter}` iterates `row_repeater` `{$rep_attr}` but accesses legacy post property `{$pm[0]}`.",
                            "Replace `{$pm[0]}` with the matching repeater subfield (e.g. `@{$iter}.item.title`) or remove it.",
                            false
                        );
                        continue;
                    }
                    $hint = "Rewrite `{$pm[0]}` for DGB `{id, title, url}` items";
                    if ($prop === 'featured_image_url' || $prop === 'featured_image.url') {
                        $hint = "Rewrite `{$pm[0]}` to `[php.get_the_post_thumbnail_url p1=\"{@{$iter}.item.id}\" p2=\"full\" /]`.";
                    } elseif (in_array($prop, ['featured_image_id', 'thumbnail_id', 'post_thumbnail_id', 'featured_image.id'], true)) {
                        $hint = "Inject `[php.get_post_thumbnail_id p1=\"{@{$iter}.item.id}\" o.set=\"do.@featured_image_id\" /]`.";
                    } elseif ($prop === 'term_id') {
                        $hint = "Replace `@{$iter}.item.term_id` with `@{$iter}.item.id`.";
                    }
                    $add_issue(
                        'post_select_legacy_prop',
                        'error',
                        "Loop `loop.@{$iter}` accesses `{$pm[0]}` which is unavailable on DGB post-select/taxonomy-select items.",
                        $hint,
                        true
                    );
                }
            }
        }

        // Build local string-media key map early so `bare_media_src` never falsely flags
        // local arrays whose icon/image keys are already flattened URL strings (e.g. `drupal-whychhose`, `drupal-timeline-block`).
        $audit_local_str_keys = [];
        if (preg_match_all('/\[arr\.create\b[^\]]*\b(?:o\.)?set\s*=\s*[\'"](template\.(?:data|content)\.[a-zA-Z0-9_-]+)\.new[\'"][^\]]*\](.*?)\[\/arr\.create\]/is', $render_clean, $alam, PREG_SET_ORDER)) {
            foreach ($alam as $la) {
                if (preg_match_all('/\[([a-zA-Z0-9_-]+)\]((?:(?!\[\/\1\]).)*)\[\/\1\]/is', $la[2], $km, PREG_SET_ORDER)) {
                    foreach ($km as $kv) {
                        if (preg_match('/\battachment_url\b|\bwp_get_attachment_image_url\b|\bget_the_post_thumbnail_url\b|\bwp_get_attachment_url\b|\bget_post_thumbnail_id\b|\.(?:url|id)\s*\/?\]/i', $kv[2])) {
                            $audit_local_str_keys[$la[1]][$kv[1]] = true;
                        }
                    }
                }
            }
        }
        if (preg_match_all('/\[aw2\.set\b[^\]]*\bmain\s*=\s*[\'"](template\.(?:data|content)\.[a-zA-Z0-9_-]+)\.(?:\{[^}]+\}|\d+)\.([a-zA-Z0-9_-]+)[\'"][^\]]*\](.*?)\[\/aw2\.set\]/is', $render_clean, $alsm, PREG_SET_ORDER)) {
            foreach ($alsm as $ls) {
                if (preg_match('/\battachment_url\b|\bwp_get_attachment_image_url\b|\bget_the_post_thumbnail_url\b|\bwp_get_attachment_url\b|\bget_post_thumbnail_id\b|\.(?:url|id)\s*\/?\]/i', $ls[3])) {
                    $audit_local_str_keys[$ls[1]][$ls[2]] = true;
                }
            }
        }
        if (preg_match_all('/\[(php\.(?:get_the_post_thumbnail_url|wp_get_attachment_url|wp_get_attachment_image_url|get_post_thumbnail_id)|aw2\.get)\b([^\]]*?)\b(?:o\.)?set\s*=\s*[\'"](template\.(?:data|content)\.[a-zA-Z0-9_-]+)\.(?:\{[^}]+\}|\d+)\.([a-zA-Z0-9_-]+)[\'"][^\]]*\]/i', $render_clean, $alosm, PREG_SET_ORDER)) {
            foreach ($alosm as $alos) {
                $is_php_media = stripos($alos[1], 'php.') === 0;
                if ($is_php_media || preg_match('/\battachment_url\b|\.(?:url|id)(?=\s|$)/i', $alos[2])) {
                    $audit_local_str_keys[$alos[3]][$alos[4]] = true;
                }
            }
        }
        $audit_skip_spans = [];
        if (!empty($audit_local_str_keys) && preg_match_all('/\[loop\.@([a-zA-Z0-9_-]+)\s+([^\]]+)\](.*?)\[\/loop\.@\1\]/is', $render_clean, $aslm, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
            foreach ($aslm as $asl) {
                $as_src = trim($asl[2][0]);
                if (isset($audit_local_str_keys[$as_src])) {
                    $as_start = (int) $asl[0][1];
                    $audit_skip_spans[] = [$asl[1][0], $as_start, $as_start + strlen($asl[0][0]), $audit_local_str_keys[$as_src]];
                }
            }
        }

        // 7. Bare media objects passed to image_url=/media_url=, wp_get_attachment_*, src=, or [arr.create set="template.data"]
        if (!empty($media_names)) {
            $media_alt = implode('|', array_map(fn($n) => preg_quote($n, '/'), array_keys($media_names)));
            if (preg_match('/\b(?:image_url|media_url)=[\'"]\{\{?(?:aw2\.get\s+)?[^\}]*?\.(' . $media_alt . ')\s*\}\}?[\'"]/i', $render_clean, $im)) {
                $add_issue(
                    'bare_media_url',
                    'error',
                    "Media field `{$im[1]}` passed to image_url=/media_url= without `.url` (passes array instead of URL string).",
                    "Append `.url` to `{$im[1]}` inside `image_url=` / `media_url=`.",
                    true
                );
            }
            if (preg_match('/\[php\.wp_get_attachment_[a-z0-9_]+\b[^\]]*?\bp1=[\'"]\{\{?(?:aw2\.get\s+)?[^\}]*?\.(' . $media_alt . ')\s*\}\}?[\'"]/i', $render_clean, $wm)) {
                $add_issue(
                    'bare_media_attachment_id',
                    'error',
                    "Media field `{$wm[1]}` passed to wp_get_attachment_* without `.id`.",
                    "Append `.id` to `{$wm[1]}` inside `p1=\"{...}\"`.",
                    true
                );
            }
            if (preg_match_all('/\bsrc=[\'"]\[aw2\.get\s+@([a-zA-Z0-9_-]+)\.item\.(' . $media_alt . ')\s*\/?\][\'"]/i', $render_clean, $sms, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
                foreach ($sms as $sm) {
                    $sm_iter = (string) $sm[1][0];
                    $sm_field = (string) $sm[2][0];
                    $sm_off = (int) $sm[0][1];
                    $in_local_str = false;
                    foreach ($audit_skip_spans as [$si, $ss, $se, $sks]) {
                        if ($sm_iter === $si && isset($sks[$sm_field]) && $sm_off >= $ss && $sm_off <= $se) {
                            $in_local_str = true;
                            break;
                        }
                    }
                    if (!$in_local_str) {
                        $add_issue(
                            'bare_media_src',
                            'warning',
                            "Media field `{$sm_field}` in `src=` outputs raw `{id, url, alt}` array without `.url`.",
                            "Use `@iter.item.{$sm_field}.url` inside `src=\"...\"`.",
                            true
                        );
                    }
                }
            }
        }
        if (!empty($media_attrs)) {
            $delegated_media_exp = self::detect_delegated_media_expectations($render_clean);
            if (preg_match('/\[arr\.create\b[^\]]*\b(?:o\.)?set\s*=\s*[\'"]template\.data[\'"][^\]]*\](.*?)\[\/arr\.create\]/is', $render_clean, $am)) {
                foreach (array_keys($media_attrs) as $ma) {
                    if (preg_match('/\[template\.get\s+' . preg_quote($ma, '/') . '\s*\/?\]/i', $am[1])) {
                        $add_issue(
                            'bare_media_in_arr_create',
                            'error',
                            "Media attribute `{$ma}` inside [arr.create set=\"template.data\"] lacks `.url` or `.id`.",
                            "Unwrap `{$ma}.url` (or `{$ma}.id` if UI block expects attachment ID) inside `[arr.create set=\"template.data\"]`.",
                            true
                        );
                    }
                }
                if (!empty($delegated_media_exp) && preg_match_all('/\[([a-zA-Z0-9_-]+)\]\[template\.get\s+([a-zA-Z0-9_.-]+?)\.(id|url)\s*\/?\]\[\/\1\]/i', $am[1], $dm, PREG_SET_ORDER)) {
                    foreach ($dm as $entry) {
                        $data_key = $entry[1];
                        $attr     = $entry[2];
                        $cur_fmt  = strtolower($entry[3]);
                        if (isset($media_attrs[$attr]) && isset($delegated_media_exp[$data_key])) {
                            $exp_fmt = $delegated_media_exp[$data_key]['format'];
                            $exp_svc = $delegated_media_exp[$data_key]['service'];
                            if ($exp_fmt !== $cur_fmt) {
                                $add_issue(
                                    'delegated_media_format_mismatch',
                                    'error',
                                    "Key `{$data_key}` passes `{$attr}.{$cur_fmt}`, but `[{$exp_svc}]` consumes `template.data.{$data_key}` as an attachment `{$exp_fmt}`.",
                                    "Change `[template.get {$attr}.{$cur_fmt} /]` to `[template.get {$attr}.{$exp_fmt} /]` inside `[arr.create set=\"template.data\"]`.",
                                    true
                                );
                            }
                        }
                    }
                }
            }
            foreach (array_keys($media_attrs) as $ma) {
                if (preg_match('/\bsrc=[\'"]\[template\.get\s+' . preg_quote($ma, '/') . '\s*\/?\][\'"]/i', $render_clean)) {
                    $add_issue(
                        'bare_media_src',
                        'warning',
                        "Media attribute `{$ma}` in `src=` lacks `.url`.",
                        "Use `[template.get {$ma}.url /]` inside `src=\"...\"`.",
                        true
                    );
                }
            }
        }

        // 8. Unconverted [php.attachment_url_to_postid p1="{...}"]
        if (preg_match('/\[php\.attachment_url_to_postid\s+p1=[\'"]\{([^\}]+?)\}[\'"]\s+(?:o\.)?set=/i', $render_clean)) {
            $add_issue(
                'legacy_attachment_url_to_postid',
                'warning',
                'Legacy `[php.attachment_url_to_postid]` call on DGB media object.',
                'Rewrite to `[aw2.get <path>.id o.set="..." /]` since DGB media objects already store `id`.',
                true
            );
        }

        // 9. Self-referential `template.data.*` / `[template.get data.*]` inside `[arr.create set="template.data"]`
        if (preg_match_all('/\[arr\.create\b[^\]]*\b(?:o\.)?set\s*=\s*[\'"]template\.data[\'"][^\]]*\](.*?)\[\/arr\.create\]/is', $render_clean, $srm, PREG_SET_ORDER)) {
            foreach ($srm as $sr) {
                $inner = $sr[1];
                if (preg_match_all('/\btemplate\.data\.([a-zA-Z0-9_-]+)|\[template\.get\s+data\.([a-zA-Z0-9_-]+)/i', $inner, $refs, PREG_SET_ORDER)) {
                    $ref_names = [];
                    foreach ($refs as $rf) {
                        $rn = $rf[1] !== '' ? $rf[1] : ($rf[2] ?? '');
                        if ($rn !== '') {
                            $ref_names[$rn] = true;
                        }
                    }
                    if (!empty($ref_names)) {
                        $list = implode(', ', array_keys($ref_names));
                        $add_issue(
                            'self_ref_template_data',
                            'error',
                            "Self-referential read inside `[arr.create set=\"template.data\"]` for field(s): {$list} (always empty while building `template.data`).",
                            'Rewrite `template.data.<field>` / `[template.get data.<field>]` inside `[arr.create set="template.data"]` to `content.<field>` (and unwrap `.id`/`.url` for media).',
                            true
                        );
                    }
                }
                // Duplicate [key]...[/key] entries inside `[arr.create set="template.data"]`
                if (preg_match_all('/\[([a-zA-Z0-9_-]+)\]((?:(?!\[\/\1\]).)*)\[\/\1\]/is', $inner, $dkm, PREG_SET_ORDER)) {
                    $by_key = [];
                    foreach ($dkm as $dk_hit) {
                        $by_key[$dk_hit[1]][] = trim($dk_hit[2]);
                    }
                    foreach ($by_key as $dk => $bodies) {
                        $cnt = count($bodies);
                        if ($cnt > 1) {
                            $all_identical = count(array_unique($bodies)) === 1;
                            $add_issue(
                                'duplicate_arr_create_key',
                                'warning',
                                "Duplicate key `[{$dk}]` ({$cnt}x) inside `[arr.create set=\"template.data\"]`.",
                                $all_identical
                                    ? "Remove the identical duplicate `[{$dk}]...[/{$dk}]` entry."
                                    : "Review and remove the duplicate `[{$dk}]...[/{$dk}]` entry manually.",
                                $all_identical
                            );
                        }
                    }
                }
            }
        }

        // 10. Bare DGB media objects passed to `attachment_id="{...}"` (e.g. `[aw2.get attachment_url ...]`)
        //     or `[wp.attachment.image id="{...}"]`
        if (!empty($media_names)) {
            $media_alt = implode('|', array_map(fn($n) => preg_quote($n, '/'), array_keys($media_names)));
            if (preg_match_all('/\battachment_id=[\'"]\{\{?(?:aw2\.get\s+)?([^\}]+?\.(' . $media_alt . '))\s*\}\}?[\'"]/i', $render_clean, $aidm, PREG_SET_ORDER)) {
                foreach ($aidm as $hit) {
                    $path = trim($hit[1]);
                    if (strpos($path, 'do.@') === 0) {
                        continue;
                    }
                    $add_issue(
                        'bare_media_attachment_id',
                        'error',
                        "Media field `{$path}` passed to `attachment_id=` without `.id` (passes full `{id, url, alt}` array).",
                        "Append `.id` to `{$path}` inside `attachment_id=\"{...}\"`.",
                        true
                    );
                }
            }
            if (preg_match_all('/\[wp\.attachment\.image\b[^\]]*?\bid=[\'"]\{\{?(?:aw2\.get\s+)?([^\}]+?\.(' . $media_alt . '))\s*\}\}?[\'"][^\]]*\]/i', $render_clean, $widm, PREG_SET_ORDER)) {
                foreach ($widm as $hit) {
                    $path = trim($hit[1]);
                    if (strpos($path, 'do.@') === 0) {
                        continue;
                    }
                    $add_issue(
                        'bare_media_attachment_id',
                        'error',
                        "Media field `{$path}` passed to `[wp.attachment.image id=...]` without `.id`.",
                        "Append `.id` to `{$path}` inside `id=\"{...}\"`.",
                        true
                    );
                }
            }
        }

        // 11. Unquoted `<img src=[...]>` (empty URL swallows the next attribute, e.g. `width="100"`)
        if (preg_match('/<img\b[^>]*?\bsrc=\[[^\]]+\]/i', $render_clean)) {
            $add_issue(
                'unquoted_img_src',
                'warning',
                'Unquoted `<img src=[...]>` attribute (an empty URL causes the browser to parse the next attribute as the image URL).',
                'Wrap the shortcode in quotes: `<img src="[...]" ...>`.',
                true
            );
        }

        // 12. Double-dereference on local arrays whose keys are already URL/ID strings
        //     (e.g. `drupal-whychhose`, `drupal-timeline-block`)
        if (!empty($audit_local_str_keys) && preg_match_all('/\[loop\.@([a-zA-Z0-9_-]+)\s+([^\]]+)\](.*?)\[\/loop\.@\1\]/is', $render_clean, $dlm, PREG_SET_ORDER)) {
            foreach ($dlm as $dl) {
                $d_iter = $dl[1];
                $d_src  = trim($dl[2]);
                $d_body = $dl[3];
                if (!isset($audit_local_str_keys[$d_src])) {
                    continue;
                }
                foreach (array_keys($audit_local_str_keys[$d_src]) as $sk) {
                    if (preg_match('/@' . preg_quote($d_iter, '/') . '\.item\.' . preg_quote($sk, '/') . '\.(url|id)\b/', $d_body, $ddm)) {
                        $add_issue(
                            'double_deref_local_array',
                            'error',
                            "Loop `loop.@{$d_iter}` reads `{$ddm[0]}` from `{$d_src}`, where `{$sk}` is already stored as a URL/ID string.",
                            "Remove `.{$ddm[1]}` so it reads `@{$d_iter}.item.{$sk}` directly.",
                            true
                        );
                    }
                }
            }
        }

        // 13. Writer-vs-reader key mismatch on locally populated `template.(data|content).<arr>` loops
        //     (e.g. `latest-work-faq-listing` writes ID/post_title/featured_image_url, reads id/title)
        $written_local_keys = [];
        if (preg_match_all('/\[aw2\.set\b[^\]]*\bmain\s*=\s*[\'"](template\.(?:data|content)\.[a-zA-Z0-9_-]+)\.(?:\{[^}]+\}|\d+)\.([a-zA-Z0-9_-]+)[\'"]/i', $render_clean, $wlkm, PREG_SET_ORDER)) {
            foreach ($wlkm as $wlk) {
                $written_local_keys[$wlk[1]][$wlk[2]] = true;
            }
        }
        if (preg_match_all('/\b(?:o\.)?set\s*=\s*[\'"](template\.(?:data|content)\.[a-zA-Z0-9_-]+)\.(?:\{[^}]+\}|\d+)\.([a-zA-Z0-9_-]+)[\'"]/i', $render_clean, $wolkm, PREG_SET_ORDER)) {
            foreach ($wolkm as $wolk) {
                $written_local_keys[$wolk[1]][$wolk[2]] = true;
            }
        }
        if (!empty($written_local_keys) && preg_match_all('/\[loop\.@([a-zA-Z0-9_-]+)\s+([^\]]+)\](.*?)\[\/loop\.@\1\]/is', $render_clean, $llm, PREG_SET_ORDER)) {
            foreach ($llm as $ll) {
                $l_iter = $ll[1];
                $l_src  = trim($ll[2]);
                $l_body = $ll[3];
                if (!isset($written_local_keys[$l_src])) {
                    continue;
                }
                $wkeys = $written_local_keys[$l_src];
                if (preg_match_all('/@' . preg_quote($l_iter, '/') . '\.item\.([a-zA-Z0-9_-]+)/', $l_body, $rkm)) {
                    $mismatched = [];
                    foreach (array_unique($rkm[1]) as $rk) {
                        if (!isset($wkeys[$rk]) && in_array($rk, ['id', 'title', 'url', 'featured_image'], true)) {
                            $mismatched[] = $rk;
                        }
                    }
                    if (!empty($mismatched)) {
                        $add_issue(
                            'local_array_key_mismatch',
                            'error',
                            "Loop `loop.@{$l_iter}` reads missing key(s) `" . implode(', ', $mismatched) . "` from locally-built `{$l_src}` (written keys: `" . implode(', ', array_keys($wkeys)) . "`).",
                            "Match the reader loop keys to the keys written into `{$l_src}` (or re-migrate this block from its legacy source).",
                            false
                        );
                    }
                }
            }
        }

        // 14. Thumbnail URL (`php.get_the_post_thumbnail_url`) erroneously passed as attachment ID
        //     to `wp_get_attachment_*` (e.g. `casestudy-block-new`)
        if (preg_match_all('/\[php\.get_the_post_thumbnail_url\b[^\]]*\b(?:o\.)?set=[\'"]([^\'"]+)[\'"]/i', $render_clean, $tum)) {
            foreach ($tum[1] as $tvar) {
                if (preg_match('/\[php\.wp_get_attachment_[a-z0-9_]+\b[^\]]*\bp1=[\'"]\{' . preg_quote($tvar, '/') . '\}[\'"]/i', $render_clean)) {
                    $add_issue(
                        'thumbnail_url_passed_as_id',
                        'error',
                        "Variable `{$tvar}` holds a URL from `php.get_the_post_thumbnail_url`, but is passed to `php.wp_get_attachment_*` (which expects an attachment ID).",
                        "Use `php.get_post_thumbnail_id` instead of `php.get_the_post_thumbnail_url`, or pass `{$tvar}` directly to `<img src=\"...\">`.",
                        false
                    );
                }
            }
        }

        // 15. Direct-output custom PHP helpers & debug dump calls
        //     (e.g. `faq-block`/`faq-listing` calling `php.generate_faq_schema_by_ids` which breaks REST Save)
        if (preg_match_all('/\[(php\.(?:generate_faq_schema_by_ids|echo|printf|print_r|var_dump|var_export))\b/i', $render_clean, $dpm)) {
            foreach (array_unique($dpm[1]) as $pfn) {
                $add_issue(
                    'direct_output_php_call',
                    'error',
                    "`[{$pfn}]` may echo output directly before headers/JSON, breaking Gutenberg REST saves (\"Updating failed\").",
                    "Update `{$pfn}` to return its output string instead of echoing, or wrap it with output buffering.",
                    false
                );
            }
        }
        if (preg_match_all('/\[([a-zA-Z0-9_.@-]+\.dump)\s*\/?\]/i', $render_clean, $ddmp)) {
            foreach (array_unique($ddmp[1]) as $dtag) {
                $add_issue(
                    'debug_dump_call',
                    'warning',
                    "Debug output shortcode `[{$dtag}/]` leaks raw internal data to visitors.",
                    "Remove `[{$dtag}/]` from `[templates.add render]`.",
                    true
                );
            }
        }

        // 16. Fallback scaffold render template (`awx-field-*`) when no legacy template was matched
        if (strpos($render_clean, 'awx-field-') !== false) {
            $add_issue(
                'fallback_render_template',
                'warning',
                'Block uses the plain fallback render template (`awx-field-*`); no legacy template was matched during migration.',
                'Verify its `service_handler` in the legacy site and regenerate/migrate the render template.',
                false
            );
        }

        // 17. Verbose `[aw2.set main="X"][aw2.get Y /][/aw2.set]` wrappers (can be simplified to `[aw2.get Y o.set="X" /]`)
        if (preg_match_all('/\[aw2\.set\b[^\]]*\b(?:main\s*=\s*)?([\'"])([^\'"]+)\1\s*\]\s*\[aw2\.get\s+([^\]]+?)\s*\/?\s*\]\s*\[\/aw2\.set\]/is', $render_clean, $vwm, PREG_SET_ORDER)) {
            $vw_count = 0;
            foreach ($vwm as $vw) {
                $inner = rtrim(trim($vw[3]));
                if (!preg_match('/\b(?:o\.)?set\s*=/i', $inner) && strpos($inner, '[') === false) {
                    $vw_count++;
                }
            }
            if ($vw_count > 0) {
                $add_issue(
                    'verbose_aw2_set_wrapper',
                    'warning',
                    "Contains {$vw_count} verbose `[aw2.set main=\"...\"][aw2.get ... /][/aw2.set]` wrapper(s) that capture whitespace and risk mismatched closing tags.",
                    'Simplify each to `[aw2.get <source> o.set="<target>" /]`.',
                    true
                );
            }
        }

        // 18. Control type mismatches where a scalar/single control is looped as a list
        //     or a `number` control carries a non-numeric string default (e.g. N1/N2 regressions).
        if (preg_match_all('/\[fields\s+new\](.*?)\[\/fields\]/is', $sfc, $cfm)) {
            $scalar_or_single = [];
            foreach ($cfm[1] as $raw_ctrl) {
                $ctrl = json_decode(trim($raw_ctrl), true);
                if (!is_array($ctrl) || empty($ctrl['name'])) {
                    continue;
                }
                $cname = (string) $ctrl['name'];
                $ctype = strtolower((string) ($ctrl['type'] ?? 'text'));
                $cattr = (string) ($ctrl['attr_name'] ?? ('content.' . $cname));

                if ($ctype === 'number' && array_key_exists('default', $ctrl) && !is_numeric($ctrl['default']) && $ctrl['default'] !== null) {
                    $add_issue(
                        'control_type_mismatch',
                        'error',
                        "Number control `{$cattr}` has non-numeric default `" . wp_json_encode($ctrl['default']) . "`, which can fail block schema validation on Save.",
                        'Set `"default": 0` (or another numeric default).',
                        false
                    );
                }

                if (in_array($ctype, ['text', 'textarea', 'number', 'toggle'], true)) {
                    $scalar_or_single[$cname] = ['type' => $ctype, 'attr' => $cattr, 'multi' => false];
                } elseif (in_array($ctype, ['post-select', 'taxonomy-select'], true) && empty($ctrl['multiple'])) {
                    $scalar_or_single[$cname] = ['type' => $ctype, 'attr' => $cattr, 'multi' => false];
                }
            }

            if (!empty($scalar_or_single)) {
                $loop_sources = [];
                if (preg_match_all('/\[loop\.@[a-zA-Z0-9_-]+\s+([^\s\]]+)/i', $render_clean, $lsm)) {
                    foreach ($lsm[1] as $ls) {
                        $loop_sources[trim($ls, "'\"{}")] = true;
                    }
                }
                foreach ($scalar_or_single as $cname => $info) {
                    $attr_q = preg_quote($info['attr'], '/');
                    $name_q = preg_quote($cname, '/');
                    $is_looped = false;
                    $loop_evidence = '';
                    foreach (array_keys($loop_sources) as $ls) {
                        if (preg_match('/^(?:template\.)?(?:' . $attr_q . '|(?:data|content)\.' . $name_q . ')$/i', $ls)) {
                            $is_looped = true;
                            $loop_evidence = $ls;
                            break;
                        }
                    }
                    if (!$is_looped) {
                        $assign_pat = '/\[(?:php\.get_field\b[^\]]*\bp1=[\'"]?' . $name_q . '[\'"]?|(?:template|aw2)\.get\s+(?:template\.)?(?:' . $attr_q . '|(?:data|content)\.' . $name_q . ')\b)[^\]]*\b(?:o\.)?set=[\'"]?([^\'"\s\/\]]+)[\'"]?/i';
                        if (preg_match_all($assign_pat, $render_clean, $am)) {
                            foreach ($am[1] as $avar) {
                                if (isset($loop_sources[$avar])) {
                                    $is_looped = true;
                                    $loop_evidence = $avar;
                                    break;
                                }
                            }
                        }
                    }
                    if ($is_looped) {
                        if (in_array($info['type'], ['post-select', 'taxonomy-select'], true)) {
                            $add_issue(
                                'control_type_mismatch',
                                'error',
                                "Control `{$info['attr']}` has `type: \"{$info['type']}\"` with `multiple: false`, but is looped over via `{$loop_evidence}`.",
                                'Set `"multiple": true` and `"default": []` (and verify its `post_type`/`taxonomy`).',
                                false
                            );
                        } else {
                            $add_issue(
                                'control_type_mismatch',
                                'error',
                                "Control `{$info['attr']}` has `type: \"{$info['type']}\"` but is looped over via `{$loop_evidence}` (WordPress will hide/drop list data on Save).",
                                'Restore it to `row_repeater` (with its sub-fields) or `post-select` (`multiple: true`).',
                                false
                            );
                        }
                    }
                }
            }
        }

        // 19. Rich-body `textarea` repeater subfields output directly inside `<div>...</div>`
        //     without `the_content="true"` (paragraphs collapse after ACF `wysiwyg` -> DGB `textarea`).
        if (preg_match_all('/\[fields\s+new\](.*?)\[\/fields\]/is', $sfc, $rfm)) {
            $rich_ta_subs = [];
            foreach ($rfm[1] as $raw_ctrl) {
                $ctrl = json_decode(trim($raw_ctrl), true);
                if (!is_array($ctrl) || strtolower((string) ($ctrl['type'] ?? '')) !== 'row_repeater') {
                    continue;
                }
                foreach (($ctrl['repeater_fields'] ?? []) as $rf) {
                    if (
                        is_array($rf)
                        && strtolower((string) ($rf['type'] ?? '')) === 'textarea'
                        && in_array(strtolower((string) ($rf['name'] ?? '')), ['content', 'description', 'body', 'year_detail', 'answer'], true)
                    ) {
                        $rich_ta_subs[(string) $rf['name']] = true;
                    }
                }
            }
            if (!empty($rich_ta_subs)) {
                foreach (array_keys($rich_ta_subs) as $rsub) {
                    if (preg_match('/<div\b[^>]*>\s*\[aw2\.get\s+@[a-zA-Z0-9_-]+\.item\.' . preg_quote($rsub, '/') . '\s*\/?\s*\]\s*<\/div>/is', $render_clean)) {
                        $add_issue(
                            'wysiwyg_missing_the_content',
                            'warning',
                            "Repeater textarea subfield `{$rsub}` is rendered inside `<div>` without `the_content=\"true\"` (line breaks/paragraphs will collapse into one block).",
                            "Add `the_content=\"true\"` to `[aw2.get @<iter>.item.{$rsub} /]`.",
                            true
                        );
                    }
                }
            }
        }

        return $issues;
    }

    /**
     * Infer `row_repeater` / multi `post-select` hints from a legacy render template
     * by inspecting fields assigned/passed into `[loop.@...]` blocks.
     *
     * @return array<string, array{type:string, sub_keys?:string[], nested_repeaters?:array<string, string[]>}>
     */
    private static function infer_list_controls_from_template(string $legacy_template): array
    {
        $hints = [];
        if (trim($legacy_template) === '') {
            return $hints;
        }
        $clean = (string) preg_replace('/\/\/\*\*.*?\*\*\/\//s', '', $legacy_template);
        $var_to_field = [];

        if (preg_match_all('/\[php\.get_field\b[^\]]*\bp1=[\'"]?([a-zA-Z0-9_-]+)[\'"]?[^\]]*\b(?:o\.)?set=[\'"]?([^\'"\s\/\]]+)[\'"]?/i', $clean, $gm, PREG_SET_ORDER)) {
            foreach ($gm as $m) {
                $var_to_field[$m[2]] = $m[1];
            }
        }
        if (preg_match_all('/\[(?:template|aw2)\.get\s+(?:template\.)?(?:data|content)\.([a-zA-Z0-9_-]+)\b[^\]]*\b(?:o\.)?set=[\'"]?([^\'"\s\/\]]+)[\'"]?/i', $clean, $tm, PREG_SET_ORDER)) {
            foreach ($tm as $m) {
                $var_to_field[$m[2]] = $m[1];
            }
        }

        if (!preg_match_all('/\[loop\.@([a-zA-Z0-9_-]+)\s+([^\s\]]+)\](.*?)\[\/loop\.@\1\]/is', $clean, $lm, PREG_SET_ORDER)) {
            return $hints;
        }

        foreach ($lm as $m) {
            $iter = $m[1];
            $src = trim($m[2], "'\"{}");
            $body = $m[3];
            $field = null;
            if (isset($var_to_field[$src])) {
                $field = $var_to_field[$src];
            } elseif (preg_match('/^(?:template\.)?(?:data|content)\.([a-zA-Z0-9_-]+)$/', $src, $sm)) {
                $field = $sm[1];
            }
            if ($field === null || $field === '') {
                continue;
            }
            $iter_q = preg_quote($iter, '/');
            $is_post_loop = (bool) preg_match('/@' . $iter_q . '\.item\.(?:ID|id|post_title|post_content|featured_image_url|excerpt|meta\.|url)\b/', $body)
                || (bool) preg_match('/\bselect_(?:post|posts|testimonial|testimonials|case_studies)\b/i', $field);

            if ($is_post_loop) {
                $hints[$field] = ['type' => 'post-select'];
                continue;
            }

            $sub_keys = [];
            $nested_reps = [];
            if (preg_match_all('/@' . $iter_q . '\.item\.([a-zA-Z0-9_-]+)\b/', $body, $sm)) {
                $sub_keys = array_values(array_unique($sm[1]));
            }
            // Detect 2nd-level nested repeaters inside this loop body (e.g. `@i.item.child_tabs` -> `[loop.@card template.child_tabs]`)
            $inner_vars = [];
            if (preg_match_all('/\[aw2\.get\s+@' . $iter_q . '\.item\.([a-zA-Z0-9_-]+)\b[^\]]*\b(?:o\.)?set=[\'"]?([^\'"\s\/\]]+)[\'"]?/i', $body, $ivm, PREG_SET_ORDER)) {
                foreach ($ivm as $iv) {
                    $inner_vars[$iv[2]] = $iv[1];
                }
            }
            if (preg_match_all('/\[loop\.@([a-zA-Z0-9_-]+)\s+([^\s\]]+)\](.*?)\[\/loop\.@\1\]/is', $body, $nlm, PREG_SET_ORDER)) {
                foreach ($nlm as $nl) {
                    $n_iter = preg_quote($nl[1], '/');
                    $n_src = trim($nl[2], "'\"{}");
                    $n_body = $nl[3];
                    $n_field = $inner_vars[$n_src] ?? null;
                    if (!$n_field && preg_match('/^template\.([a-zA-Z0-9_-]+)$/', $n_src, $nsm) && in_array($nsm[1], $sub_keys, true)) {
                        $n_field = $nsm[1];
                    }
                    if ($n_field && preg_match_all('/@' . $n_iter . '\.item\.([a-zA-Z0-9_-]+)\b/', $n_body, $nskm)) {
                        $nested_reps[$n_field] = array_values(array_unique(array_merge($nested_reps[$n_field] ?? [], $nskm[1])));
                    }
                }
            }
            if (!empty($sub_keys)) {
                $prev = $hints[$field] ?? ['type' => 'row_repeater', 'sub_keys' => [], 'nested_repeaters' => []];
                $hints[$field] = [
                    'type'             => 'row_repeater',
                    'sub_keys'         => array_values(array_unique(array_merge($prev['sub_keys'] ?? [], $sub_keys))),
                    'nested_repeaters' => array_merge($prev['nested_repeaters'] ?? [], $nested_reps),
                ];
            }
        }

        return $hints;
    }

    /**
     * Audit a generated or saved DGB SFC (`aw_gb_blocks`) for common migration pitfalls.
     *
     * @return string[] List of human-readable warning messages (empty if clean)
     */
    public static function audit_dgb_sfc(string $sfc): array
    {
        return array_map(
            static fn(array $issue): string => $issue['message'],
            self::audit_dgb_sfc_detailed($sfc)
        );
    }

    /**
     * Automatically fix detected migration issues inside a DGB SFC's `[templates.add render]` section
     * without altering `[templates.add register]`, `[templates.add controls]`, or `[templates.add styles]`.
     *
     * @return array{fixed_sfc:string, changed:bool, applied_fixes:string[], remaining_issues:array}
     */
    public static function fix_dgb_sfc(string $sfc, string $slug = ''): array
    {
        $issues_before = self::audit_dgb_sfc_detailed($sfc, $slug);
        if (empty($issues_before)) {
            return [
                'fixed_sfc'        => $sfc,
                'changed'          => false,
                'applied_fixes'    => [],
                'remaining_issues' => [],
            ];
        }

        if (!preg_match('/(\[templates\.add\s+[\'"]?render[\'"]?\s*\])(.*?)(\[\/templates\.add\])/is', $sfc, $rm)) {
            return [
                'fixed_sfc'        => $sfc,
                'changed'          => false,
                'applied_fixes'    => [],
                'remaining_issues' => $issues_before,
            ];
        }

        $render = trim($rm[2]);
        $extracted = self::extract_acf_like_fields_from_sfc($sfc);
        $field_map = $extracted['field_map'];
        $acf_fields = $extracted['acf_fields'];

        if ($slug !== '') {
            $pro_fields = self::fetch_acf_pro_fields_for_block('acf/' . $slug);
            foreach ($pro_fields as $fn => $fm) {
                if (isset($acf_fields[$fn])) {
                    if (!empty($fm['return_format'])) {
                        $acf_fields[$fn]['return_format'] = $fm['return_format'];
                    }
                    if (!empty($fm['sub_fields']) && !empty($acf_fields[$fn]['sub_fields'])) {
                        foreach ($fm['sub_fields'] as $sfn => $sfm) {
                            if (isset($acf_fields[$fn]['sub_fields'][$sfn]) && !empty($sfm['return_format'])) {
                                $acf_fields[$fn]['sub_fields'][$sfn]['return_format'] = $sfm['return_format'];
                            }
                        }
                    }
                } else {
                    $acf_fields[$fn] = $fm;
                }
            }
        }

        $applied = [];

        // Preserve outer `[template.get wp.wrapper_attributes /]` tag if present so we don't double-wrap,
        // and strip one level of wrapper indentation so repeated `fix_dgb_sfc()` runs are strictly idempotent.
        $outer_open = '';
        $outer_close = '';
        $inner = $render;
        if (preg_match('/^\s*(<([a-z0-9]+)\b[^>]*\[template\.get\s+wp\.wrapper_attributes\s*\/?\][^>]*>)\r?\n(.*?)\r?\n[ \t]*(<\/\2>)\s*$/is', $render, $owm)) {
            $outer_open = $owm[1];
            $outer_close = $owm[4];
            $inner = (string) preg_replace('/^  /m', '', $owm[3]);
        } elseif (preg_match('/^\s*(<([a-z0-9]+)\b[^>]*\[template\.get\s+wp\.wrapper_attributes\s*\/?\][^>]*>)\s*(.*?)\s*(<\/\2>)\s*$/is', $render, $owm)) {
            $outer_open = $owm[1];
            $outer_close = $owm[4];
            $inner = (string) preg_replace('/^  /m', '', $owm[3]);
        }

        // Inline any delegated CPT-backed service calls (e.g. [v3uiblocks.*], [aw_elements.*], etc.)
        // that use block-level [php.get_field] / [php.the_field]
        $tmp_fields = [];
        $inlined_services = [];
        $inner = self::inline_delegated_acf_services($inner, $tmp_fields, 0, [], $inlined_services);
        foreach ($inlined_services as $isvc) {
            $applied[] = "Inlined `{$isvc}`";
        }

        // Fix broken `.{` inside [css.style]
        if (preg_match('/\[css\.style\b[^\]]*\].*?(?:^|[\s;\}])\.\{/is', $inner)) {
            $has_uc = (bool) preg_match('/\b(?:o\.)?set\s*=\s*[\'"]template\.unique_class[\'"]/i', $inner);
            $replacement_sel = $has_uc ? '.[template.unique_class /]{' : '.awx-legacy-scope{';
            $inner = (string) preg_replace_callback(
                '/(\[css\.style\b[^\]]*\])(.*?)(\[\/css\.style\])/is',
                static function ($cm) use ($replacement_sel) {
                    $css_body = preg_replace('/(^|[\s;\}])\.\{/m', '$1' . $replacement_sel, $cm[2]);
                    return $cm[1] . $css_body . $cm[3];
                },
                $inner
            );
            if ($has_uc && strpos($inner, '[template.unique_class') !== false) {
                $inner = (string) preg_replace('/(\bclass=[\'"])\s+([^\'"]+[\'"])/i', '$1[template.unique_class /] $2', $inner);
            }
            $applied[] = $has_uc ? 'Restored `.[template.unique_class /]{` inside `[css.style]`' : 'Replaced `.{` inside `[css.style]` with `.awx-legacy-scope{`';
        }

        // Fix duplicate `[aw2.get aw2.get ...]`
        if (stripos($inner, '[aw2.get aw2.get') !== false) {
            $inner = (string) preg_replace('/\[aw2\.get\s+aw2\.get\s+/i', '[aw2.get ', $inner);
            $applied[] = 'Collapsed duplicate `[aw2.get aw2.get ...]`';
        }

        // Run standard legacy render rewriter on the inner body
        $rewritten_full = self::rewrite_legacy_render_template($inner, $field_map, $acf_fields);
        if ($outer_open !== '' && $outer_close !== '') {
            if (preg_match('/^\s*<div\s+\[template\.get\s+wp\.wrapper_attributes\s*\/?\]>\s*(.*?)\s*<\/div>\s*$/is', $rewritten_full, $im)) {
                $new_render = $outer_open . "\n" . $im[1] . "\n" . $outer_close;
            } else {
                $new_render = $rewritten_full;
            }
        } else {
            $new_render = $rewritten_full;
        }

        $fixed_sfc = (string) preg_replace_callback(
            '/(\[templates\.add\s+[\'"]?render[\'"]?\s*\])(.*?)(\[\/templates\.add\])/is',
            static fn($m) => $m[1] . "\n" . $new_render . "\n" . $m[3],
            $sfc,
            1
        );

        $changed = ($fixed_sfc !== $sfc);
        $remaining = self::audit_dgb_sfc_detailed($fixed_sfc, $slug);
        if ($changed) {
            foreach ($issues_before as $ib) {
                $still_present = false;
                foreach ($remaining as $ri) {
                    if ($ri['code'] === $ib['code'] && $ri['message'] === $ib['message']) {
                        $still_present = true;
                        break;
                    }
                }
                if (!$still_present) {
                    $applied[] = 'Fixed: ' . $ib['message'];
                }
            }
        }

        return [
            'fixed_sfc'        => $fixed_sfc,
            'changed'          => $changed,
            'applied_fixes'    => array_values(array_unique($applied)),
            'remaining_issues' => $remaining,
        ];
    }

    /**
     * Save a WordPress revision + `_awx_pre_fix_sfc_backup` snapshot and apply a fixed SFC
     * to an `aw_gb_blocks` post, then recompile its DGB assets.
     *
     * @return array{ok:bool, post_id:int, slug:string, has_backup:bool, remaining_issues:array, message:string}
     */
    public static function apply_dgb_sfc_fix(int $post_id, ?string $custom_sfc = null): array
    {
        $post = function_exists('get_post') ? get_post($post_id) : null;
        if (!$post || ($post->post_type ?? '') !== 'aw_gb_blocks') {
            return ['ok' => false, 'post_id' => $post_id, 'slug' => '', 'has_backup' => false, 'remaining_issues' => [], 'message' => "DGB block Post #{$post_id} not found."];
        }

        $slug = (string) ($post->post_name ?? '');
        $current_sfc = (string) ($post->post_content ?? '');
        if ($custom_sfc !== null && trim($custom_sfc) !== '') {
            $new_sfc = $custom_sfc;
        } else {
            $res_fix = self::fix_dgb_sfc($current_sfc, $slug);
            $new_sfc = $res_fix['fixed_sfc'];
        }

        if ($new_sfc === $current_sfc) {
            return [
                'ok'               => true,
                'post_id'          => $post_id,
                'slug'             => $slug,
                'has_backup'       => get_post_meta($post_id, '_awx_pre_fix_sfc_backup', true) !== '',
                'remaining_issues' => self::audit_dgb_sfc_detailed($current_sfc, $slug),
                'message'          => "No changes needed for `dgb/{$slug}` (Post #{$post_id}).",
            ];
        }

        // Save WordPress post revision + dedicated pre-fix backup meta
        if (function_exists('wp_save_post_revision')) {
            wp_save_post_revision($post_id);
        }
        update_post_meta($post_id, '_awx_pre_fix_sfc_backup', wp_slash($current_sfc));

        $slashed = function_exists('wp_slash') ? wp_slash($new_sfc) : $new_sfc;
        $upd = wp_update_post([
            'ID'           => $post_id,
            'post_content' => $slashed,
        ], true);

        if (is_wp_error($upd)) {
            return ['ok' => false, 'post_id' => $post_id, 'slug' => $slug, 'has_backup' => true, 'remaining_issues' => [], 'message' => $upd->get_error_message()];
        }

        unset(self::$dgb_controls_cache[$slug]);
        if (function_exists('\DynamicGutenbergBlocks\dgb')) {
            $dgb = \DynamicGutenbergBlocks\dgb();
            $dgb->invalidate_registry();
            $dgb->recompile_single_block_assets($slug);
        }

        $remaining = self::audit_dgb_sfc_detailed($new_sfc, $slug);
        return [
            'ok'               => true,
            'post_id'          => $post_id,
            'slug'             => $slug,
            'has_backup'       => true,
            'remaining_issues' => $remaining,
            'message'          => "Applied fix to `dgb/{$slug}` (Post #{$post_id}; revision & backup saved).",
        ];
    }

    /**
     * Restore an `aw_gb_blocks` post from its `_awx_pre_fix_sfc_backup` snapshot.
     *
     * @return array{ok:bool, post_id:int, slug:string, message:string}
     */
    public static function restore_dgb_sfc_backup(int $post_id): array
    {
        $post = function_exists('get_post') ? get_post($post_id) : null;
        if (!$post || ($post->post_type ?? '') !== 'aw_gb_blocks') {
            return ['ok' => false, 'post_id' => $post_id, 'slug' => '', 'message' => "DGB block Post #{$post_id} not found."];
        }
        $slug = (string) ($post->post_name ?? '');
        $backup = get_post_meta($post_id, '_awx_pre_fix_sfc_backup', true);
        if ($backup === '') {
            return ['ok' => false, 'post_id' => $post_id, 'slug' => $slug, 'message' => "No pre-fix SFC backup found for `dgb/{$slug}` (Post #{$post_id})."];
        }

        $slashed = function_exists('wp_slash') ? wp_slash((string) $backup) : (string) $backup;
        $upd = wp_update_post([
            'ID'           => $post_id,
            'post_content' => $slashed,
        ], true);
        if (is_wp_error($upd)) {
            return ['ok' => false, 'post_id' => $post_id, 'slug' => $slug, 'message' => $upd->get_error_message()];
        }

        delete_post_meta($post_id, '_awx_pre_fix_sfc_backup');
        unset(self::$dgb_controls_cache[$slug]);
        if (function_exists('\DynamicGutenbergBlocks\dgb')) {
            $dgb = \DynamicGutenbergBlocks\dgb();
            $dgb->invalidate_registry();
            $dgb->recompile_single_block_assets($slug);
        }

        return [
            'ok'      => true,
            'post_id' => $post_id,
            'slug'    => $slug,
            'message' => "Restored `dgb/{$slug}` (Post #{$post_id}) from pre-fix backup.",
        ];
    }

    /**
     * Audit all published `aw_gb_blocks` SFC posts and return issues, suggestions, and optional fix previews.
     *
     * @return array<int, array>
     */
    public static function audit_saved_dgb_blocks(bool $include_fix_preview = false): array
    {
        if (!function_exists('get_posts')) {
            return [];
        }
        $posts = get_posts([
            'post_type'      => 'aw_gb_blocks',
            'post_status'    => 'publish',
            'posts_per_page' => -1,
            'no_found_rows'  => true,
        ]);
        if (!is_array($posts)) {
            return [];
        }
        $results = [];
        foreach ($posts as $p) {
            $post_id = (int) ($p->ID ?? 0);
            $slug = (string) ($p->post_name ?? '');
            $sfc  = (string) ($p->post_content ?? '');
            $detailed = self::audit_dgb_sfc_detailed($sfc, $slug);
            $entry = [
                'post_id'  => $post_id,
                'slug'     => $slug,
                'title'    => (string) ($p->post_title ?? $slug),
                'warnings' => array_map(static fn(array $i): string => $i['message'], $detailed),
                'issues'   => $detailed,
                'has_backup' => function_exists('get_post_meta') && get_post_meta($post_id, '_awx_pre_fix_sfc_backup', true) !== '',
                'edit_url'   => function_exists('get_edit_post_link') ? (string) get_edit_post_link($post_id, 'raw') : '',
            ];
            if ($include_fix_preview) {
                $fix = self::fix_dgb_sfc($sfc, $slug);
                $entry['current_sfc']   = $sfc;
                $entry['proposed_sfc']  = $fix['fixed_sfc'];
                $entry['can_auto_fix']  = $fix['changed'];
                $entry['applied_fixes'] = $fix['applied_fixes'];
            }
            $results[] = $entry;
        }
        return $results;
    }
}
