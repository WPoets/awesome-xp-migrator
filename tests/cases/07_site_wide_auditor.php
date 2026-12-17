<?php
require_once dirname(__DIR__) . '/bootstrap.php';

$GLOBALS['dgb_posts'] = [
    501 => (object) [
        'ID'           => 501,
        'post_type'    => 'aw_gb_blocks',
        'post_status'  => 'publish',
        'post_name'    => 'broken-offerings',
        'post_title'   => 'Broken Offerings',
        'post_content' => <<<'SFC'
[templates.add controls]
  [arr.create o.set='template.controls']
    [sections new]
      [fields new]
        {"type":"image","name":"hero_image","attr_name":"content.hero_image"}
      [/fields]
      [fields new]
        {"type":"post-select","name":"client_logos","multiple":true,"attr_name":"content.client_logos"}
      [/fields]
      [fields new]
        {"type":"row_repeater","name":"parent_tabs","attr_name":"content.parent_tabs","repeater_fields":[{"type":"image","name":"tab_image"}]}
      [/fields]
    [/sections]
  [/arr.create]
[/templates.add]
[templates.add render]
<div [template.get wp.wrapper_attributes /]>
  [aw2.get token set="template.unique_class" /]
  [css.style]
    .{
      padding: 40px 0;
    }
  [/css.style]
  <section class=" my-section">
    [arr.create set="template.data"]
      [hero_image][template.get content.hero_image /][/hero_image]
    [/arr.create]
    [php.get_field p1="parent_tabs" set="template.parent_tabs" /]
    [template.get content.client_logos o.set="template.client_logos" /]
    [loop.@item template.client_logos]
      <img src="[aw2.get @item.item.featured_image_url size='full' /]" />
    [/loop.@item]
    [loop.@pt template.parent_tabs]
      [aw2.get aw2.get @pt.item.tab_image.id o.set="template.tid" /]
      [wp.image_resize image_url='{aw2.get @pt.item.tab_image}' width='600' height='630' crop='no' o.set='template.img'/]
    [/loop.@pt]
  </section>
</div>
[/templates.add]
SFC
    ],
    502 => (object) [
        'ID'           => 502,
        'post_type'    => 'aw_gb_blocks',
        'post_status'  => 'publish',
        'post_name'    => 'clean-card',
        'post_title'   => 'Clean Card',
        'post_content' => <<<'CLEAN'
[templates.add controls]
  [arr.create o.set='template.controls']
    [sections new]
      [fields new]
        {"type":"text","name":"title","attr_name":"content.title"}
      [/fields]
    [/sections]
  [/arr.create]
[/templates.add]
[templates.add render]
<div [template.get wp.wrapper_attributes /]>
  <h2>[template.get content.title /]</h2>
</div>
[/templates.add]
CLEAN
    ],
];
$GLOBALS['dgb_meta'] = [];
$GLOBALS['dgb_revisions'] = [];

function get_post($id) { return $GLOBALS['dgb_posts'][(int) $id] ?? null; }
function get_posts($args = []) { return array_values($GLOBALS['dgb_posts']); }
function get_post_meta($id, $key, $single = false) { return $GLOBALS['dgb_meta'][(int) $id][$key] ?? ''; }
function update_post_meta($id, $key, $val) { $GLOBALS['dgb_meta'][(int) $id][$key] = $val; return true; }
function delete_post_meta($id, $key) { unset($GLOBALS['dgb_meta'][(int) $id][$key]); return true; }
function wp_save_post_revision($id) {
    $GLOBALS['dgb_revisions'][(int) $id][] = $GLOBALS['dgb_posts'][(int) $id]->post_content ?? '';
    return count($GLOBALS['dgb_revisions'][(int) $id]);
}
function wp_update_post($arr, $wp_error = false) {
    $id = (int) $arr['ID'];
    $GLOBALS['dgb_posts'][$id]->post_content = $arr['post_content'];
    return $id;
}

class Mock_Wpdb_Delegated_Audit {
    public string $posts = 'wp_posts';
    public function esc_like($s) { return addslashes((string) $s); }
    public function prepare($sql, ...$args) { return ['sql' => $sql, 'args' => $args]; }
    public function get_row($prepared) {
        $slug = $prepared['args'][0] ?? '';
        $like = $prepared['args'][1] ?? '';
        if ($slug === 'cards' && stripos($like, 'aw_elements') !== false) {
            return (object) [
                'ID' => 801,
                'post_content' => "[templates.add cta_strip]\n<p>[php.the_field p1=\"cta_note\" /]</p>\n[/templates.add]",
            ];
        }
        if ($slug === 'shared' && stripos($like, 'v3uiblocks') !== false) {
            return (object) [
                'ID' => 802,
                'post_content' => "[templates.add wrapper]\n<div>[templates.get helper_rows /]</div>\n[/templates.add]\n[templates.add helper_rows]\n[php.have_rows p1=\"rows\"][php.get_sub_field p1=\"label\" /][/php.have_rows]\n[/templates.add]",
            ];
        }
        if ($slug === 'homepage_blocks' && stripos($like, 'v3uiblocks') !== false) {
            return (object) [
                'ID' => 803,
                'post_content' => "[templates.add new_homepage_banner]\n[php.wp_get_attachment_image_url p1=\"{template.data.image}\" p2=\"1280,400\" set=\"template.url\" /]\n<img src=\"[template.url /]\" />\n[/templates.add]",
            ];
        }
        return null;
    }
}
$GLOBALS['wpdb'] = new Mock_Wpdb_Delegated_Audit();

require_once ABSPATH . 'includes/class-migration-blocks.php';
use aw2\migration\Migration_Blocks;

// 1. Audit detects all issues with specific fix suggestions
$auditBefore = Migration_Blocks::audit_saved_dgb_blocks(true);
awx_assert_same(2, count($auditBefore), 'Audit must return both published DGB blocks');
$brokenEntry = $auditBefore[0];
awx_assert_same('broken-offerings', $brokenEntry['slug'], 'First audited block should be broken-offerings');
awx_assert(count($brokenEntry['issues']) >= 5, 'Must detect multiple issues on broken-offerings');
awx_assert($brokenEntry['can_auto_fix'] === true, 'broken-offerings must be auto-fixable');
awx_assert_same([], $auditBefore[1]['issues'], 'clean-card must report 0 issues');

foreach ($brokenEntry['issues'] as $issue) {
    awx_assert(!empty($issue['message']) && !empty($issue['suggestion']), 'Every issue must include message and suggestion');
}

// 2. Fix preview resolves all issues cleanly and is idempotent
$fix = Migration_Blocks::fix_dgb_sfc($GLOBALS['dgb_posts'][501]->post_content, 'broken-offerings');
awx_assert($fix['changed'] === true, 'fix_dgb_sfc must produce changes');
awx_assert_same([], $fix['remaining_issues'], 'Fixed SFC must have 0 remaining issues');
awx_assert_contains('.[template.unique_class /]{', $fix['fixed_sfc'], 'Broken .{ must restore .[template.unique_class /]{');
awx_assert_contains('class="[template.unique_class /] my-section"', $fix['fixed_sfc'], 'Stripped leading space class must restore [template.unique_class /]');
awx_assert_contains('[hero_image][template.get content.hero_image.url /][/hero_image]', $fix['fixed_sfc'], 'Media inside arr.create must unwrap .url');
awx_assert_contains('[template.get content.parent_tabs o.set="template.parent_tabs" /]', $fix['fixed_sfc'], 'php.get_field must rewrite to template.get content.parent_tabs');
awx_assert_contains('[php.get_the_post_thumbnail_url p1="{@item.item.id}" p2="full" /]', $fix['fixed_sfc'], 'featured_image_url in post-select loop must rewrite');
awx_assert_contains('[aw2.get @pt.item.tab_image.id o.set="template.tid" /]', $fix['fixed_sfc'], 'Duplicate aw2.get must collapse');
awx_assert_contains("image_url='{@pt.item.tab_image.url}'", $fix['fixed_sfc'], 'Single-brace {aw2.get ...} in image_url must normalize and unwrap .url');
awx_assert_same(1, substr_count($fix['fixed_sfc'], 'wp.wrapper_attributes'), 'Must not double-wrap wp.wrapper_attributes');

$fixAgain = Migration_Blocks::fix_dgb_sfc($fix['fixed_sfc'], 'broken-offerings');
awx_assert($fixAgain['changed'] === false, 'Applying fix_dgb_sfc a second time must be idempotent');

// 3. Apply fix saves WP revision + _awx_pre_fix_sfc_backup and clears issues
$originalSfc = $GLOBALS['dgb_posts'][501]->post_content;
$applyRes = Migration_Blocks::apply_dgb_sfc_fix(501, $fix['fixed_sfc']);
awx_assert($applyRes['ok'] === true && $applyRes['has_backup'] === true, 'apply_dgb_sfc_fix must succeed and mark backup');
awx_assert_same(1, count($GLOBALS['dgb_revisions'][501] ?? []), 'wp_save_post_revision must be called before updating block');
awx_assert_same($originalSfc, $GLOBALS['dgb_meta'][501]['_awx_pre_fix_sfc_backup'] ?? '', 'Pre-fix backup meta must hold exact original SFC');
awx_assert_same([], $applyRes['remaining_issues'], 'Applied block must have 0 remaining issues');

// 4. Restore backup reverts post_content and removes backup meta
$restoreRes = Migration_Blocks::restore_dgb_sfc_backup(501);
awx_assert($restoreRes['ok'] === true, 'restore_dgb_sfc_backup must succeed');
awx_assert_same($originalSfc, $GLOBALS['dgb_posts'][501]->post_content, 'Restored SFC must match original');
awx_assert_same('', get_post_meta(501, '_awx_pre_fix_sfc_backup', true), 'Backup meta must be cleared after restore');

// 5. Admin UI structural checks for Step 8
$adminSrc = file_get_contents(ABSPATH . 'includes/class-migration-admin.php');
awx_assert_contains('data-step="8"', $adminSrc, 'Admin UI must render Step 8 panel');
awx_assert_contains('awx-run-step8-audit', $adminSrc, 'Step 8 must include Run Site-Wide Block Audit button');
awx_assert_contains('awx-apply-all-fixes', $adminSrc, 'Step 8 must include Apply All Auto-Fixable Issues button');
awx_assert_contains('awx-step8-apply-btn', $adminSrc, 'Step 8 must include per-block Apply Fix button');
awx_assert_contains('awx-step8-restore-btn', $adminSrc, 'Step 8 must include Restore Backup button');
awx_assert_contains('awx-goto-step-8', $adminSrc, 'Step 7 must link forward to Step 8');

// 6. Delegated service scanning beyond v3uiblocks + php.get_field-like ACF functions (php.the_field, php.have_rows, php.get_sub_field)
$delegatedSfc = <<<'DEL'
[templates.add controls]
  [arr.create o.set='template.controls']
    [sections new]
      [fields new]
        {"type":"text","name":"cta_note","attr_name":"content.cta_note"}
      [/fields]
    [/sections]
  [/arr.create]
[/templates.add]
[templates.add render]
<div [template.get wp.wrapper_attributes /]>
  [aw_elements.cards.cta_strip /]
  [v3uiblocks.shared.wrapper /]
</div>
[/templates.add]
DEL;

$delegatedIssues = Migration_Blocks::audit_dgb_sfc_detailed($delegatedSfc);
$foundAwElem = false;
$foundHaveRows = false;
foreach ($delegatedIssues as $iss) {
    if (strpos($iss['message'], 'aw_elements.cards.cta_strip') !== false && strpos($iss['message'], 'php.the_field') !== false) {
        $foundAwElem = true;
        awx_assert($iss['auto_fixable'] === true, 'php.the_field in delegated aw_elements service must be auto_fixable');
    }
    if (strpos($iss['message'], 'v3uiblocks.shared.helper_rows') !== false && strpos($iss['message'], 'php.have_rows') !== false) {
        $foundHaveRows = true;
        awx_assert($iss['auto_fixable'] === false, 'php.have_rows / php.get_sub_field in helper_rows must be flagged for manual review');
    }
}
awx_assert($foundAwElem, 'Auditor must detect non-v3uiblocks service [aw_elements.cards.cta_strip] calling [php.the_field]');
awx_assert($foundHaveRows, 'Auditor must detect nested [templates.get helper_rows] calling [php.have_rows]/[php.get_sub_field]');

$fixedDelegated = Migration_Blocks::fix_dgb_sfc($delegatedSfc);
awx_assert_contains('[template.get content.cta_note /]', $fixedDelegated['fixed_sfc'], 'fix_dgb_sfc must inline aw_elements.cards.cta_strip and rewrite php.the_field');

// 7. Delegated media expectation mismatch: arr.create passes content.image.url while v3uiblocks expects attachment ID for wp_get_attachment_image_url
$bannerMismatchSfc = <<<'BAN'
[templates.add controls]
  [arr.create o.set='template.controls']
    [sections new]
      [fields new]
        {"type":"image","name":"image","attr_name":"content.image"}
      [/fields]
    [/sections]
  [/arr.create]
[/templates.add]
[templates.add render]
<div [template.get wp.wrapper_attributes /]>
  [arr.create set="template.data"]
    [image][template.get content.image.url /][/image]
  [/arr.create]
  [v3uiblocks.homepage_blocks.new_homepage_banner data="{template.data}" /]
</div>
[/templates.add]
BAN;

$mismatchIssues = Migration_Blocks::audit_dgb_sfc_detailed($bannerMismatchSfc);
awx_assert_same(1, count($mismatchIssues), 'Auditor must flag image .url passed to v3uiblocks wp_get_attachment_image_url');
awx_assert_same('delegated_media_format_mismatch', $mismatchIssues[0]['code'], 'Issue code must be delegated_media_format_mismatch');

$fixedBanner = Migration_Blocks::fix_dgb_sfc($bannerMismatchSfc);
awx_assert($fixedBanner['changed'] === true, 'fix_dgb_sfc must fix .url -> .id mismatch');
awx_assert_contains('[image][template.get content.image.id /][/image]', $fixedBanner['fixed_sfc'], 'fix_dgb_sfc must rewrite content.image.url to content.image.id');
awx_assert_same([], $fixedBanner['remaining_issues'], 'Fixed banner SFC must have 0 remaining issues');

// Also verify fresh generation from legacy template infers .id even if ACF return_format was url/unset
$genBanner = Migration_Blocks::generate_dgb_sfc(
    'new-homepage-banner',
    'New Homepage Banner',
    ['image' => 'content.image'],
    [],
    [],
    "[arr.create set=\"template.data\"]\n  [image][template.data.image /][/image]\n[/arr.create]\n[v3uiblocks.homepage_blocks.new_homepage_banner data=\"{template.data}\" /]",
    [],
    ['image' => ['name' => 'image', 'type' => 'image', 'return_format' => 'url']]
);
awx_assert_contains('[image][template.get content.image.id /][/image]', $genBanner, 'generate_dgb_sfc must infer .id when delegated service passes template.data.image to wp_get_attachment_image_url');


