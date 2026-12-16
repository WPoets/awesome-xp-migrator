<?php
require_once dirname(__DIR__) . '/bootstrap.php';
require_once ABSPATH . 'includes/class-migration-tokens.php';

use aw2\migration\Migration_Tokens;

$tokens = Migration_Tokens::build_tokens_array([
    'brand-primary'   => '#F15F25',
    'brand-secondary' => '#296096',
    'gap-7'           => '40px',
]);

awx_assert_same('2.5rem', $tokens['space']['5']['value'] ?? '', 'gap-7 (40px) should map to --awx-space-5 = 2.5rem');

$sfc = Migration_Tokens::render_tokens_sfc($tokens);
awx_assert_contains('[templates.add main]', $sfc, 'Tokens SFC must contain main template');

$css = Migration_Tokens::generate_legacy_css_wrapper([
    'brand-primary' => '#F15F25',
]);

awx_assert_contains('.gap-7 { height: var(--awx-space-5); }', $css, '.gap-7 must use height for spacer divs');
awx_assert_not_contains('.gap-7 { gap:', $css, '.gap-7 must not emit flexbox gap');
awx_assert_contains('.pad-y-8 { padding-top: var(--awx-space-6); padding-bottom: var(--awx-space-6); }', $css, '.pad-y-8 should map cleanly');
awx_assert_contains('.is-layout-constrained > .wp-block-monomyth-ae-content-layout:has([class*="wp-block-dgb-"])', $css, 'Should un-constrain ae-content-layout wrapping DGB blocks');
awx_assert_contains('.is-layout-constrained > [class*="wp-block-dgb-"]:has(.container)', $css, 'Should un-constrain direct DGB blocks wrapping .container');
awx_assert_contains('max-width: 100%;', $css, 'FSE width override must set max-width: 100%');
