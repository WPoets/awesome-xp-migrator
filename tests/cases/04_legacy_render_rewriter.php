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
awx_assert_contains('[aw2.get @slide_items.item.url /]', $caseSfc, 'php.get_permalink must rewrite to @iter.item.url');
awx_assert_contains('[aw2.get @slide_items.item.title /]', $caseSfc, '.post_title must rewrite to .title');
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
