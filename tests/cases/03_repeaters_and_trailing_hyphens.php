<?php
require_once dirname(__DIR__) . '/bootstrap.php';

function wp_get_attachment_url($post_id) {
    $urls = [
        1266867 => 'https://example.com/wp-content/uploads/2025/scalable-design.png',
        1266869 => 'https://example.com/wp-content/uploads/2025/tech-integrations.png',
        999     => 'https://example.com/wp-content/uploads/2025/hero-banner.png',
    ];
    return $urls[(int) $post_id] ?? false;
}
function attachment_url_to_postid($url) {
    $by_url = [
        'https://example.com/wp-content/uploads/2025/scalable-design.png' => 1266867,
        'https://example.com/wp-content/uploads/2025/hero-banner.png'     => 999,
    ];
    return $by_url[(string) $url] ?? 0;
}
function get_post_meta($post_id, $key = '', $single = false) {
    if ($key === '_wp_attachment_image_alt') {
        $alts = [
            1266867 => 'Scalable Design Alt',
            1266869 => 'Technical Integrations Alt',
            999     => 'Hero Banner Alt',
        ];
        return $alts[(int) $post_id] ?? '';
    }
    return '';
}

function acf_get_field($key) {
    $map = [
        'field_num' => ['key' => 'field_num', 'name' => 'number', 'label' => 'Number', 'type' => 'text'],
        'field_tit' => ['key' => 'field_tit', 'name' => 'title', 'label' => 'Title', 'type' => 'text'],
        'field_cnt' => ['key' => 'field_cnt', 'name' => 'contents', 'label' => 'Contents', 'type' => 'text'],
    ];
    return $map[$key] ?? false;
}
function acf_get_field_groups($filter = []) {
    if (($filter['block'] ?? '') === 'acf/why-choose-us-block') {
        return [['ID' => 10, 'key' => 'group_why']];
    }
    if (($filter['block'] ?? '') === 'acf/process-timeline-block') {
        return [['ID' => 11, 'key' => 'group_proc']];
    }
    if (($filter['block'] ?? '') === 'acf/offering-block-with-tab-industry') {
        return [['ID' => 12, 'key' => 'group_offering']];
    }
    return [];
}
function acf_get_fields($group) {
    if (($group['key'] ?? '') === 'group_why') {
        return [
            ['key' => 'field_sec', 'name' => 'secion_title_for_industry', 'label' => 'Section Title', 'type' => 'text'],
            ['key' => 'field_col', 'name' => 'select_column', 'label' => 'Select Column', 'type' => 'select', 'choices' => ['col-md-6' => '2', 'col-md-4' => '3']],
            [
                'key' => 'field_rep',
                'name' => 'fields',
                'label' => 'Fields',
                'type' => 'repeater',
                'sub_fields' => [
                    ['key' => 'field_num', 'name' => 'number', 'label' => 'Number', 'type' => 'text'],
                    ['key' => 'field_tit', 'name' => 'title', 'label' => 'Title', 'type' => 'text'],
                    ['key' => 'field_cnt', 'name' => 'contents', 'label' => 'Contents', 'type' => 'text'],
                ],
            ],
        ];
    }
    if (($group['key'] ?? '') === 'group_proc') {
        return [
            [
                'key' => 'field_tl',
                'name' => 'content_for_industry_timeline',
                'label' => 'Content For Industry Timeline',
                'type' => 'repeater',
                'sub_fields' => [
                    ['key' => 'field_tl_t', 'name' => 'title_timeline', 'label' => 'Title', 'type' => 'text'],
                    ['key' => 'field_tl_c', 'name' => 'contents_timeline', 'label' => 'Contents', 'type' => 'textarea'],
                ],
            ],
        ];
    }
    if (($group['key'] ?? '') === 'group_offering') {
        return [
            ['key' => 'field_off_title', 'name' => 'section_title_offering', 'label' => 'Section Title', 'type' => 'text'],
            ['key' => 'field_off_hero', 'name' => 'hero_image', 'label' => 'Hero Image', 'type' => 'image'],
            [
                'key' => 'field_off_ptabs',
                'name' => 'parent_tabs',
                'label' => 'Parent Tabs',
                'type' => 'repeater',
                'sub_fields' => [
                    ['key' => 'field_off_pt_title', 'name' => 'tab_title', 'label' => 'Tab Title', 'type' => 'text'],
                    [
                        'key' => 'field_off_ctabs',
                        'name' => 'child_tabs',
                        'label' => 'Child Tabs',
                        'type' => 'repeater',
                        'sub_fields' => [
                            ['key' => 'field_off_ct_name', 'name' => 'tab_name', 'label' => 'Tab Name', 'type' => 'text'],
                            ['key' => 'field_off_ct_img', 'name' => 'tab_image', 'label' => 'Tab Image', 'type' => 'image'],
                            ['key' => 'field_off_ct_link', 'name' => 'link', 'label' => 'Link', 'type' => 'url'],
                        ],
                    ],
                ],
            ],
        ];
    }
    return [];
}

require_once ABSPATH . 'includes/class-migration-blocks.php';
use aw2\migration\Migration_Blocks;

// 1. Nested repeater with underscore names: parent_tabs -> child_tabs
$nestedData = [
    'section_title_offering' => 'Our Offerings',
    'parent_tabs' => '2',
    'parent_tabs_0_tab_title' => 'Strategy',
    'parent_tabs_0_child_tabs' => '2',
    'parent_tabs_0_child_tabs_0_tab_name' => 'Consulting',
    'parent_tabs_0_child_tabs_0_tab_image' => 'https://example.com/1.png',
    'parent_tabs_0_child_tabs_1_tab_name' => 'Architecture',
    'parent_tabs_1_tab_title' => 'Engineering',
    'parent_tabs_1_child_tabs' => '1',
    'parent_tabs_1_child_tabs_0_tab_name' => 'Cloud',
];
$parsedNested = Migration_Blocks::extract_clean_acf_fields($nestedData);
awx_assert_same(['section_title_offering'], $parsedNested['scalar_keys'], 'No flat parent_tabs_0_* keys must leak');
awx_assert(isset($parsedNested['repeaters']['parent_tabs']), 'parent_tabs repeater must be detected');
awx_assert(isset($parsedNested['nested_repeaters']['parent_tabs']['child_tabs']), 'nested child_tabs repeater must be detected');
awx_assert_same('Architecture', $parsedNested['values']['parent_tabs'][0]['child_tabs'][1]['tab_name'] ?? '', 'Nested repeater value must be parsed');

$nestedSfc = Migration_Blocks::generate_dgb_sfc(
    'offering-block-with-tab-industry',
    'Offering Block With Tab Industry',
    ['section_title_offering' => 'content.section_title_offering', 'parent_tabs' => 'content.parent_tabs'],
    $parsedNested['repeaters'],
    [],
    '<div>[template.data.section_title_offering /]</div>',
    ['nested_repeaters' => $parsedNested['nested_repeaters']],
    []
);
awx_assert((bool) preg_match('/"name":\s*"child_tabs".*?"repeater_fields":\s*\[/s', $nestedSfc), 'Nested child_tabs must emit repeater_fields');

// 2. Companion _fields_0_number keys must never leak into top-level field_keys or scalar_keys
$whyData = [
    'secion_title_for_industry' => 'Why choose us',
    'fields' => '2',
    'fields_0_number' => '01',
    '_fields_0_number' => 'field_num',
    'fields_0_title' => 'Tech-Savvy Expertise',
    '_fields_0_title' => 'field_tit',
    'fields_0_contents' => 'Desc 1',
    '_fields_0_contents' => 'field_cnt',
    'fields_1_number' => '02',
    'fields_1_title' => 'Custom Solutions',
    'fields_1_contents' => 'Desc 2',
];
$parsedWhy = Migration_Blocks::extract_clean_acf_fields($whyData);
awx_assert(!isset($parsedWhy['field_keys']['fields_0_number']), 'Companion _fields_0_number must not enter top-level field_keys');
awx_assert_same(['secion_title_for_industry'], $parsedWhy['scalar_keys'], 'Only scalar keys should remain');
awx_assert_same(['fields' => ['number', 'title', 'contents']], $parsedWhy['repeaters'], 'Repeater subkeys mismatch');

// 3. Empty repeater count ("0") converts to [] instead of "0"
$emptyRepAttrs = Migration_Blocks::convert_acf_attrs_to_dgb(
    ['fields' => '0'],
    ['fields' => 'content.fields'],
    [],
    ['acf_fields' => acf_get_fields(['key' => 'group_why'])]
);
// Key by name for context['acf_fields']
$whyFields = Migration_Blocks::fetch_acf_pro_fields_for_block('acf/why-choose-us-block-');
$emptyRepAttrs = Migration_Blocks::convert_acf_attrs_to_dgb(
    ['fields' => '0'],
    ['fields' => 'content.fields'],
    [],
    ['acf_fields' => $whyFields]
);
awx_assert_same([], $emptyRepAttrs['content.fields'], 'Empty repeater count "0" must convert to []');

// 4. Trailing hyphen block names resolve ACF field groups cleanly
awx_assert(isset($whyFields['fields']) && $whyFields['fields']['type'] === 'repeater', 'Trailing - block must resolve fields repeater');
awx_assert(isset($whyFields['select_column']) && $whyFields['select_column']['type'] === 'select', 'Trailing - block must resolve select_column');

$procFields = Migration_Blocks::fetch_acf_pro_fields_for_block('acf/process-timeline-block-');
awx_assert(isset($procFields['content_for_industry_timeline']) && $procFields['content_for_industry_timeline']['type'] === 'repeater', 'Trailing - process block must resolve timeline repeater');

// 5. Image/file hydration (top-level & nested repeater subfields like tab_image)
$offeringFields = Migration_Blocks::fetch_acf_pro_fields_for_block('acf/offering-block-with-tab-industry');
$offeringAttrs = Migration_Blocks::convert_acf_attrs_to_dgb(
    [
        'section_title_offering' => 'Solutions and key features',
        'hero_image' => 999,
        'parent_tabs' => 1,
        'parent_tabs_0_tab_title' => 'Key Features',
        'parent_tabs_0_child_tabs' => 2,
        'parent_tabs_0_child_tabs_0_tab_name' => 'Scalable Design',
        'parent_tabs_0_child_tabs_0_tab_image' => 1266867,
        'parent_tabs_0_child_tabs_0_link' => '',
        'parent_tabs_0_child_tabs_1_tab_name' => 'No Image Tab',
        'parent_tabs_0_child_tabs_1_tab_image' => '',
        'parent_tabs_0_child_tabs_1_link' => '/no-image/',
    ],
    [
        'section_title_offering' => 'content.section_title_offering',
        'hero_image'             => 'content.hero_image',
        'parent_tabs'            => 'content.parent_tabs',
    ],
    [],
    [
        'acf_fields' => $offeringFields,
        'dgb_fields' => [
            [
                'type' => 'image',
                'name' => 'hero_image',
                'attr_name' => 'content.hero_image',
            ],
            [
                'type' => 'row_repeater',
                'name' => 'parent_tabs',
                'attr_name' => 'content.parent_tabs',
                'repeater_fields' => [
                    ['type' => 'text', 'name' => 'tab_title'],
                    [
                        'type' => 'row_repeater',
                        'name' => 'child_tabs',
                        'repeater_fields' => [
                            ['type' => 'text', 'name' => 'tab_name'],
                            ['type' => 'image', 'name' => 'tab_image'],
                            ['type' => 'url', 'name' => 'link'],
                        ],
                    ],
                ],
            ],
        ],
    ]
);
awx_assert_same(
    [
        'id'  => 999,
        'url' => 'https://example.com/wp-content/uploads/2025/hero-banner.png',
        'alt' => 'Hero Banner Alt',
    ],
    $offeringAttrs['content.hero_image'],
    'Top-level image field must hydrate attachment ID to {id, url, alt}'
);
awx_assert_same(
    [
        'id'  => 1266867,
        'url' => 'https://example.com/wp-content/uploads/2025/scalable-design.png',
        'alt' => 'Scalable Design Alt',
    ],
    $offeringAttrs['content.parent_tabs'][0]['child_tabs'][0]['tab_image'],
    'Nested repeater image subfield (tab_image) must hydrate attachment ID to {id, url, alt}'
);
awx_assert_same(
    '',
    $offeringAttrs['content.parent_tabs'][0]['child_tabs'][1]['tab_image'],
    'Empty nested tab_image must remain empty string'
);

// URL string image resolves via attachment_url_to_postid when DGB type is image
$urlImageAttrs = Migration_Blocks::convert_acf_attrs_to_dgb(
    ['hero_image' => 'https://example.com/wp-content/uploads/2025/hero-banner.png'],
    ['hero_image' => 'content.hero_image'],
    [],
    ['dgb_fields' => [['type' => 'image', 'name' => 'hero_image', 'attr_name' => 'content.hero_image']]]
);
awx_assert_same(
    [
        'id'  => 999,
        'url' => 'https://example.com/wp-content/uploads/2025/hero-banner.png',
        'alt' => 'Hero Banner Alt',
    ],
    $urlImageAttrs['content.hero_image'],
    'Image URL string must resolve attachment ID via attachment_url_to_postid'
);

// 6. Nested repeater image hydration must work even WITHOUT acf_fields or dgb_controls metadata
$noMetaOfferingAttrs = Migration_Blocks::convert_acf_attrs_to_dgb(
    [
        'section_title'                       => 'Our Offerings',
        '_section_title'                      => 'field_68cd149f0f655',
        'parent_tabs_0_tab_title'             => 'Website Migration',
        '_parent_tabs_0_tab_title'            => 'field_68cd14a32eaed',
        'parent_tabs_0_child_tabs_0_tab_name' => 'Webflow to WordPress',
        'parent_tabs_0_child_tabs_0_tab_image'=> 1266867,
        'parent_tabs_0_child_tabs_0_link'     => '/services/webflow-to-wordpress-migration/',
        'parent_tabs_0_child_tabs'            => 1,
        'parent_tabs'                         => 1,
    ],
    [
        'section_title' => 'content.section_title',
        'parent_tabs'   => 'content.parent_tabs',
    ]
);
awx_assert_same(
    [
        'id'  => 1266867,
        'url' => 'https://example.com/wp-content/uploads/2025/scalable-design.png',
        'alt' => 'Scalable Design Alt',
    ],
    $noMetaOfferingAttrs['content.parent_tabs'][0]['child_tabs'][0]['tab_image'],
    'Nested repeater tab_image must hydrate even when acf_fields and dgb_controls are absent'
);

