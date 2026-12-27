<?php
require_once dirname(__DIR__) . '/bootstrap.php';
require_once ABSPATH . 'includes/class-migration-blocks.php';

use aw2\migration\Migration_Blocks;

// 1. casestudy-block-industry (no local arr.create set="template.data")
$caseStudyLegacy = <<<'TPL'
<div class="[template.unique_class /] [template.get data.section_classes /]">
[if.not_empty module.case_studies]
  [loop.@slide_items module.case_studies]
    [aw2.set main="template.data.slides.{@slide_items.counter}.featured_image_url"][php.get_post_thumbnail_id p1="{@slide_items.item.ID}" /][/aw2.set]
    [aw2.set main="template.data.slides.{@slide_items.counter}.url"][php.get_permalink p1="{@slide_items.item.ID}" /][/aw2.set]
    [aw2.set main="template.data.slides.{@slide_items.counter}.post_title"][aw2.get @slide_items.item.post_title /][/aw2.set]
    [aw2.set main="template.data.slides.{@slide_items.counter}.post_content"][aw2.get @slide_items.item.post_content /][/aw2.set]
    [aw2.set main="template.data.slides.{@slide_items.counter}.client_logo"][aw2.get @slide_items.item.meta.client_logo /][/aw2.set]
  [/loop.@slide_items]
  [v3uiblocks.case-study-block.casestudy_block data="{template.data}" /]
[if.else]
  [v3uiblocks.case-study-block.casestudy_block data="{template.data}" /]
[/if.else]
[/if.not_empty]
</div>
TPL;

$caseSfc = Migration_Blocks::generate_dgb_sfc(
    'casestudy-block-industry',
    'Casestudy Block Industry',
    ['select_industry' => 'content.select_industry', 'select_casestudies' => 'content.select_casestudies'],
    [],
    [],
    $caseStudyLegacy,
    [],
    [
        'select_industry' => ['name' => 'select_industry', 'label' => 'Select Industry', 'type' => 'taxonomy', 'taxonomy' => 'industry', 'multiple' => false],
        'select_casestudies' => ['name' => 'select_casestudies', 'label' => 'Select Case Studies', 'type' => 'post_object', 'post_type' => ['case_study'], 'multiple' => true],
    ]
);

awx_assert_not_contains('template.unique_class', $caseSfc, 'template.unique_class must be stripped');
awx_assert_not_contains('data.section_classes', $caseSfc, 'data.section_classes must be stripped');
awx_assert_not_contains('data="{template.data}"', $caseSfc, 'data={template.data} must rewrite to template.content');
awx_assert_contains('data="{template.content}"', $caseSfc, 'data={template.content} expected');
awx_assert_contains('p1="{@slide_items.item.id}"', $caseSfc, 'post-select loop must rewrite .ID -> .id');
awx_assert_contains('[aw2.get @slide_items.item.url o.set="template.content.slides.{@slide_items.counter}.url" /]', $caseSfc, 'php.get_permalink must rewrite to @iter.item.url with o.set');
awx_assert_contains('[aw2.get @slide_items.item.title o.set="template.content.slides.{@slide_items.counter}.post_title" /]', $caseSfc, '.post_title must rewrite to .title with o.set');
awx_assert_contains('[query.get_post post_id="{@slide_items.item.id}" o.set="do.@post" /]', $caseSfc, 'Must inject query.get_post');
awx_assert_contains('[query.get_post_meta post_id="{@slide_items.item.id}" key="client_logo" o.set="do.@client_logo" /]', $caseSfc, 'Must inject query.get_post_meta');
awx_assert_not_contains('--awx-space-block-padding', $caseSfc, 'Legacy-migrated SFC must omit 2rem block padding');

// 2. why-choose-us-block (has local [arr.create set="template.data"])
$whyLegacy = <<<'TPL'
[arr.create set="template.data"]
  [section_id][template.data.section_id /][/section_id]
  [select_column][template.data.select_column/][/select_column]
[/arr.create]
[php.get_field p1="fields" set="template.fields" /]
[loop.@i template.fields]
  [aw2.get @i.item.number set="module.temp.number" /]
  [aw2.set template.data.fields.new = '{module.temp}' /]
[/loop.@i]
[v3uiblocks.services.why_choose_us_block data="{template.data}" /]
TPL;

$whySfc = Migration_Blocks::generate_dgb_sfc(
    'why-choose-us-block',
    'Why Choose Us Block',
    ['section_id' => 'content.section_id', 'select_column' => 'content.select_column', 'fields' => 'content.fields'],
    ['fields' => ['number']],
    [],
    $whyLegacy
);
awx_assert_not_contains('[arr.create set="template.content"]', $whySfc, 'Must NEVER overwrite template.content');
awx_assert_contains('[arr.create set="template.data"]', $whySfc, 'Must preserve set="template.data"');
awx_assert_contains('[template.get content.select_column /]', $whySfc, 'Field tags without space before /] must rewrite');
awx_assert_contains('[template.get content.fields o.set="template.fields" /]', $whySfc, 'Repeater field fetch must rewrite');
awx_assert_contains('data="{template.data}"', $whySfc, 'Local template.data passed to v3uiblocks must stay template.data');

// 3. portfolio-block-industry (query.posts_builder loop must NOT rewrite WP_Post .ID/.post_title)
$portfolioLegacy = <<<'TPL'
[php.get_field p1="select_portfolio_industry" set="template.select_portfolio_industry" /]
[loop.@w template.select_portfolio_industry]
  [aw2.set template.work.new={@w.item.slug} /]
[/loop.@w]
[query.posts_builder part=run set="template.slide" /]
[loop.@items template.slide.posts]
  [query.get_post_terms post_id="{@items.item.ID}" taxonomy="work" set="template.terms" /]
  [php.get_post_thumbnail_id p1="{aw2.get @items.item.ID}" set="template.id" /]
  <h4>[aw2.get @items.item.post_title /]</h4>
  //**[if.empty @items.item.meta.case_study][/if.empty]**//
[/loop.@items]
TPL;

$portfolioSfc = Migration_Blocks::generate_dgb_sfc(
    'portfolio-block-industry',
    'Portfolio Block Industry',
    ['select_portfolio_industry' => 'content.select_portfolio_industry'],
    [],
    [],
    $portfolioLegacy,
    [],
    ['select_portfolio_industry' => ['name' => 'select_portfolio_industry', 'type' => 'taxonomy', 'taxonomy' => 'portfolio_industry', 'multiple' => true]]
);
awx_assert_contains('@items.item.ID', $portfolioSfc, 'WP_Post @items.item.ID must be preserved in query.posts_builder loop');
awx_assert_not_contains('@items.item.id', $portfolioSfc, 'WP_Post @items.item.ID must NOT become .id');
awx_assert_contains('@items.item.post_title', $portfolioSfc, 'WP_Post @items.item.post_title must be preserved');
awx_assert_not_contains('@items.item.title', $portfolioSfc, 'WP_Post @items.item.post_title must NOT become .title');
awx_assert_not_contains('do.@case_study', $portfolioSfc, 'Commented-out .meta.case_study must not inject query.get_post_meta');

// 4. Fallback block without legacy template keeps default 2rem padding
$brandNewSfc = Migration_Blocks::generate_dgb_sfc('brand-new', 'Brand New', ['title' => 'content.title']);
awx_assert_contains('padding: var(--awx-space-block-padding, 2rem);', $brandNewSfc, 'Fallback block without legacy template must retain default padding');

// 5. offering-block-with-tab: php.attachment_url_to_postid inside if.not_empty rewrites to aw2.get .id without nested [if.*]
$offeringLegacy = <<<'TPL'
[php.get_field p1="parent_tabs" set="template.parent_tabs" /]
[loop.@ptabs template.parent_tabs]
  [aw2.get @ptabs.item.child_tabs set="template.ctabs" /]
  [loop.@ctabs template.ctabs]
    [if.not_empty @ctabs.item.tab_image]
      <a href="[aw2.get @ctabs.item.link /]">
        [php.attachment_url_to_postid p1="{@ctabs.item.tab_image}" set="template.id" /]
        [php.wp_get_attachment_image_url p1="{template.id}" p2="medium" set="template.url" /]
        <img src="[template.url /]" alt="[aw2.get @ctabs.item.tab_name /]" />
      </a>
    [/if.not_empty]
  [/loop.@ctabs]
[/loop.@ptabs]
TPL;

$offeringSfc = Migration_Blocks::generate_dgb_sfc(
    'offering-block-with-tab-industry',
    'Offering Block With Tab Industry',
    ['parent_tabs' => 'content.parent_tabs'],
    [],
    [],
    $offeringLegacy
);
awx_assert_contains('[aw2.get @ctabs.item.tab_image.id o.set="template.id" /]', $offeringSfc, 'attachment_url_to_postid must rewrite to aw2.get <path>.id');
awx_assert_not_contains('php.attachment_url_to_postid', $offeringSfc, 'Raw php.attachment_url_to_postid must not remain after rewrite');
// Ensure no nested [if.not_empty] was introduced inside [if.not_empty @ctabs.item.tab_image]
awx_assert(
    substr_count($offeringSfc, '[if.not_empty') === 1 && substr_count($offeringSfc, '[/if.not_empty]') === 1,
    'Rewrite must not introduce nested [if.not_empty] tags'
);

// 6. image-content-block: v3uiblocks data builder unwraps .id / .url for media fields based on ACF return_format
$imgContentLegacy = <<<'TPL'
[arr.create set="template.data"]
  [section_id][template.data.section_id /][/section_id]
  [hero_bg][template.data.hero_bg /][/hero_bg]
[/arr.create]
[php.get_field p1="content_for_industry" set="template.content_for_industry" /]
[loop.@i template.content_for_industry]
  [aw2.get @i.item.image_for_instry_content set="module.temp.image_for_instry_content" /]
  [aw2.get @i.item.title set="module.temp.title" /]
  [aw2.set template.data.content_for_industry.new = '{module.temp}' /]
[/loop.@i]
[v3uiblocks.services.image_content_block data="{template.data}" /]
TPL;

$imgContentSfc = Migration_Blocks::generate_dgb_sfc(
    'image-content-block',
    'image_content_block',
    [
        'section_id'           => 'content.section_id',
        'hero_bg'              => 'content.hero_bg',
        'content_for_industry' => 'content.content_for_industry',
    ],
    [],
    [],
    $imgContentLegacy,
    [],
    [
        'section_id' => ['name' => 'section_id', 'type' => 'text'],
        'hero_bg'    => ['name' => 'hero_bg', 'type' => 'image', 'return_format' => 'url'],
        'content_for_industry' => [
            'name' => 'content_for_industry',
            'type' => 'repeater',
            'sub_fields' => [
                'image_for_instry_content' => ['name' => 'image_for_instry_content', 'type' => 'image', 'return_format' => 'id'],
                'title'                    => ['name' => 'title', 'type' => 'text'],
            ],
        ],
    ]
);
awx_assert_contains('[hero_bg][template.get content.hero_bg.url /][/hero_bg]', $imgContentSfc, 'Top-level image field with return_format=url must unwrap .url for v3uiblocks');
awx_assert_contains('[aw2.get @i.item.image_for_instry_content.id set="module.temp.image_for_instry_content" /]', $imgContentSfc, 'Repeater image field with return_format=id must unwrap .id for v3uiblocks');
awx_assert_contains('[aw2.get @i.item.title set="module.temp.title" /]', $imgContentSfc, 'Non-media repeater subfields must stay unchanged');
awx_assert_contains('[v3uiblocks.services.image_content_block data="{template.data}" /]', $imgContentSfc, 'Local template.data passed to v3uiblocks must remain intact');

// 7. v3uiblocks delegation: inline UI block when it calls ACF [php.get_field] for block fields
class Mock_Wpdb_V3UI {
    public string $posts = 'wp_posts';
    public function esc_like($s) { return addslashes((string) $s); }
    public function prepare($sql, ...$args) { return ['sql' => $sql, 'args' => $args]; }
    public function get_row($prepared) {
        $slug = $prepared['args'][0] ?? '';
        if ($slug === 'offerings_gt') {
            return (object) [
                'ID' => 101,
                'post_content' => <<<'GT'
[templates.add new_homepage_our_offerings]
[arr.create set="template.data"]
  [section_title][template.data.section_title /][/section_title]
  [button_label][template.data.button_label /][/button_label]
  [button_link][template.data.button_link /][/button_link]
[/arr.create]
[v3uiblocks.homepage_blocks.new_homepage_our_offerings data="{template.data}" /]
[/templates.add]
GT
            ];
        }
        if ($slug === 'homepage_blocks') {
            return (object) [
                'ID' => 102,
                'post_content' => <<<'UI'
[templates.add new_homepage_our_offerings]
[aw2.get token set="template.unique_class" /]
[css.style]
  .[template.unique_class /]{
    padding: 70px 0px;
  }
[/css.style]
<section class="[template.unique_class /] new_homepage_our_offerings">
  <h2>[module.get data.section_title /]</h2>
  <p>[php.get_field p1="section_description" /]</p>
  <small>[php.get_field p1="global_note" p2="option" /]</small>
  [php.get_field p1="parent_tabs" set="template.parent_tabs" /]
  [loop.@pt template.parent_tabs]
    <h3>[aw2.get @pt.item.tab_title /]</h3>
    [loop.@ct @pt.item.child_tabs]
      [php.attachment_url_to_postid p1="{aw2.get @ct.item.tab_image}" set="template.url" /]
      [php.wp_get_attachment_image_srcset p1="{aw2.get @ct.item.tab_image.id}" p2="medium" set="template.srcset" /]
      [wp.image_resize image_url='{aw2.get @ct.item.tab_image}' width='600' height='630' crop='no' o.set='template.img'/]
      [wp.image_resize image_url='{{aw2.get @ct.item.tab_image}}' width='600' height='630' crop='no' o.set='template.img2'/]
      <img src="[aw2.get @ct.item.tab_image /]" alt="[aw2.get @ct.item.tab_name /]" />
    [/loop.@ct]
  [/loop.@pt]
  <a href="[template.data.button_link /]">[template.data.button_label /]</a>
</section>
[/templates.add]
[templates.add pure_data_ui]
<div>[template.data.heading /]</div>
[/templates.add]
UI
            ];
        }
        if ($slug === 'pure_gt') {
            return (object) [
                'ID' => 103,
                'post_content' => <<<'PURE'
[templates.add main]
[arr.create set="template.data"]
  [heading][template.data.section_title /][/heading]
[/arr.create]
[v3uiblocks.homepage_blocks.pure_data_ui data="{template.data}" /]
[/templates.add]
PURE
            ];
        }
        return null;
    }
}
$GLOBALS['wpdb'] = new Mock_Wpdb_V3UI();

$offeringsSrc = Migration_Blocks::fetch_service_handler_source('gt_block.offerings_gt.new_homepage_our_offerings');
awx_assert($offeringsSrc['found'], 'gt_block source must be found');
awx_assert(in_array('section_description', $offeringsSrc['fields'], true), 'Inlined v3uiblocks section_description must be discovered');
awx_assert(in_array('parent_tabs', $offeringsSrc['fields'], true), 'Inlined v3uiblocks parent_tabs must be discovered');
awx_assert(!in_array('global_note', $offeringsSrc['fields'], true), 'ACF option field (p2=option) must NOT be added to block fields');

$offeringsSfc = Migration_Blocks::generate_dgb_sfc(
    'new-homepage-our-offerings',
    'New Homepage Our Offerings',
    [
        'section_title'       => 'content.section_title',
        'button_label'        => 'content.button_label',
        'button_link'         => 'content.button_link',
        'section_description' => 'content.section_description',
        'parent_tabs'         => 'content.parent_tabs',
    ],
    ['parent_tabs' => ['tab_title', 'child_tabs']],
    [],
    $offeringsSrc['template_body'],
    [],
    [
        'section_title'       => ['name' => 'section_title', 'type' => 'text'],
        'button_label'        => ['name' => 'button_label', 'type' => 'text'],
        'button_link'         => ['name' => 'button_link', 'type' => 'text'],
        'section_description' => ['name' => 'section_description', 'type' => 'textarea'],
        'parent_tabs'         => [
            'name' => 'parent_tabs',
            'type' => 'repeater',
            'sub_fields' => [
                'tab_title'  => ['name' => 'tab_title', 'type' => 'text'],
                'child_tabs' => [
                    'name' => 'child_tabs',
                    'type' => 'repeater',
                    'sub_fields' => [
                        'tab_name'  => ['name' => 'tab_name', 'type' => 'text'],
                        'tab_image' => ['name' => 'tab_image', 'type' => 'image', 'return_format' => 'url'],
                    ],
                ],
            ],
        ],
    ]
);
awx_assert_not_contains('[v3uiblocks.homepage_blocks.new_homepage_our_offerings', $offeringsSfc, 'v3uiblocks with php.get_field must be inlined into render');
awx_assert_contains('[template.get content.section_description /]', $offeringsSfc, 'Inlined php.get_field section_description must rewrite to content.section_description');
awx_assert_contains('[template.get content.parent_tabs o.set="template.parent_tabs" /]', $offeringsSfc, 'Inlined php.get_field parent_tabs must rewrite to content.parent_tabs');
awx_assert_contains('[php.get_field p1="global_note" p2="option" /]', $offeringsSfc, 'ACF option lookup p2=option must remain intact');
awx_assert_contains('[template.get data.section_title /]', $offeringsSfc, 'module.get data.section_title must normalize to template.get data.section_title');
awx_assert_contains('[template.get data.button_link /]', $offeringsSfc, 'Local template.data.button_link reads after arr.create must read template.data');
awx_assert_contains('[aw2.get @ct.item.tab_image.url /]', $offeringsSfc, 'Inlined media field with return_format=url must unwrap .url');
awx_assert_not_contains('[aw2.get aw2.get', $offeringsSfc, 'attachment_url_to_postid p1={aw2.get ...} must never double-emit aw2.get');
awx_assert(!(bool) preg_match('/(?<!\{)\{aw2\.get\s+@/', $offeringsSfc), 'Single-brace {aw2.get @...} must normalize to {@...}');
awx_assert_contains('[aw2.get @ct.item.tab_image.id o.set="template.url" /]', $offeringsSfc, 'attachment_url_to_postid p1={aw2.get ...} must unwrap to .id');
awx_assert_contains('p1="{@ct.item.tab_image.id}"', $offeringsSfc, 'Single-brace {aw2.get @ct.item.tab_image.id} must normalize to {@ct.item.tab_image.id}');
awx_assert_contains("image_url='{@ct.item.tab_image.url}'", $offeringsSfc, 'wp.image_resize image_url={aw2.get ...} must normalize to {@ct.item.tab_image.url}');
awx_assert_contains("image_url='{{aw2.get @ct.item.tab_image.url}}'", $offeringsSfc, 'Double-brace {{aw2.get ...}} must stay double-brace while unwrapping .url');
awx_assert_contains('.[template.unique_class /]{', $offeringsSfc, 'css.style .[template.unique_class /]{ must be preserved when template.unique_class is set');
awx_assert_contains('<section class="[template.unique_class /] new_homepage_our_offerings">', $offeringsSfc, 'Section class [template.unique_class /] must be preserved when locally set');
awx_assert_not_contains(".{\n", $offeringsSfc, 'Must never leave invalid .{ LESS syntax');

$orphanCssSfc = Migration_Blocks::generate_dgb_sfc(
    'orphan-css',
    'Orphan CSS',
    ['title' => 'content.title'],
    [],
    [],
    "[css.style]\n  .[template.unique_class /]{\n    padding: 10px;\n  }\n[/css.style]\n<div class=\"[template.unique_class /]\">[template.data.title /]</div>"
);
awx_assert_contains('.awx-legacy-scope{', $orphanCssSfc, 'css.style without local template.unique_class setter must fallback to valid selector');
awx_assert_not_contains('.{', $orphanCssSfc, 'css.style must never collapse .[template.unique_class /]{ into .{');

$pureSrc = Migration_Blocks::fetch_service_handler_source('gt_block.pure_gt.main');
awx_assert_contains('[v3uiblocks.homepage_blocks.pure_data_ui data="{template.data}" /]', $pureSrc['template_body'], 'v3uiblocks without php.get_field must NOT be inlined');

// 8. new-homepage-banner: post-select featured_image_url, featured_image_id, permalink, arr.create media unwrapping & audit_dgb_sfc
$bannerLegacy = <<<'BANNER'
[arr.create set="template.data"]
  [section_title][template.data.section_title /][/section_title]
  [image][template.data.image /][/image]
[/arr.create]
[template.get content.client_logos o.set="template.client_logos" /]
[loop.@item template.client_logos]
  [aw2.set main="template.data.client_logos.{@item.counter}.logo"][aw2.get @item.item.featured_image_url size='full' /][/aw2.set]
  [aw2.set main="template.data.client_logos.{@item.counter}.thumb_id"][aw2.get @item.item.featured_image_id /][/aw2.set]
  [aw2.set main="template.data.client_logos.{@item.counter}.href"][aw2.get @item.item.permalink /][/aw2.set]
  [aw2.set main="template.data.client_logos.{@item.counter}.title"][aw2.get @item.item.title /][/aw2.set]
[/loop.@item]
[v3uiblocks.homepage_blocks.pure_data_ui data="{template.data}" /]
BANNER;

$bannerSfc = Migration_Blocks::generate_dgb_sfc(
    'new-homepage-banner',
    'New Homepage Banner',
    [
        'section_title' => 'content.section_title',
        'image'         => 'content.image',
        'client_logos'  => 'content.client_logos',
    ],
    [],
    [],
    $bannerLegacy,
    [],
    [
        'section_title' => ['name' => 'section_title', 'type' => 'text'],
        'image'         => ['name' => 'image', 'type' => 'image'],
        'client_logos'  => ['name' => 'client_logos', 'type' => 'post_object', 'post_type' => ['asf_client_logo'], 'multiple' => true],
    ]
);
awx_assert_contains('[image][template.get content.image.url /][/image]', $bannerSfc, 'Media inside arr.create must unwrap .url even when return_format is omitted');
awx_assert_contains('[php.get_the_post_thumbnail_url p1="{@item.item.id}" p2="full" /]', $bannerSfc, 'featured_image_url size=full in post-select loop must rewrite to php.get_the_post_thumbnail_url');
awx_assert_contains('[php.get_post_thumbnail_id p1="{@item.item.id}" o.set="do.@featured_image_id" /]', $bannerSfc, 'featured_image_id in post-select loop must inject php.get_post_thumbnail_id');
awx_assert_contains('[aw2.get @item.item.url o.set="template.data.client_logos.{@item.counter}.href" /]', $bannerSfc, 'permalink in post-select loop must rewrite to .url with o.set');
awx_assert_not_contains('featured_image_url', $bannerSfc, 'Raw featured_image_url must not remain in post-select loop');
awx_assert_same([], Migration_Blocks::audit_dgb_sfc($bannerSfc), 'Cleanly migrated banner SFC must produce 0 audit warnings');
awx_assert_same([], Migration_Blocks::audit_dgb_sfc($offeringsSfc), 'Cleanly migrated offerings SFC must produce 0 audit warnings');

$brokenSfc = <<<'BROKEN'
[templates.add controls]
  [arr.create o.set='template.controls']
    [sections new]
      [fields new]
        {"type":"image","name":"tab_image","attr_name":"content.tab_image"}
      [/fields]
    [/sections]
  [/arr.create]
[/templates.add]
[templates.add render]
<div [template.get wp.wrapper_attributes /]>
  [css.style]
    .{ padding: 10px; }
  [/css.style]
  [arr.create set="template.data"]
    [tab_image][template.get content.tab_image /][/tab_image]
  [/arr.create]
  [php.get_field p1="parent_tabs" /]
  [loop.@item template.logos]
    [aw2.get @item.item.featured_image_url size='full' /]
  [/loop.@item]
  [wp.image_resize image_url='{aw2.get @item.item.tab_image}' /]
</div>
[/templates.add]
BROKEN;

$brokenWarnings = Migration_Blocks::audit_dgb_sfc($brokenSfc);
awx_assert(count($brokenWarnings) >= 5, 'audit_dgb_sfc must flag unconverted php.get_field, .{, {aw2.get}, featured_image_url, and bare media fields');


