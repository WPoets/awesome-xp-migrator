<?php
/**
 * Awesome XP Migration — Token & Legacy CSS Generator
 *
 * Converts legacy site-skin config->settings (settings.json) into:
 * 1. Awesome Core `tokens` module SFC (HSL primitives, roles, fluid type, spacing).
 * 2. Legacy CSS wrapper mapping old site-skin utility classes to `--awx-*` tokens.
 *
 * @package AwesomeXP
 * @subpackage Migration
 */

namespace aw2\migration;

if (!defined('ABSPATH')) {
    exit;
}

class Migration_Tokens
{
    /**
     * Check whether the `awesome-css` app is registered in Awesome XP.
     *
     * @return array{registered:bool, post_id:int, collections:array}
     */
    public static function check_awesome_css_app(): array
    {
        $registered = false;
        $post_id = 0;
        $collections = [];

        if (class_exists('\aw2_library')) {
            $apps = &\aw2_library::get_array_ref('apps');
            if (is_array($apps) && isset($apps['awesome-css'])) {
                $registered = true;
                $post_id = (int) ($apps['awesome-css']['post_id'] ?? 0);
                $collections = array_keys($apps['awesome-css']['collection'] ?? []);
            }
        }

        if (!$registered && defined('AWESOME_APPS_POST_TYPE')) {
            $app_post = Migration_Blocks::find_post_by_slug_and_type('awesome-css', AWESOME_APPS_POST_TYPE);
            if ($app_post && $app_post->post_status === 'publish') {
                $registered = true;
                $post_id = (int) $app_post->ID;
            }
        }

        return [
            'registered' => $registered,
            'post_id' => $post_id,
            'collections' => $collections,
        ];
    }

    /**
     * Attempt to read legacy site-skin `config->settings` from registered apps or DB.
     *
     * @return array{found:bool, source:string, settings:array}
     */
    public static function detect_site_skin_settings(): array
    {
        // 1. Check registered apps for `site-skin`
        if (class_exists('\aw2_library')) {
            $apps = &\aw2_library::get_array_ref('apps');
            if (is_array($apps) && isset($apps['site-skin']['collection']['config']['post_type'])) {
                $pt = $apps['site-skin']['collection']['config']['post_type'];
                $post = Migration_Blocks::find_post_by_slug_and_type('settings', $pt);
                if ($post) {
                    $meta = get_post_meta($post->ID);
                    $settings = self::extract_settings_from_post_meta($meta, $post->post_content);
                    if (!empty($settings)) {
                        return [
                            'found' => true,
                            'source' => "site-skin app ({$pt} #{$post->ID})",
                            'settings' => $settings,
                        ];
                    }
                }
            }
        }

        // 2. Fallback: search for any `settings` post in site-skin* post types
        global $wpdb;
        if (isset($wpdb)) {
            $row = $wpdb->get_row(
                "SELECT ID, post_type, post_content FROM {$wpdb->posts}
                 WHERE post_name = 'settings' AND post_status = 'publish'
                 AND post_type LIKE '%skin%' LIMIT 1"
            );
            if ($row) {
                $meta = get_post_meta((int) $row->ID);
                $settings = self::extract_settings_from_post_meta($meta, $row->post_content);
                if (!empty($settings)) {
                    return [
                        'found' => true,
                        'source' => "{$row->post_type} #{$row->ID}",
                        'settings' => $settings,
                    ];
                }
            }
        }

        return [
            'found' => false,
            'source' => '',
            'settings' => [],
        ];
    }

    /**
     * Extract flat key-value settings from post meta or JSON post_content.
     */
    private static function extract_settings_from_post_meta(array $meta, string $content = ''): array
    {
        $settings = [];
        foreach ($meta as $key => $vals) {
            if (strpos($key, '_') === 0) {
                continue;
            }
            $val = is_array($vals) ? ($vals[0] ?? '') : $vals;
            if ($val !== '') {
                $settings[$key] = trim((string) $val);
            }
        }

        if (empty($settings) && trim($content) !== '') {
            $decoded = json_decode($content, true);
            if (is_array($decoded)) {
                foreach ($decoded as $k => $v) {
                    if (strpos((string) $k, '_') !== 0 && is_scalar($v)) {
                        $settings[$k] = trim((string) $v);
                    }
                }
            }
        }

        return $settings;
    }

    /**
     * Convert a hex color (#RGB or #RRGGBB) to [H (0-360), S (0-100), L (0-100)].
     *
     * @return array{0:int, 1:int, 2:int}
     */
    public static function hex_to_hsl(string $hex): array
    {
        $hex = ltrim(trim($hex), '#');
        if (strlen($hex) === 3) {
            $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
        }
        if (strlen($hex) !== 6 || !ctype_xdigit($hex)) {
            return [210, 75, 45];
        }

        $r = hexdec(substr($hex, 0, 2)) / 255;
        $g = hexdec(substr($hex, 2, 2)) / 255;
        $b = hexdec(substr($hex, 4, 2)) / 255;

        $max = max($r, $g, $b);
        $min = min($r, $g, $b);
        $l = ($max + $min) / 2;

        if ($max === $min) {
            $h = 0;
            $s = 0;
        } else {
            $d = $max - $min;
            $s = $l > 0.5 ? $d / (2 - $max - $min) : $d / ($max + $min);
            switch ($max) {
                case $r:
                    $h = (($g - $b) / $d) + ($g < $b ? 6 : 0);
                    break;
                case $g:
                    $h = (($b - $r) / $d) + 2;
                    break;
                default:
                    $h = (($r - $g) / $d) + 4;
                    break;
            }
            $h /= 6;
        }

        return [
            (int) round($h * 360),
            (int) round($s * 100),
            (int) round($l * 100),
        ];
    }

    /**
     * Generate a 50-950 HSL channel ramp from a single hex color.
     *
     * @return array<string, string> e.g. ['50' => '300 88% 97%', ...]
     */
    public static function generate_hsl_ramp(string $hex): array
    {
        [$h, $s, $l] = self::hex_to_hsl($hex);

        // Target lightness curve for 50..950
        $targets = [
            '50'  => 97,
            '100' => 92,
            '200' => 83,
            '300' => 73,
            '400' => 63,
            '500' => 52,
            '600' => 44,
            '700' => 35,
            '800' => 26,
            '900' => 18,
            '950' => 11,
        ];

        // Find closest stop to anchor the exact input color
        $anchor = '500';
        $min_diff = 999;
        foreach ($targets as $stop => $tl) {
            $diff = abs($l - $tl);
            if ($diff < $min_diff) {
                $min_diff = $diff;
                $anchor = (string) $stop;
            }
        }

        $ramp = [];
        foreach ($targets as $stop => $tl) {
            if ((string) $stop === $anchor) {
                $ramp[$stop] = "{$h} {$s}% {$l}%";
                continue;
            }
            // Slightly boost saturation at extremes for perceptual vibrancy
            $adj_s = $s;
            if ((int) $stop <= 100 && $s > 20) {
                $adj_s = min(100, (int) round($s * 0.92));
            } elseif ((int) $stop >= 800 && $s > 20) {
                $adj_s = min(100, (int) round($s * 0.95));
            }
            $ramp[$stop] = "{$h} {$adj_s}% {$tl}%";
        }

        return $ramp;
    }

    /**
     * Generate the neutral 0..950 ramp using site-skin gray-* keys.
     */
    public static function generate_neutral_ramp(array $settings): array
    {
        $base_hex = $settings['gray-darker'] ?? $settings['gray-dark'] ?? $settings['gray'] ?? '#193446';
        [$h, $s] = self::hex_to_hsl($base_hex);
        $s_low = min($s, 18);

        $ramp = [
            '0'   => '0 0% 100%',
            '50'  => "{$h} {$s_low}% 97%",
            '100' => "{$h} {$s_low}% 92%",
            '200' => "{$h} {$s_low}% 84%",
            '300' => "{$h} {$s_low}% 72%",
            '400' => "{$h} {$s_low}% 57%",
            '500' => "{$h} {$s_low}% 44%",
            '600' => "{$h} {$s_low}% 35%",
            '700' => "{$h} {$s_low}% 26%",
            '800' => "{$h} {$s_low}% 18%",
            '900' => "{$h} {$s_low}% 12%",
            '950' => "{$h} {$s_low}% 7%",
        ];

        $direct_map = [
            '0'   => 'brand-white',
            '50'  => 'gray-white',
            '100' => 'gray-lighter',
            '200' => 'gray-light',
            '400' => 'gray',
            '600' => 'gray-dark',
            '800' => 'gray-darker',
        ];

        foreach ($direct_map as $stop => $key) {
            if (!empty($settings[$key])) {
                [$gh, $gs, $gl] = self::hex_to_hsl($settings[$key]);
                $ramp[$stop] = "{$gh} {$gs}% {$gl}%";
            }
        }

        return $ramp;
    }

    /**
     * Convert px/em string to rem string (assuming 16px root).
     */
    public static function to_rem(string $val, string $fallback = '1rem'): string
    {
        $val = trim($val);
        if ($val === '') {
            return $fallback;
        }
        if (preg_match('/^([\d.]+)\s*px$/i', $val, $m)) {
            $rem = round(((float) $m[1]) / 16, 4);
            return $rem . 'rem';
        }
        if (preg_match('/^([\d.]+)\s*rem$/i', $val)) {
            return $val;
        }
        return $val;
    }

    /**
     * Build the complete structured token array from legacy site-skin settings.
     */
    public static function build_tokens_array(array $settings, array $overrides = []): array
    {
        $brand_a_hex = $settings['brand-primary'] ?? '#8A068A';
        $brand_b_hex = $settings['brand-secondary'] ?? '#296096';
        $brand_c_hex = $settings['brand-third'] ?? '#3BA80D';

        $primitives = [
            'brand-a' => $overrides['primitives']['brand-a'] ?? self::generate_hsl_ramp($brand_a_hex),
            'brand-b' => $overrides['primitives']['brand-b'] ?? self::generate_hsl_ramp($brand_b_hex),
            'brand-c' => $overrides['primitives']['brand-c'] ?? self::generate_hsl_ramp($brand_c_hex),
            'neutral' => $overrides['primitives']['neutral'] ?? self::generate_neutral_ramp($settings),
            'red'     => self::semantic_ramp($settings['brand-danger'] ?? '#e25f70', [
                '50' => '0 100% 97%', '100' => '0 90% 90%', '500' => '0 72% 50%', '600' => '0 75% 42%', '900' => '0 80% 18%',
            ]),
            'green'   => self::semantic_ramp($settings['brand-success'] ?? '#618c35', [
                '50' => '145 100% 97%', '100' => '145 80% 90%', '500' => '145 65% 40%', '600' => '145 70% 34%', '900' => '145 75% 16%',
            ]),
            'yellow'  => self::semantic_ramp($settings['brand-warning'] ?? '#e16f27', [
                '50' => '48 100% 97%', '100' => '48 95% 88%', '500' => '48 90% 48%', '600' => '44 90% 42%', '900' => '40 80% 18%',
            ]),
            'cyan'    => self::semantic_ramp($settings['brand-info'] ?? '#4bbcf4', [
                '50' => '195 100% 97%', '100' => '195 90% 90%', '500' => '195 70% 45%', '600' => '195 75% 38%', '900' => '195 80% 16%',
            ]),
        ];

        $body_font = $overrides['fontFamily']['body'] ?? ($settings['font-family-base'] ?? $settings['font-family'] ?? "'Inter', system-ui, -apple-system, sans-serif");
        $heading_font = $overrides['fontFamily']['heading'] ?? $body_font;
        $mono_font = $overrides['fontFamily']['mono'] ?? "'JetBrains Mono', 'Fira Code', ui-monospace, monospace";

        // Map legacy font-size-* (desktop + xs fluid min) to -2..8 scale
        $fs_map = [
            '-2' => ['name' => 'Fine Print', 'key' => 'font-size-smallest', 'def' => '0.75rem',   'min_def' => '0.75rem'],
            '-1' => ['name' => 'Caption',    'key' => 'font-size-smaller',  'def' => '0.875rem',  'min_def' => '0.8125rem'],
            '0'  => ['name' => 'Body',       'key' => 'font-size-base',     'def' => '1rem',      'min_def' => '0.875rem'],
            '1'  => ['name' => 'Lead',       'key' => 'font-size-big',      'def' => '1.25rem',   'min_def' => '1rem'],
            '2'  => ['name' => 'H6/H5',      'key' => 'font-size-large',    'def' => '1.563rem',  'min_def' => '1.25rem'],
            '3'  => ['name' => 'H4',         'key' => 'font-size-larger',   'def' => '1.953rem',  'min_def' => '1.375rem'],
            '4'  => ['name' => 'H3',         'key' => 'font-size-largest',  'def' => '2.441rem',  'min_def' => '1.75rem'],
            '5'  => ['name' => 'H2',         'key' => 'font-size-huge',     'def' => '3.052rem',  'min_def' => '2rem'],
            '6'  => ['name' => 'H1',         'key' => 'font-size-jumbo',    'def' => '3.815rem',  'min_def' => '2.25rem'],
            '7'  => ['name' => 'Display',    'key' => 'font-size-giant',    'def' => '4.5rem',    'min_def' => '2.75rem'],
            '8'  => ['name' => 'Display XL', 'key' => 'font-size-giant',    'def' => '5.5rem',    'min_def' => '3.25rem'],
        ];

        $font_sizes = [];
        foreach ($fs_map as $step => $cfg) {
            $max_val = !empty($settings[$cfg['key']]) ? self::to_rem($settings[$cfg['key']], $cfg['def']) : $cfg['def'];
            $xs_key = $cfg['key'] . '-xs';
            $min_val = !empty($settings[$xs_key]) ? self::to_rem($settings[$xs_key], $cfg['min_def']) : $max_val;
            $font_sizes[$step] = [
                'name'  => $cfg['name'],
                'value' => $max_val,
                'min'   => $min_val,
                'max'   => $max_val,
            ];
        }

        // Map gap-1..10 & pad-1..10 to spacing scale
        $space = [
            '0'  => ['value' => '0',         'name' => 'Zero'],
            'px' => ['value' => '0.0625rem', 'name' => 'Hairline'],
            '05' => ['value' => self::to_rem($settings['gap-1'] ?? '5px', '0.25rem'),  'name' => 'Step 1 (gap-1)'],
            '1'  => ['value' => self::to_rem($settings['gap-2'] ?? '10px', '0.5rem'),  'name' => 'Step 2 (gap-2)'],
            '15' => ['value' => self::to_rem($settings['pad-3'] ?? '12px', '0.75rem'), 'name' => 'Step 3 (pad-3)'],
            '2'  => ['value' => self::to_rem($settings['gap-3'] ?? '15px', '1rem'),    'name' => 'Step 4 (gap-3)'],
            '25' => ['value' => self::to_rem($settings['gap-4'] ?? '20px', '1.25rem'), 'name' => 'Step 5 (gap-4)'],
            '3'  => ['value' => self::to_rem($settings['gap-5'] ?? '25px', '1.5rem'),  'name' => 'Step 6 (gap-5)'],
            '4'  => ['value' => self::to_rem($settings['gap-6'] ?? '30px', '2rem'),    'name' => 'Step 7 (gap-6)'],
            '5'  => ['value' => self::to_rem($settings['gap-7'] ?? '40px', '2.5rem'),  'name' => 'Step 8 (gap-7)'],
            '6'  => ['value' => self::to_rem($settings['gap-8'] ?? '50px', '3rem'),    'name' => 'Step 9 (gap-8)'],
            '8'  => ['value' => self::to_rem($settings['gap-9'] ?? '60px', '4rem'),    'name' => 'Step 10 (gap-9)'],
            '10' => ['value' => self::to_rem($settings['gap-10'] ?? '70px', '5rem'),   'name' => 'Step 11 (gap-10)'],
            '12' => ['value' => '6rem',  'name' => '96px'],
            '16' => ['value' => '8rem',  'name' => '128px'],
            '20' => ['value' => '10rem', 'name' => '160px'],
        ];

        return [
            'primitives' => $primitives,
            'fontFamily' => [
                'heading' => $heading_font,
                'body'    => $body_font,
                'mono'    => $mono_font,
            ],
            'fontSize' => $font_sizes,
            'space'    => $space,
        ];
    }

    private static function semantic_ramp(string $hex, array $defaults): array
    {
        if (trim($hex) === '') {
            return $defaults;
        }
        [$h, $s, $l] = self::hex_to_hsl($hex);
        $defaults['500'] = "{$h} {$s}% {$l}%";
        $defaults['600'] = "{$h} {$s}% " . max(15, $l - 8) . "%";
        return $defaults;
    }

    /**
     * Render the `core.tokens` SFC matching Awesome XP's core/tokens schema.
     */
    public static function render_tokens_sfc(array $tokens): string
    {
        $lines = [];
        $lines[] = '[templates.add main]';
        $lines[] = '  [arr.create o.set="template.hardcoded_defaults"]';
        $lines[] = '';
        $lines[] = '    //*';
        $lines[] = '    |------------------------------------------------------------------';
        $lines[] = '    | COLORS (Migrated from site-skin)';
        $lines[] = '    |------------------------------------------------------------------';
        $lines[] = '    *//';
        $lines[] = '    [color]';
        $lines[] = '      [primitives]';

        foreach ($tokens['primitives'] as $palette => $stops) {
            $lines[] = "        [{$palette}]";
            foreach ($stops as $stop => $hsl) {
                $hsl_esc = esc_attr($hsl);
                $lines[] = "          [@key \"{$stop}\" _value=\"{$hsl_esc}\" /]";
            }
            $lines[] = "        [/{$palette}]";
        }
        $lines[] = '      [/primitives]';

        // Standard role tokens (light & dark) matching core.tokens.txt
        $lines[] = '      [roles]';
        $lines[] = '        [light]';
        $light_roles = [
            'primary'         => ['brand-a.600', 'Primary'],
            'primary-light'   => ['brand-a.100', 'Primary Light'],
            'primary-dark'    => ['brand-a.800', 'Primary Dark'],
            'on-primary'      => ['neutral.0', 'On Primary'],
            'secondary'       => ['brand-b.600', 'Secondary'],
            'secondary-light' => ['brand-b.100', 'Secondary Light'],
            'secondary-dark'  => ['brand-b.800', 'Secondary Dark'],
            'on-secondary'    => ['neutral.0', 'On Secondary'],
            'accent'          => ['brand-c.500', 'Accent'],
            'accent-light'    => ['brand-c.100', 'Accent Light'],
            'accent-dark'     => ['brand-c.700', 'Accent Dark'],
            'on-accent'       => ['neutral.950', 'On Accent'],
            'background'      => ['neutral.0', 'Background'],
            'surface'         => ['neutral.50', 'Surface'],
            'surface-raised'  => ['neutral.0', 'Surface Raised'],
            'on-background'   => ['neutral.900', 'On Background'],
            'on-surface'      => ['neutral.800', 'On Surface'],
            'text'            => ['neutral.900', 'Text'],
            'text-secondary'  => ['neutral.600', 'Text Secondary'],
            'text-muted'      => ['neutral.400', 'Text Muted'],
            'text-inverse'    => ['neutral.0', 'Text Inverse'],
            'border'          => ['neutral.200', 'Border'],
            'border-strong'   => ['neutral.300', 'Border Strong'],
            'divider'         => ['neutral.100', 'Divider'],
            'link'            => ['brand-a.600', 'Link'],
            'link-hover'      => ['brand-a.700', 'Link Hover'],
            'link-visited'    => ['brand-a.800', 'Link Visited'],
            'focus-ring'      => ['brand-a.400', 'Focus Ring'],
            'success'         => ['green.600', 'Success'],
            'success-light'   => ['green.50', 'Success Light'],
            'on-success'      => ['neutral.0', 'On Success'],
            'warning'         => ['yellow.600', 'Warning'],
            'warning-light'   => ['yellow.50', 'Warning Light'],
            'on-warning'      => ['neutral.950', 'On Warning'],
            'error'           => ['red.600', 'Error'],
            'error-light'     => ['red.50', 'Error Light'],
            'on-error'        => ['neutral.0', 'On Error'],
            'info'            => ['cyan.600', 'Info'],
            'info-light'      => ['cyan.50', 'Info Light'],
            'on-info'         => ['neutral.0', 'On Info'],
        ];
        foreach ($light_roles as $slug => [$ref, $name]) {
            $lines[] = "          [{$slug} ref=\"{$ref}\" name=\"{$name}\" /]";
        }
        $lines[] = '        [/light]';

        $lines[] = '        [dark]';
        $dark_roles = [
            'primary'         => 'brand-a.400',
            'primary-light'   => 'brand-a.900',
            'primary-dark'    => 'brand-a.200',
            'on-primary'      => 'neutral.950',
            'secondary'       => 'brand-b.400',
            'secondary-light' => 'brand-b.900',
            'secondary-dark'  => 'brand-b.200',
            'on-secondary'    => 'neutral.950',
            'accent'          => 'brand-c.400',
            'accent-light'    => 'brand-c.900',
            'accent-dark'     => 'brand-c.200',
            'on-accent'       => 'neutral.950',
            'background'      => 'neutral.950',
            'surface'         => 'neutral.900',
            'surface-raised'  => 'neutral.800',
            'on-background'   => 'neutral.100',
            'on-surface'      => 'neutral.200',
            'text'            => 'neutral.100',
            'text-secondary'  => 'neutral.300',
            'text-muted'      => 'neutral.500',
            'text-inverse'    => 'neutral.950',
            'border'          => 'neutral.700',
            'border-strong'   => 'neutral.600',
            'divider'         => 'neutral.800',
            'link'            => 'brand-a.400',
            'link-hover'      => 'brand-a.300',
            'link-visited'    => 'brand-a.200',
            'focus-ring'      => 'brand-a.500',
            'success-light'   => 'green.900',
            'warning-light'   => 'yellow.900',
            'error-light'     => 'red.900',
            'info-light'      => 'cyan.900',
        ];
        foreach ($dark_roles as $slug => $ref) {
            $lines[] = "          [{$slug} ref=\"{$ref}\" /]";
        }
        $lines[] = '        [/dark]';
        $lines[] = '      [/roles]';
        $lines[] = '    [/color]';
        $lines[] = '';
        $lines[] = '    [fontSize]';
        foreach ($tokens['fontSize'] as $step => $fs) {
            $lines[] = "      [@key \"{$step}\" value=\"{$fs['value']}\" name=\"{$fs['name']}\"]";
            $lines[] = "        [fluid min=\"{$fs['min']}\" max=\"{$fs['max']}\" /]";
            $lines[] = '      [/@key]';
        }
        $lines[] = '    [/fontSize]';
        $lines[] = '';
        $lines[] = '    [fontFamily]';
        foreach ($tokens['fontFamily'] as $slug => $val) {
            $val_esc = str_replace('"', "'", $val);
            $label = ucfirst($slug);
            $lines[] = "      [{$slug} value=\"{$val_esc}\" name=\"{$label}\" /]";
        }
        $lines[] = '    [/fontFamily]';
        $lines[] = '';
        $lines[] = '    [space]';
        foreach ($tokens['space'] as $step => $sp) {
            $lines[] = "      [@key \"{$step}\" value=\"{$sp['value']}\" name=\"{$sp['name']}\" /]";
        }
        $lines[] = '    [/space]';
        $lines[] = '';
        $lines[] = <<<'EOT'
    [shadow]
      [@key "1" _value="0 1px 2px 0 rgb(0 0 0 / 0.05)" /]
      [@key "2" _value="0 1px 3px 0 rgb(0 0 0 / 0.1), 0 1px 2px -1px rgb(0 0 0 / 0.1)" /]
      [@key "3" _value="0 4px 6px -1px rgb(0 0 0 / 0.1), 0 2px 4px -2px rgb(0 0 0 / 0.1)" /]
      [@key "4" _value="0 10px 15px -3px rgb(0 0 0 / 0.1), 0 4px 6px -4px rgb(0 0 0 / 0.1)" /]
      [@key "5" _value="0 20px 25px -5px rgb(0 0 0 / 0.1), 0 8px 10px -6px rgb(0 0 0 / 0.1)" /]
      [none _value="0 0 0 0 transparent" /]
      [inner _value="inset 0 2px 4px 0 rgb(0 0 0 / 0.05)" /]
    [/shadow]

    [radius]
      [none _value="0" /]
      [sm _value="4px" /]
      [md _value="12px" /]
      [lg _value="14px" /]
      [xl _value="16px" /]
      [@key "2xl" _value="24px" /]
      [full _value="9999px" /]
    [/radius]

    [duration]
      [fast _value="120ms" /]
      [normal _value="200ms" /]
      [slow _value="320ms" /]
    [/duration]

    [ease]
      [standard _value="cubic-bezier(0.4, 0, 0.2, 1)" /]
      [emphasized _value="cubic-bezier(0.2, 0, 0, 1)" /]
    [/ease]

    [leading]
      [none _value="1" /]
      [tight _value="1.2" /]
      [snug _value="1.35" /]
      [normal _value="1.5" /]
      [relaxed _value="1.65" /]
      [loose _value="1.8" /]
    [/leading]

    [tracking]
      [tighter _value="-0.04em" /]
      [tight _value="-0.02em" /]
      [normal _value="0em" /]
      [wide _value="0.025em" /]
      [wider _value="0.05em" /]
      [widest _value="0.1em" /]
    [/tracking]

    [fontWeight]
      [light _value="300" /]
      [regular _value="400" /]
      [medium _value="500" /]
      [semibold _value="600" /]
      [bold _value="700" /]
    [/fontWeight]

    [border]
      [thin _value="1px" /]
      [default _value="1.5px" /]
      [thick _value="2px" /]
    [/border]

    [z]
      [deep _value="-1" /]
      [raised _value="1" /]
      [dropdown _value="10" /]
      [sticky _value="20" /]
      [overlay _value="30" /]
      [modal _value="40" /]
      [toast _value="50" /]
    [/z]

    [width]
      [content _value="40.625" /]
      [wide _value="85.375" /]
      [max _value="90rem" /]
      [measure _value="65ch" /]
      [measure-wide _value="80ch" /]
      [measure-narrow _value="45ch" /]
    [/width]

    [spaceAliases]
      [block-padding _value="4" /]
      [block-gap _value="3" /]
      [section-padding _value="8" /]
      [section-gap _value="6" /]
      [stack _value="2" /]
      [inline _value="1" /]
    [/spaceAliases]

    [layout contentSize="40.625" wideSize="85.375" /]

  [/arr.create]

  [template.return template.hardcoded_defaults /]

[/templates.add]
EOT;

        return implode("\n", $lines);
    }

    /**
     * Save generated tokens SFC into `awesome_core` post type (`tokens` module).
     *
     * @return array{ok:bool, post_id:int, action:string, message:string}
     */
    public static function save_tokens_to_core(string $sfc_content): array
    {
        if (!defined('AWESOME_CORE_POST_TYPE')) {
            return ['ok' => false, 'post_id' => 0, 'action' => 'error', 'message' => 'AWESOME_CORE_POST_TYPE is not defined.'];
        }

        $existing = Migration_Blocks::find_post_by_slug_and_type('tokens', AWESOME_CORE_POST_TYPE);
        if ($existing && ($existing->post_type ?? '') === AWESOME_CORE_POST_TYPE) {
            $res = wp_update_post([
                'ID'           => $existing->ID,
                'post_content' => $sfc_content,
            ], true);
            $action = 'updated';
        } else {
            $res = wp_insert_post([
                'post_type'    => AWESOME_CORE_POST_TYPE,
                'post_name'    => 'tokens',
                'post_title'   => 'tokens',
                'post_status'  => 'publish',
                'post_content' => $sfc_content,
            ], true);
            $action = 'created';
        }

        if (is_wp_error($res)) {
            return ['ok' => false, 'post_id' => 0, 'action' => 'error', 'message' => $res->get_error_message()];
        }

        if (class_exists('\aw2_library') && method_exists('\aw2_library', 'clear_cache')) {
            \aw2_library::clear_cache();
        }

        return [
            'ok'      => true,
            'post_id' => (int) $res,
            'action'  => $action,
            'message' => "Awesome Core `tokens` module {$action} (Post #{$res}).",
        ];
    }

    /**
     * Generate a compatibility CSS wrapper mapping legacy site-skin utility classes
     * to `--awx-*` design tokens inside `@layer legacy`.
     */
    public static function generate_legacy_css_wrapper(array $settings = []): string
    {
        $css = [];
        $css[] = '/* Auto-generated Legacy site-skin Compatibility Wrapper for Awesome XP */';
        $css[] = '@layer legacy {';

        // Color utility classes
        $color_map = [
            'brand-primary'   => 'var(--awx-color-primary)',
            'brand-secondary' => 'var(--awx-color-secondary)',
            'brand-third'     => 'var(--awx-color-accent)',
            'brand-success'   => 'var(--awx-color-success)',
            'brand-info'      => 'var(--awx-color-info)',
            'brand-warning'   => 'var(--awx-color-warning)',
            'brand-danger'    => 'var(--awx-color-error)',
            'brand-black'     => '#000000',
            'brand-white'     => '#ffffff',
            'gray-darker'     => 'var(--awx-color-text)',
            'gray-dark'       => 'var(--awx-color-text-secondary)',
            'gray'            => 'var(--awx-color-text-muted)',
            'gray-light'      => 'var(--awx-color-border)',
            'gray-lighter'    => 'var(--awx-color-surface)',
            'gray-white'      => 'var(--awx-color-background)',
        ];

        // Include extra brand-fourth..thirteenth if present in settings
        for ($i = 4; $i <= 13; $i++) {
            $suffixes = [4 => 'fourth', 5 => 'fifth', 6 => 'sixth', 7 => 'seventh', 8 => 'eighth', 9 => 'nineth', 10 => 'tenth', 11 => 'eleventh', 12 => 'twelveth', 13 => 'thirteenth'];
            $key = 'brand-' . $suffixes[$i];
            if (!empty($settings[$key])) {
                $color_map[$key] = trim($settings[$key]);
            }
        }

        $css[] = '  /* Legacy Brand & Neutral Color Classes */';
        foreach ($color_map as $cls => $val) {
            $css[] = "  .{$cls} { color: {$val}; }";
            $css[] = "  .{$cls}-bg { background-color: {$val}; }";
        }

        // Typography size classes
        $css[] = '';
        $css[] = '  /* Legacy Font Size Classes */';
        $font_sizes = [
            'font-size-smallest' => 'var(--awx-font-size--2)',
            'font-size-smaller'  => 'var(--awx-font-size--1)',
            'font-size-small'    => 'var(--awx-font-size--1)',
            'font-size-base'     => 'var(--awx-font-size-0)',
            'font-size-big'      => 'var(--awx-font-size-1)',
            'font-size-large'    => 'var(--awx-font-size-2)',
            'font-size-larger'   => 'var(--awx-font-size-3)',
            'font-size-largest'  => 'var(--awx-font-size-4)',
            'font-size-huge'     => 'var(--awx-font-size-5)',
            'font-size-jumbo'    => 'var(--awx-font-size-6)',
            'font-size-giant'    => 'var(--awx-font-size-7)',
            'font-size-banner'   => 'var(--awx-font-size-7)',
        ];
        foreach ($font_sizes as $cls => $var) {
            $css[] = "  .{$cls} { font-size: {$var}; }";
        }

        // Font weights
        $css[] = '';
        $css[] = '  /* Legacy Font Weights */';
        $weights = [
            'font-light'     => 'var(--awx-font-weight-light, 300)',
            'font-regular'   => 'var(--awx-font-weight-regular, 400)',
            'font-medium'    => 'var(--awx-font-weight-medium, 500)',
            'font-semibold'  => 'var(--awx-font-weight-semibold, 600)',
            'font-bold'      => 'var(--awx-font-weight-bold, 700)',
            'font-extrabold' => '800',
            'font-ultrabold' => '900',
        ];
        foreach ($weights as $cls => $var) {
            $css[] = "  .{$cls} { font-weight: {$var}; }";
        }

        // Paragraph bottom margin
        $css[] = '  .p-none { margin-bottom: 0; }';
        $css[] = '  .p-small-gap { margin-bottom: 0.5em; }';
        $css[] = '  .p-medium-gap { margin-bottom: 0.75em; }';
        $css[] = '  .p-large-gap { margin-bottom: 1em; }';

        // Gaps (vertical spacer divs in site-skin) and Padding (1..10 -> --awx-space-*)
        $css[] = '';
        $css[] = '  /* Legacy Gap Spacer & Padding Classes */';
        $space_steps = [
            1 => '05', 2 => '1', 3 => '2', 4 => '25', 5 => '3',
            6 => '4',  7 => '5', 8 => '6', 9 => '8',  10 => '10',
        ];
        foreach ($space_steps as $idx => $step) {
            $var = "var(--awx-space-{$step})";
            $css[] = "  .gap-{$idx} { height: {$var}; }";
            $css[] = "  .pad-{$idx} { padding: {$var}; }";
            $css[] = "  .pad-y-{$idx} { padding-top: {$var}; padding-bottom: {$var}; }";
            $css[] = "  .pad-x-{$idx} { padding-left: {$var}; padding-right: {$var}; }";
        }

        // Border radius
        $css[] = '';
        $css[] = '  /* Legacy Border Radius Classes */';
        $css[] = '  .br-3 { border-radius: var(--awx-radius-sm, 3px); }';
        $css[] = '  .br-5 { border-radius: var(--awx-radius-sm, 5px); }';
        $css[] = '  .br-6 { border-radius: var(--awx-radius-md, 6px); }';
        $css[] = '  .br-10 { border-radius: var(--awx-radius-md, 10px); }';
        $css[] = '  .br-50 { border-radius: var(--awx-radius-full, 50%); }';

        $css[] = '}';
        $css[] = '';
        $css[] = '/* Prevent FSE contentSize (48rem) from squeezing migrated legacy .container / dgb blocks */';
        $css[] = '.is-layout-constrained > .wp-block-monomyth-ae-content-layout:has([class*="wp-block-dgb-"]),';
        $css[] = '.is-layout-constrained > .wp-block-monomyth-ae-content-layout:has(.container),';
        $css[] = '.is-layout-constrained > .wp-block-monomyth-ae-archive-layout:has([class*="wp-block-dgb-"]),';
        $css[] = '.is-layout-constrained > .wp-block-monomyth-ae-archive-layout:has(.container),';
        $css[] = '.is-layout-constrained > .wp-block-monomyth-ae-archive-layout:has(.content_image_block),';
        $css[] = '.is-layout-constrained > [class*="wp-block-dgb-"] {';
        $css[] = '  max-width: 100%;';
        $css[] = '  width: 100%;';
        $css[] = '}';
        $css[] = '';
        $css[] = '/* Ensure legacy font-size utility classes beat unlayered theme rules (e.g. .entry-content p) */';
        foreach ($font_sizes as $cls => $var) {
            $css[] = ".entry-content .{$cls}, .entry-content .{$cls} p { font-size: {$var}; }";
        }

        return implode("\n", $css);
    }

    /**
     * Save legacy CSS wrapper to wp_options (auto-enqueued) and optionally into `awesome-css` app.
     */
    public static function save_legacy_css(string $css): array
    {
        update_option('awx_migration_legacy_css', $css, false);

        $app_saved = false;
        $app_msg = 'Saved to wp_options (`awx_migration_legacy_css`) and auto-enqueued.';

        if (class_exists('\aw2_library')) {
            $apps = &\aw2_library::get_array_ref('apps');
            if (is_array($apps) && isset($apps['awesome-css']['collection'])) {
                $col = $apps['awesome-css']['collection'];
                $target_pt = $col['modules']['post_type'] ?? ($col['css']['post_type'] ?? '');
                if ($target_pt !== '') {
                    $sfc = "[templates.add main]\n<style>\n{$css}\n</style>\n[/templates.add]";
                    $existing = Migration_Blocks::find_post_by_slug_and_type('legacy-site-skin', $target_pt);
                    if ($existing && ($existing->post_type ?? '') === $target_pt) {
                        wp_update_post(['ID' => $existing->ID, 'post_content' => $sfc]);
                    } else {
                        wp_insert_post([
                            'post_type'    => $target_pt,
                            'post_name'    => 'legacy-site-skin',
                            'post_title'   => 'legacy-site-skin',
                            'post_status'  => 'publish',
                            'post_content' => $sfc,
                        ]);
                    }
                    $app_saved = true;
                    $app_msg .= " Also saved as `legacy-site-skin` module in `awesome-css` ({$target_pt}).";
                }
            }
        }

        return [
            'ok'        => true,
            'app_saved' => $app_saved,
            'message'   => $app_msg,
        ];
    }
}
