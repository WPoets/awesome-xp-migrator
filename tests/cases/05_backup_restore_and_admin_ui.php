<?php
require_once dirname(__DIR__) . '/bootstrap.php';

$GLOBALS['posts'] = [
    101 => (object) [
        'ID' => 101,
        'post_title' => 'FAQ Page',
        'post_content' => '<!-- wp:acf/faq-block {"name":"acf/faq-block","data":{"section_title":"FAQs","select_post":["1265884"]}} /-->',
    ],
    1265884 => (object) [
        'ID' => 1265884,
        'post_title' => 'Security FAQ',
        'post_content' => '',
    ],
];
$GLOBALS['meta'] = [];

function get_post($id) { return $GLOBALS['posts'][(int) $id] ?? null; }
function get_the_title($p) { return $p->post_title ?? ''; }
function get_permalink($p) { return 'https://example.com/' . ($p->ID ?? 0) . '/'; }
function get_post_meta($id, $key, $single = false) { return $GLOBALS['meta'][(int) $id][$key] ?? ''; }
function update_post_meta($id, $key, $val) { $GLOBALS['meta'][(int) $id][$key] = $val; return true; }
function delete_post_meta($id, $key) { unset($GLOBALS['meta'][(int) $id][$key]); return true; }
function wp_update_post($arr) {
    $GLOBALS['posts'][(int) $arr['ID']]->post_content = $arr['post_content'];
    return $arr['ID'];
}
function parse_blocks($content) {
    if (preg_match('/<!-- wp:([a-z0-9\/-]+)\s+(\{.*\})\s+\/-->/s', $content, $m)) {
        return [['blockName' => $m[1], 'attrs' => json_decode($m[2], true), 'innerBlocks' => [], 'innerHTML' => '', 'innerContent' => []]];
    }
    return [];
}
function serialize_blocks($blocks) {
    $out = '';
    foreach ($blocks as $b) {
        $out .= '<!-- wp:' . $b['blockName'] . ' ' . json_encode($b['attrs']) . ' /-->';
    }
    return $out;
}

require_once ABSPATH . 'includes/class-migration-blocks.php';
use aw2\migration\Migration_Blocks;

$mappings = [
    'acf/faq-block' => [
        'target' => 'dgb/faq-block',
        'field_map' => ['section_title' => 'content.section_title', 'select_post' => 'content.select_post'],
        'extra_attrs' => [],
    ],
];

// 1. Live migration saves _awx_pre_migration_content and replaces acf/ -> dgb/
$mig = Migration_Blocks::migrate_post_blocks(101, $mappings, false, false);
awx_assert($mig['ok'] === true && $mig['changed'] === 1, 'Initial migration should replace 1 block');
awx_assert_contains('wp:dgb/faq-block', $GLOBALS['posts'][101]->post_content, 'Post content should now contain dgb/faq-block');
awx_assert_contains('wp:acf/faq-block', $GLOBALS['meta'][101]['_awx_pre_migration_content'] ?? '', 'Backup meta must store original ACF content');

// 2. Dry-run and live re-migration from ACF backup work even after post_content has dgb/ blocks
$dryBackup = Migration_Blocks::migrate_post_blocks(101, $mappings, true, true);
awx_assert($dryBackup['ok'] === true && $dryBackup['changed'] === 1, 'Dry-run from backup should find 1 ACF block');
awx_assert_contains('"id":1265884', $dryBackup['new_content'], 'Re-parsed content must hydrate post-select');

$liveBackup = Migration_Blocks::migrate_post_blocks(101, $mappings, false, true);
awx_assert($liveBackup['ok'] === true && $liveBackup['changed'] === 1, 'Re-migrate from backup should update post');
awx_assert_contains('wp:acf/faq-block', $GLOBALS['meta'][101]['_awx_pre_migration_content'], 'Original ACF backup must remain intact after re-migration');

// 3. Rollback restores original ACF content and clears backup meta
$rb = Migration_Blocks::rollback_post(101);
awx_assert($rb['ok'] === true, 'Rollback should succeed');
awx_assert_contains('wp:acf/faq-block', $GLOBALS['posts'][101]->post_content, 'Post content must be restored to wp:acf/faq-block');
awx_assert_same('', get_post_meta(101, '_awx_pre_migration_content', true), 'Backup meta should be cleared after rollback');

// 4. Admin UI structural checks (Step 5 next button, Step 7 progress & backups card, Purge Cache button)
$adminSrc = file_get_contents(ABSPATH . 'includes/class-migration-admin.php');
awx_assert($adminSrc !== false, 'Must read class-migration-admin.php');
awx_assert_contains('awx-goto-step-6', $adminSrc, 'Step 5 must include Continue to Step 6 control');
awx_assert_contains('awx-step7-progress', $adminSrc, 'Step 7 must include progress spinner');
awx_assert_contains('awx-step7-backups-card', $adminSrc, 'Step 7 must include backups restore/re-migrate card');
awx_assert_contains('awx-mig-purge-cache', $adminSrc, 'Sidebar must include Purge Block & Global Cache button');
