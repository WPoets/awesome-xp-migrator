<?php
require_once dirname(__DIR__) . '/bootstrap.php';

function wp_get_attachment_url($post_id) {
    $urls = [
        401 => 'https://example.com/wp-content/uploads/icon-phone.svg',
        402 => 'https://example.com/wp-content/uploads/office-pune.svg',
        501 => 'https://example.com/wp-content/uploads/banner.webp',
    ];
    return $urls[(int) $post_id] ?? false;
}
function get_post_meta($post_id, $key = '', $single = false) {
    if ($key === '_wp_attachment_image_alt') {
        $alts = [401 => 'Phone', 402 => 'Pune Office', 501 => 'Banner'];
        return $alts[(int) $post_id] ?? '';
    }
    return '';
}

require_once ABSPATH . 'includes/class-migration-blocks.php';
use aw2\migration\Migration_Blocks;

// 1. Digit-suffixed repeaters (`block_1`, `block_2`) must not truncate at the first `_<digits>_`
$contactData = [
    'block_1' => '2',
    '_block_1' => 'field_block_1',
    'block_1_0_icon' => '401',
    '_block_1_0_icon' => 'field_b1_icon',
    'block_1_0_label' => 'Phone',
    '_block_1_0_label' => 'field_b1_label',
    'block_1_1_icon' => '401',
    'block_1_1_label' => 'Email',
    'block_2' => '1',
    'block_2_0_city_icon' => '402',
    'block_2_0_city' => 'Pune',
];
$parsedContact = Migration_Blocks::extract_clean_acf_fields($contactData);
awx_assert_same([], $parsedContact['scalar_keys'], 'No block_1_0_* or block_2_0_* keys may leak into scalar_keys');
awx_assert(isset($parsedContact['repeaters']['block_1']) && isset($parsedContact['repeaters']['block_2']), 'block_1 and block_2 repeaters must both be detected');
awx_assert(!isset($parsedContact['field_keys']['block_1_0_icon']), 'Companion _block_1_0_icon must not leak into top-level field_keys');
awx_assert_same('Email', $parsedContact['values']['block_1'][1]['label'] ?? '', 'block_1 row 1 label must parse');
awx_assert_same('Pune', $parsedContact['values']['block_2'][0]['city'] ?? '', 'block_2 row 0 city must parse');

$contactAttrs = Migration_Blocks::convert_acf_attrs_to_dgb(
    $contactData,
    ['block_1' => 'content.block_1', 'block_2' => 'content.block_2'],
    [],
    [
        'dgb_fields' => [
            [
                'type' => 'row_repeater',
                'name' => 'block_1',
                'attr_name' => 'content.block_1',
                'repeater_fields' => [
                    ['type' => 'image', 'name' => 'icon'],
                    ['type' => 'text', 'name' => 'label'],
                ],
            ],
            [
                'type' => 'row_repeater',
                'name' => 'block_2',
                'attr_name' => 'content.block_2',
                'repeater_fields' => [
                    ['type' => 'image', 'name' => 'city_icon'],
                    ['type' => 'text', 'name' => 'city'],
                ],
            ],
        ],
    ]
);
awx_assert_same(2, count($contactAttrs['content.block_1']), 'block_1 must keep both rows');
awx_assert_same('https://example.com/wp-content/uploads/icon-phone.svg', $contactAttrs['content.block_1'][0]['icon']['url'] ?? '', 'block_1 icon must hydrate');
awx_assert_same('Pune', $contactAttrs['content.block_2'][0]['city'] ?? '', 'block_2 office row must be preserved');

// Coexisting `block` and `block_1` repeaters must resolve cleanly without collision
$coexist = Migration_Blocks::extract_clean_acf_fields([
    'block' => '1',
    'block_0_title' => 'Base',
    'block_1' => '1',
    'block_1_0_icon' => '401',
]);
awx_assert_same('Base', $coexist['values']['block'][0]['title'] ?? '', 'Coexisting base repeater `block` must parse');
awx_assert_same('401', $coexist['values']['block_1'][0]['icon'] ?? '', 'Coexisting digit-suffixed `block_1` must parse');

// 2. `true_false` / `toggle` ACF fields coerce "1"/"0"/"" to strict booleans (top-level and inside repeaters)
$toggleAttrs = Migration_Blocks::convert_acf_attrs_to_dgb(
    [
        'set_h1' => '1',
        'show_cta' => '0',
        'empty_flag' => '',
        'items' => '2',
        'items_0_featured' => '1',
        'items_1_featured' => '0',
    ],
    [
        'set_h1' => 'content.set_h1',
        'show_cta' => 'content.show_cta',
        'empty_flag' => 'content.empty_flag',
        'items' => 'content.items',
    ],
    [],
    [
        'dgb_fields' => [
            ['type' => 'toggle', 'name' => 'set_h1', 'attr_name' => 'content.set_h1'],
            ['type' => 'toggle', 'name' => 'show_cta', 'attr_name' => 'content.show_cta'],
            ['type' => 'toggle', 'name' => 'empty_flag', 'attr_name' => 'content.empty_flag'],
            [
                'type' => 'row_repeater',
                'name' => 'items',
                'attr_name' => 'content.items',
                'repeater_fields' => [['type' => 'toggle', 'name' => 'featured']],
            ],
        ],
    ]
);
awx_assert($toggleAttrs['content.set_h1'] === true, 'set_h1="1" must coerce to strict bool true');
awx_assert($toggleAttrs['content.show_cta'] === false, 'show_cta="0" must coerce to strict bool false');
awx_assert($toggleAttrs['content.empty_flag'] === false, 'empty_flag="" must coerce to strict bool false');
awx_assert($toggleAttrs['content.items'][0]['featured'] === true, 'Repeater toggle "1" must coerce to true');
awx_assert($toggleAttrs['content.items'][1]['featured'] === false, 'Repeater toggle "0" must coerce to false');

// 3. Self-referential `template.data.*` inside `[arr.create set="template.data"]` + bare `attachment_id="{...}"`
$ctaSfc = <<<'SFC'
[templates.add controls]
  [arr.create o.set='template.controls']
    [sections new]
      [fields new]
        {"type":"text","name":"title","attr_name":"content.title"}
      [/fields]
      [fields new]
        {"type":"textarea","name":"subtitle","attr_name":"content.subtitle"}
      [/fields]
      [fields new]
        {"type":"image","name":"image","attr_name":"content.image"}
      [/fields]
    [/sections]
  [/arr.create]
[/templates.add]
[templates.add render]
<div [template.get wp.wrapper_attributes /]>
  [arr.create set="template.data"]
    [title][template.get content.title /][/title]
    [subtitle][template.data.subtitle the_content="true" /][/subtitle]
    [image][aw2.get attachment_url attachment_id="{template.data.image}" size="full" /][/image]
  [/arr.create]
  [v3uiblocks.homepage_blocks.new_homepage_cta data="{template.data}" /]
</div>
[/templates.add]
SFC;
$ctaIssues = Migration_Blocks::audit_dgb_sfc_detailed($ctaSfc, 'new-homepage-cta');
$ctaCodes = array_column($ctaIssues, 'code');
awx_assert(in_array('self_ref_template_data', $ctaCodes, true), 'Auditor must flag self_ref_template_data');
$ctaFix = Migration_Blocks::fix_dgb_sfc($ctaSfc, 'new-homepage-cta');
awx_assert($ctaFix['changed'] === true, 'fix_dgb_sfc must fix self-referential CTA block');
awx_assert_contains('[subtitle][template.get content.subtitle the_content="true" /][/subtitle]', $ctaFix['fixed_sfc'], 'Attributes like the_content="true" must be preserved when rewriting template.data.*');
awx_assert_contains('attachment_id="{template.content.image.id}"', $ctaFix['fixed_sfc'], 'attachment_id must rewrite to template.content.image.id');
awx_assert_same([], $ctaFix['remaining_issues'], 'Fixed CTA block must have 0 remaining issues');
awx_assert(Migration_Blocks::fix_dgb_sfc($ctaFix['fixed_sfc'], 'new-homepage-cta')['changed'] === false, 'CTA fix must be idempotent');

// 4. Banner block: bare `attachment_id="{template.content.banner_image}"` + unquoted `src=[...]`
$bannerSfc = <<<'SFC'
[templates.add controls]
  [arr.create o.set='template.controls']
    [sections new]
      [fields new]
        {"type":"image","name":"banner_image","attr_name":"content.banner_image"}
      [/fields]
    [/sections]
  [/arr.create]
[/templates.add]
[templates.add render]
<div [template.get wp.wrapper_attributes /]>
  <img src=[aw2.get attachment_url attachment_id="{template.content.banner_image}" size="full"/] width="100" alt="Banner" />
</div>
[/templates.add]
SFC;
$bannerCodes = array_column(Migration_Blocks::audit_dgb_sfc_detailed($bannerSfc, 'drupal-banner-block'), 'code');
awx_assert(in_array('bare_media_attachment_id', $bannerCodes, true), 'Auditor must flag bare attachment_id');
awx_assert(in_array('unquoted_img_src', $bannerCodes, true), 'Auditor must flag unquoted <img src=[...]>');
$bannerFix = Migration_Blocks::fix_dgb_sfc($bannerSfc, 'drupal-banner-block');
awx_assert_contains('<img src="[aw2.get attachment_url attachment_id="{template.content.banner_image.id}" size="full"/]" width="100"', $bannerFix['fixed_sfc'], 'Banner fix must append .id and quote src');
awx_assert_same([], $bannerFix['remaining_issues'], 'Fixed banner must have 0 remaining issues');

// Scalar `image_id` control (default: 0) must NOT trigger bare_media_attachment_id
$coreHeroSfc = <<<'SFC'
[templates.add controls]
  [arr.create o.set='template.controls']
    [sections new]
      [fields new]
        {"type":"image","name":"image_id","attr_name":"content.image_id","default":0}
      [/fields]
    [/sections]
  [/arr.create]
[/templates.add]
[templates.add render]
<div [template.get wp.wrapper_attributes /]>
  <img src="[aw2.get attachment_url attachment_id="{template.content.image_id}" size="large" /]" alt="" />
</div>
[/templates.add]
SFC;
awx_assert_same([], Migration_Blocks::audit_dgb_sfc_detailed($coreHeroSfc, 'wpoets-hero'), 'Scalar image_id (default: 0) must not trigger false positive');

// 5. Double-`.url` prevention & repair on locally built arrays (`drupal-whychhose`, `drupal-timeline-block`)
$whyChooseSfc = <<<'SFC'
[templates.add controls]
  [arr.create o.set='template.controls']
    [sections new]
      [fields new]
        {"type":"row_repeater","name":"tab","attr_name":"content.tab","repeater_fields":[{"type":"image","name":"icon"}]}
      [/fields]
    [/sections]
  [/arr.create]
[/templates.add]
[templates.add render]
<div [template.get wp.wrapper_attributes /]>
  [template.get content.tab o.set="template.tab" /]
  [loop.@item template.tab]
    [arr.create set="template.data.tab.new"]
      [icon][aw2.get attachment_url attachment_id='{@item.item.icon.id}' size='full'/][/icon]
    [/arr.create]
  [/loop.@item]
  [loop.@item template.data.tab]
    <img src="[aw2.get @item.item.icon.url/]" width="60" height="60" />
  [/loop.@item]
</div>
[/templates.add]
SFC;
$whyCodes = array_column(Migration_Blocks::audit_dgb_sfc_detailed($whyChooseSfc, 'drupal-whychhose'), 'code');
awx_assert(in_array('double_deref_local_array', $whyCodes, true), 'Auditor must flag double .url on flattened local array key');
$whyFix = Migration_Blocks::fix_dgb_sfc($whyChooseSfc, 'drupal-whychhose');
awx_assert_contains('<img src="[aw2.get @item.item.icon/]"', $whyFix['fixed_sfc'], 'fix_dgb_sfc must strip bogus .url on local string array');
awx_assert_same([], $whyFix['remaining_issues'], 'Fixed why-choose block must have 0 remaining issues (no false bare_media_src)');
awx_assert(Migration_Blocks::fix_dgb_sfc($whyFix['fixed_sfc'], 'drupal-whychhose')['changed'] === false, 'why-choose fix must be idempotent');

// Fresh generation must also preserve nested repeater `.url` while keeping local array icon as string
$freshWhy = Migration_Blocks::generate_dgb_sfc(
    'drupal-whychhose',
    'Drupal Why Choose',
    ['tab' => 'content.tab'],
    ['tab' => ['icon']],
    [],
    "[template.get data.tab o.set=\"template.tab\" /]\n[loop.@item template.tab]\n  [arr.create set=\"template.data.tab.new\"]\n    [icon][aw2.get attachment_url attachment_id='{@item.item.icon}' size='full'/][/icon]\n  [/arr.create]\n[/loop.@item]\n[loop.@item template.data.tab]\n  <img src=\"[aw2.get @item.item.icon /]\" />\n[/loop.@item]",
    [],
    ['tab' => ['name' => 'tab', 'type' => 'repeater', 'sub_fields' => ['icon' => ['name' => 'icon', 'type' => 'image', 'return_format' => 'url']]]]
);
awx_assert_contains("attachment_id='{@item.item.icon.id}'", $freshWhy, 'Fresh generation must pass icon.id into attachment_url');
awx_assert_contains('<img src="[aw2.get @item.item.icon /]"', $freshWhy, 'Fresh generation must not append .url to flattened local array icon');

// 6. Locally-built `template.data.blogs` / `template.content.slides` must NOT be rewritten as post-select loops
$latestWorkLegacy = <<<'TPL'
[arr.create set="template.data"]
  [section_title][template.data.section_title /][/section_title]
[/arr.create]
[template.get data.select_posts o.set="template.select_posts" /]
[loop.@c template.select_posts]
  [aw2.set main="template.data.blogs.{@c.counter}.ID"][aw2.get @c.item.ID /][/aw2.set]
  [aw2.set main="template.data.blogs.{@c.counter}.post_title"][aw2.get @c.item.post_title /][/aw2.set]
  [aw2.set main="template.data.blogs.{@c.counter}.featured_image_url"][php.get_the_post_thumbnail_url p1="{@c.item.ID}" p2="full" /][/aw2.set]
[/loop.@c]
[loop.@items template.data.blogs]
  <img src="[aw2.get @items.item.featured_image_url /]" />
  <h3>[aw2.get @items.item.post_title /]</h3>
  <span>[aw2.get @items.item.ID /]</span>
[/loop.@items]
TPL;
$latestWorkSfc = Migration_Blocks::generate_dgb_sfc(
    'latest-work-faq-listing',
    'Latest Work',
    ['section_title' => 'content.section_title', 'select_posts' => 'content.select_posts'],
    [],
    [],
    $latestWorkLegacy,
    [],
    ['section_title' => ['name' => 'section_title', 'type' => 'text'], 'select_posts' => ['name' => 'select_posts', 'type' => 'post_object', 'multiple' => true]]
);
awx_assert_contains('[aw2.get @items.item.post_title /]', $latestWorkSfc, 'Reader loop on locally-built template.data.blogs must keep .post_title');
awx_assert_contains('[aw2.get @items.item.ID /]', $latestWorkSfc, 'Reader loop on locally-built template.data.blogs must keep .ID');
awx_assert_contains('[aw2.get @items.item.featured_image_url /]', $latestWorkSfc, 'Reader loop on locally-built template.data.blogs must keep .featured_image_url');
awx_assert_same([], Migration_Blocks::audit_dgb_sfc_detailed($latestWorkSfc, 'latest-work-faq-listing'), 'Fresh latest-work SFC must have 0 audit issues');

// 7. Auditor flags: direct_output_php_call, debug_dump_call, fallback_render_template, local_array_key_mismatch,
//    thumbnail_url_passed_as_id, and duplicate_arr_create_key
$manualIssuesSfc = <<<'SFC'
[templates.add render]
<div [template.get wp.wrapper_attributes /]>
  [arr.create set="template.data"]
    [content][template.get content.content /][/content]
    [content][template.get content.content /][/content]
  [/arr.create]
  [php.generate_faq_schema_by_ids p1="{template.args}" p2="{template.arr}" /]
  [template.slide.posts.dump/]
  <div class="awx-field-title">[template.get content.title /]</div>
  [aw2.set main="template.data.blogs.{@c.counter}.post_title"][aw2.get @c.item.title /][/aw2.set]
  [loop.@items template.data.blogs]
    <h3>[aw2.get @items.item.title /]</h3>
  [/loop.@items]
  [php.get_the_post_thumbnail_url p1="{@s.item.id}" p2="full" o.set="do.@featured_image_url" /]
  [php.wp_get_attachment_image_url p1="{do.@featured_image_url}" p2="full" set="template.url" /]
</div>
[/templates.add]
SFC;
$manualCodes = array_column(Migration_Blocks::audit_dgb_sfc_detailed($manualIssuesSfc, 'combo-audit'), 'code');
foreach (['duplicate_arr_create_key', 'direct_output_php_call', 'debug_dump_call', 'fallback_render_template', 'local_array_key_mismatch', 'thumbnail_url_passed_as_id', 'verbose_aw2_set_wrapper'] as $expectedCode) {
    awx_assert(in_array($expectedCode, $manualCodes, true), "Auditor must detect {$expectedCode}");
}

// 8. Verbose `[aw2.set main="X"][aw2.get Y /][/aw2.set]` simplifies to `[aw2.get Y o.set="X" /]`
//    and all local-array tracking/audit checks recognize `o.set="template.(data|content).<arr>..."`.
$verboseSetSfc = <<<'SFC'
[templates.add render]
<div [template.get wp.wrapper_attributes /]>
  [arr.create set="template.data"][/arr.create]
  [template.get content.block_1 o.set="template.block_1" /]
  [loop.@item template.block_1]
    [aw2.set main="template.data.block_1.{@item.counter}.icon"][aw2.get @item.item.icon.id /]        [/aw2.set]
    [aw2.set main="template.data.block_1.{@item.counter}.label"][aw2.get @item.item.label /]        [/aw2.set]
  [/loop.@item]
  [loop.@b template.data.block_1]
    <img src="[aw2.get @b.item.icon /]" />
    <span>[aw2.get @b.item.label /]</span>
  [/loop.@b]
</div>
[/templates.add]
SFC;
$vIssues = Migration_Blocks::audit_dgb_sfc_detailed($verboseSetSfc, 'contact-information');
awx_assert_same(['verbose_aw2_set_wrapper'], array_column($vIssues, 'code'), 'Auditor must flag verbose_aw2_set_wrapper');
$vFix = Migration_Blocks::fix_dgb_sfc($verboseSetSfc, 'contact-information');
awx_assert_contains('[aw2.get @item.item.icon.id o.set="template.data.block_1.{@item.counter}.icon" /]', $vFix['fixed_sfc'], 'icon wrapper must simplify to aw2.get o.set');
awx_assert_contains('[aw2.get @item.item.label o.set="template.data.block_1.{@item.counter}.label" /]', $vFix['fixed_sfc'], 'label wrapper must simplify to aw2.get o.set');
awx_assert_not_contains('[aw2.set main=', $vFix['fixed_sfc'], 'No verbose aw2.set wrapper should remain');
awx_assert_same([], $vFix['remaining_issues'], 'Simplified SFC must have 0 remaining issues');
awx_assert(Migration_Blocks::fix_dgb_sfc($vFix['fixed_sfc'], 'contact-information')['changed'] === false, 'Simplified SFC fix must be idempotent');

// `o.set` local-array tracking in auditor: catch key mismatch & double-deref written with o.set
$osetAuditSfc = <<<'SFC'
[templates.add render]
<div [template.get wp.wrapper_attributes /]>
  [aw2.get @c.item.title o.set="template.data.blogs.{@c.counter}.post_title" /]
  [aw2.get @c.item.icon.url o.set="template.data.blogs.{@c.counter}.icon" /]
  [loop.@items template.data.blogs]
    <h3>[aw2.get @items.item.title /]</h3>
    <img src="[aw2.get @items.item.icon.url /]" />
  [/loop.@items]
</div>
[/templates.add]
SFC;
$osetCodes = array_column(Migration_Blocks::audit_dgb_sfc_detailed($osetAuditSfc, 'oset-audit'), 'code');
awx_assert(in_array('local_array_key_mismatch', $osetCodes, true), 'Auditor must detect local_array_key_mismatch when populated via o.set');
awx_assert(in_array('double_deref_local_array', $osetCodes, true), 'Auditor must detect double_deref_local_array when populated via o.set');

// 9. N1/N2 regressions: never downgrade existing richer controls or looped legacy template fields
//    to text/textarea/single post-select, use numeric default for number controls, and detect
//    control_type_mismatch in the auditor.
$existingControls = [
    'content.fields' => [
        'type' => 'row_repeater',
        'name' => 'fields',
        'label' => 'Fields',
        'attr_name' => 'content.fields',
        'repeater_fields' => [
            ['type' => 'text', 'name' => 'number', 'label' => 'Number', 'default' => ''],
            ['type' => 'text', 'name' => 'title', 'label' => 'Title', 'default' => ''],
            ['type' => 'textarea', 'name' => 'contents', 'label' => 'Contents', 'default' => ''],
        ],
    ],
    'content.select_post' => [
        'type' => 'post-select',
        'name' => 'select_post',
        'label' => 'Select Post',
        'attr_name' => 'content.select_post',
        'post_type' => 'faq',
        'multiple' => true,
        'default' => [],
    ],
    'content.per_view_portfolios' => [
        'type' => 'number',
        'name' => 'per_view_portfolios',
        'label' => 'Per View Portfolios',
        'attr_name' => 'content.per_view_portfolios',
        'default' => 9,
    ],
];
$preservedSfc = Migration_Blocks::generate_dgb_sfc(
    'n1-preserve',
    'N1 Preserve',
    [
        'fields' => 'content.fields',
        'select_post' => 'content.select_post',
        'per_view_portfolios' => 'content.per_view_portfolios',
    ],
    [],
    [],
    '',
    ['existing_controls' => $existingControls],
    []
);
preg_match_all('/\[fields\s+new\](.*?)\[\/fields\]/is', $preservedSfc, $pfm);
$preservedDefs = [];
foreach ($pfm[1] as $raw) {
    $d = json_decode(trim($raw), true);
    $preservedDefs[$d['name']] = $d;
}
awx_assert_same('row_repeater', $preservedDefs['fields']['type'] ?? '', 'Must preserve existing row_repeater control when ACF metadata is absent');
awx_assert_same(3, count($preservedDefs['fields']['repeater_fields'] ?? []), 'Must preserve existing repeater_fields verbatim');
awx_assert_same('post-select', $preservedDefs['select_post']['type'] ?? '', 'Must preserve existing post-select control');
awx_assert_same(true, $preservedDefs['select_post']['multiple'] ?? false, 'Must preserve multiple:true on existing post-select');
awx_assert_same('faq', $preservedDefs['select_post']['post_type'] ?? '', 'Must preserve custom post_type on existing post-select');
awx_assert_same('number', $preservedDefs['per_view_portfolios']['type'] ?? '', 'Must preserve existing number control');
awx_assert_same(9, $preservedDefs['per_view_portfolios']['default'] ?? null, 'Must preserve numeric default on existing number control');

// Fresh number control (without existing default) must default to 0, never empty string ""
$freshNumSfc = Migration_Blocks::generate_dgb_sfc(
    'portfolio-card-test',
    'Portfolio Card',
    ['per_view_portfolios' => 'content.per_view_portfolios'],
    [],
    [],
    '',
    [],
    ['per_view_portfolios' => ['name' => 'per_view_portfolios', 'label' => 'Per View', 'type' => 'number']]
);
awx_assert_contains('"default": 0', $freshNumSfc, 'Fresh number control must default to numeric 0, not empty string');

// Even with NO ACF metadata and NO existing controls, infer repeaters (including nested child_tabs)
// and multi post-select from the legacy template's loops
$n1LegacyTpl = <<<'TPL'
[php.get_field p1="content_for_industry_timeline" set="template.content_for_industry_timeline" /]
[loop.@i template.content_for_industry_timeline]
  [aw2.get @i.item.number /]
  [aw2.get @i.item.title_timeline /]
  [aw2.get @i.item.contents_timeline /]
[/loop.@i]
[php.get_field p1="parent_tabs" set="template.parent_tabs" /]
[loop.@ptabs template.parent_tabs]
  [aw2.get @ptabs.item.tab_title /]
  [aw2.get @ptabs.item.child_tabs set="template.ctabs" /]
  [loop.@ctabs template.ctabs]
    [aw2.get @ctabs.item.tab_name /]
    [aw2.get @ctabs.item.tab_content /]
  [/loop.@ctabs]
[/loop.@ptabs]
[php.get_field p1="select_testimonial" set="template.select_testimonial" /]
[loop.@article template.select_testimonial]
  [aw2.get @article.item.post_title /]
[/loop.@article]
TPL;
$inferredSfc = Migration_Blocks::generate_dgb_sfc(
    'n1-inferred',
    'N1 Inferred',
    [
        'content_for_industry_timeline' => 'content.content_for_industry_timeline',
        'parent_tabs' => 'content.parent_tabs',
        'select_testimonial' => 'content.select_testimonial',
    ],
    [],
    [],
    $n1LegacyTpl,
    [],
    []
);
preg_match_all('/\[fields\s+new\](.*?)\[\/fields\]/is', $inferredSfc, $ifm);
$inferredDefs = [];
foreach ($ifm[1] as $raw) {
    $d = json_decode(trim($raw), true);
    $inferredDefs[$d['name']] = $d;
}
awx_assert_same('row_repeater', $inferredDefs['content_for_industry_timeline']['type'] ?? '', 'content_for_industry_timeline must infer row_repeater, never textarea');
awx_assert_same('row_repeater', $inferredDefs['parent_tabs']['type'] ?? '', 'parent_tabs must infer row_repeater, never text');
$parentSubByName = [];
foreach (($inferredDefs['parent_tabs']['repeater_fields'] ?? []) as $rf) {
    $parentSubByName[$rf['name']] = $rf;
}
awx_assert_same('row_repeater', $parentSubByName['child_tabs']['type'] ?? '', 'Nested child_tabs must infer row_repeater');
awx_assert_same('post-select', $inferredDefs['select_testimonial']['type'] ?? '', 'select_testimonial must infer post-select');
awx_assert_same(true, $inferredDefs['select_testimonial']['multiple'] ?? false, 'Looped select_testimonial must infer multiple:true');

// Auditor must catch control_type_mismatch on text/textarea/single-post-select loops and string number defaults
$mismatchSfc = <<<'SFC'
[templates.add controls]
  [arr.create o.set='template.controls']
    [sections new]
      [fields new]
{"type":"text","name":"fields","attr_name":"content.fields","default":""}
      [/fields]
      [fields new]
{"type":"textarea","name":"content_for_industry_timeline","attr_name":"content.content_for_industry_timeline","default":""}
      [/fields]
      [fields new]
{"type":"post-select","name":"select_post","attr_name":"content.select_post","post_type":"post","multiple":false,"default":""}
      [/fields]
      [fields new]
{"type":"number","name":"per_view_portfolios","attr_name":"content.per_view_portfolios","default":""}
      [/fields]
    [/sections]
  [/arr.create]
  [template.return template.controls /]
[/templates.add]
[templates.add render]
<div [template.get wp.wrapper_attributes /]>
  [template.get content.fields o.set="template.fields" /]
  [loop.@i template.fields]
    <span>[aw2.get @i.item.title /]</span>
  [/loop.@i]
  [template.get content.content_for_industry_timeline o.set="template.timeline" /]
  [loop.@t template.timeline]
    <span>[aw2.get @t.item.title_timeline /]</span>
  [/loop.@t]
  [template.get content.select_post o.set="template.select_post" /]
  [loop.@c template.select_post]
    <span>[aw2.get @c.item.title /]</span>
  [/loop.@c]
</div>
[/templates.add]
SFC;
$mmIssues = array_values(array_filter(
    Migration_Blocks::audit_dgb_sfc_detailed($mismatchSfc, 'mismatch-block'),
    static fn($iss) => ($iss['code'] ?? '') === 'control_type_mismatch'
));
awx_assert_same(4, count($mmIssues), 'Auditor must report all 4 control_type_mismatch errors (text loop, textarea loop, single post-select loop, string number default)');

// Valid controls (row_repeater, multi post-select, numeric number default) must produce 0 control_type_mismatch errors
$validControlsSfc = <<<'SFC'
[templates.add controls]
  [arr.create o.set='template.controls']
    [sections new]
      [fields new]
{"type":"row_repeater","name":"fields","attr_name":"content.fields","repeater_fields":[{"type":"text","name":"title"}]}
      [/fields]
      [fields new]
{"type":"post-select","name":"select_post","attr_name":"content.select_post","post_type":"faq","multiple":true,"default":[]}
      [/fields]
      [fields new]
{"type":"number","name":"per_view_portfolios","attr_name":"content.per_view_portfolios","default":9}
      [/fields]
    [/sections]
  [/arr.create]
  [template.return template.controls /]
[/templates.add]
[templates.add render]
<div [template.get wp.wrapper_attributes /]>
  [template.get content.fields o.set="template.fields" /]
  [loop.@i template.fields]
    <span>[aw2.get @i.item.title /]</span>
  [/loop.@i]
  [template.get content.select_post o.set="template.select_post" /]
  [loop.@c template.select_post]
    <span>[aw2.get @c.item.title /]</span>
  [/loop.@c]
</div>
[/templates.add]
SFC;
$validMm = array_filter(
    Migration_Blocks::audit_dgb_sfc_detailed($validControlsSfc, 'valid-block'),
    static fn($iss) => ($iss['code'] ?? '') === 'control_type_mismatch'
);
awx_assert_same([], array_values($validMm), 'Valid row_repeater, multi post-select, and numeric number controls must not trigger control_type_mismatch');

// 10. Issue #12 (`drupal-timeline-block`): repeater textarea rich-body subfields rendered in `<div>`
//     must receive `the_content="true"` during migration and Step 8 auto-fix, without touching `<p>`/`<span>`.
$timelineSfc = <<<'SFC'
[templates.add controls]
  [arr.create o.set='template.controls']
    [sections new]
      [fields new]
{"type":"row_repeater","name":"timeline_sections","attr_name":"content.timeline_sections","repeater_fields":[{"type":"text","name":"title"},{"type":"textarea","name":"content"}]}
      [/fields]
    [/sections]
  [/arr.create]
  [template.return template.controls /]
[/templates.add]
[templates.add render]
<div [template.get wp.wrapper_attributes /]>
  [template.get content.timeline_sections o.set="module.timeline_sections" /]
  [loop.@block module.timeline_sections]
    [arr.create set="template.content.items.new"]
      [title][aw2.get @block.item.title /][/title]
      [content][aw2.get @block.item.content /][/content]
    [/arr.create]
  [/loop.@block]
  [loop.@item template.content.items]
    <div class="content mar-b-5 font-size-big ">
      [aw2.get @item.item.content /]
    </div>
    <p class="plain">[aw2.get @item.item.title /]</p>
  [/loop.@item]
</div>
[/templates.add]
SFC;
$tlIssues = Migration_Blocks::audit_dgb_sfc_detailed($timelineSfc, 'drupal-timeline-block');
awx_assert_same(['wysiwyg_missing_the_content'], array_column($tlIssues, 'code'), 'Auditor must flag wysiwyg_missing_the_content on drupal-timeline-block');
$tlFix = Migration_Blocks::fix_dgb_sfc($timelineSfc, 'drupal-timeline-block');
awx_assert_contains('[aw2.get @item.item.content the_content="true" /]', $tlFix['fixed_sfc'], 'Auto-fix must add the_content="true" inside <div>');
awx_assert_contains('[content][aw2.get @block.item.content /][/content]', $tlFix['fixed_sfc'], 'Must NOT modify arr.create staging assignment');
awx_assert_contains('<p class="plain">[aw2.get @item.item.title /]</p>', $tlFix['fixed_sfc'], 'Must NOT touch <p> title tag');
awx_assert_same([], $tlFix['remaining_issues'], 'Fixed timeline SFC must have 0 remaining issues');
awx_assert(Migration_Blocks::fix_dgb_sfc($tlFix['fixed_sfc'], 'drupal-timeline-block')['changed'] === false, 'Timeline fix must be idempotent');

// 11. Issues #13 & #30: auto-strip uncommented `[path.dump/]` (leaving commented dumps untouched),
//     deduplicate identical `[arr.create]` keys, and mark `post_select_legacy_prop` non-auto-fixable
//     when looping a `row_repeater` (like `team-page-position-block`).
$dumpAndDupSfc = <<<'SFC'
[templates.add render]
<div [template.get wp.wrapper_attributes /]>
  [arr.create set="template.data"]
    [content][template.get content.content the_content="true" /][/content]
    [content][template.get content.content the_content="true" /][/content]
    [title][template.get content.title /][/title]
  [/arr.create]
  //**[module.category.post_name.dump/]**//
  [template.slide.posts.dump/]
  <div>ok</div>
</div>
[/templates.add]
SFC;
$ddIssues = Migration_Blocks::audit_dgb_sfc_detailed($dumpAndDupSfc, 'dump-dup');
$ddByCode = array_column($ddIssues, 'auto_fixable', 'code');
awx_assert_same(true, $ddByCode['debug_dump_call'] ?? null, 'debug_dump_call must be auto_fixable');
awx_assert_same(true, $ddByCode['duplicate_arr_create_key'] ?? null, 'Identical duplicate_arr_create_key must be auto_fixable');
$ddFix = Migration_Blocks::fix_dgb_sfc($dumpAndDupSfc, 'dump-dup');
awx_assert_not_contains('[template.slide.posts.dump/]', $ddFix['fixed_sfc'], 'Uncommented .dump/ must be stripped');
awx_assert_contains('//**[module.category.post_name.dump/]**//', $ddFix['fixed_sfc'], 'Commented .dump/ must be preserved');
awx_assert_same(1, substr_count($ddFix['fixed_sfc'], '[content][template.get content.content the_content="true" /][/content]'), 'Duplicate identical [content] entry must be collapsed to 1');
awx_assert_same([], $ddFix['remaining_issues'], 'Fixed dump/dup SFC must have 0 remaining issues');

$repLegacyPropSfc = <<<'SFC'
[templates.add controls]
  [arr.create o.set='template.controls']
    [sections new]
      [fields new]
{"type":"row_repeater","name":"card","attr_name":"content.card","repeater_fields":[{"type":"text","name":"title"}]}
      [/fields]
    [/sections]
  [/arr.create]
  [template.return template.controls /]
[/templates.add]
[templates.add render]
<div [template.get wp.wrapper_attributes /]>
  [template.get content.card o.set="template.card" /]
  [loop.@categories template.card]
    [aw2.get @categories.item.post_title o.set="template.data.blogs.{@categories.counter}.image_alt" /]
  [/loop.@categories]
</div>
[/templates.add]
SFC;
$rlIssues = Migration_Blocks::audit_dgb_sfc_detailed($repLegacyPropSfc, 'team-page-position-block');
awx_assert_same(['post_select_legacy_prop'], array_column($rlIssues, 'code'), 'Must still flag post_title on row_repeater');
awx_assert_same(false, $rlIssues[0]['auto_fixable'], 'row_repeater legacy post_title must not falsely claim auto_fixable');

