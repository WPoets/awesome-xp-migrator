<?php
require_once dirname(__DIR__) . '/bootstrap.php';

function get_post($id) {
    $posts = [
        1265884 => (object) ['ID' => 1265884, 'post_title' => 'How do you ensure website security in WordPress development?'],
        1265885 => (object) ['ID' => 1265885, 'post_title' => 'How do I choose the best WordPress development company in India?'],
        1270171 => (object) ['ID' => 1270171, 'post_title' => 'Case Study 1'],
        1270034 => (object) ['ID' => 1270034, 'post_title' => 'Case Study 2'],
    ];
    return $posts[(int) $id] ?? null;
}
function get_the_title($post) { return $post->post_title; }
function get_permalink($post) { return 'https://example.com/item/' . $post->ID . '/'; }
function get_term($id, $taxonomy = '') {
    $terms = [
        337 => (object) ['term_id' => 337, 'name' => 'Technology', 'slug' => 'technology', 'taxonomy' => 'portfolio_industry'],
        319 => (object) ['term_id' => 319, 'name' => 'Healthcare', 'slug' => 'healthcare', 'taxonomy' => 'industry'],
    ];
    return $terms[(int) $id] ?? null;
}
function acf_get_field($key) {
    $map = [
        'field_675ac50eabb76' => [
            'key' => 'field_675ac50eabb76',
            'name' => 'industry_choice',
            'label' => 'Industry Choice',
            'type' => 'select',
            'multiple' => 0,
            'choices' => ['319' => 'Healthcare', '320' => 'Fintech'],
        ],
        'field_68dbd50ce494e' => [
            'key' => 'field_68dbd50ce494e',
            'name' => 'select_casestudies',
            'label' => 'Select Case Studies',
            'type' => 'post_object',
            'post_type' => ['case_study'],
            'multiple' => 1,
        ],
        'field_676aaeee6c81f' => [
            'key' => 'field_676aaeee6c81f',
            'name' => 'select_post',
            'label' => 'Select FAQs',
            'type' => 'post_object',
            'post_type' => ['faq'],
            'multiple' => 1,
        ],
        'field_676bdb62c84c6' => [
            'key' => 'field_676bdb62c84c6',
            'name' => 'select_portfolio_industry',
            'label' => 'Select Portfolio Industry',
            'type' => 'taxonomy',
            'taxonomy' => 'portfolio_industry',
            'field_type' => 'multi_select',
            'multiple' => 1,
        ],
        'field_single_tax' => [
            'key' => 'field_single_tax',
            'name' => 'select_industry',
            'label' => 'Select Industry',
            'type' => 'taxonomy',
            'taxonomy' => 'industry',
            'field_type' => 'select',
            'multiple' => 0,
        ],
        'field_multi_select' => [
            'key' => 'field_multi_select',
            'name' => 'multi_choices',
            'label' => 'Multi Choices',
            'type' => 'select',
            'multiple' => 1,
            'choices' => ['a' => 'A', 'b' => 'B'],
        ],
    ];
    return $map[$key] ?? false;
}

require_once ABSPATH . 'includes/class-migration-blocks.php';
use aw2\migration\Migration_Blocks;

// 1. Raw field_xxx keys resolve to ACF field names & preserve non-post select values
$data1 = [
    'field_675ac50eabb76' => '319',
    'field_68dbd50ce494e' => ['1270171', '1270034'],
];
$clean1 = Migration_Blocks::extract_clean_acf_fields($data1);
awx_assert_same(['industry_choice', 'select_casestudies'], $clean1['scalar_keys'], 'Raw field_xxx keys must resolve to ACF names');

$attrs1 = Migration_Blocks::convert_acf_attrs_to_dgb($data1, [
    'industry_choice' => 'content.industry_choice',
    'select_casestudies' => 'content.select_casestudies',
]);
awx_assert_same('319', $attrs1['content.industry_choice'], 'Non-post select choice value must remain string');
awx_assert_same([
    ['id' => 1270171, 'title' => 'Case Study 1', 'url' => 'https://example.com/item/1270171/'],
    ['id' => 1270034, 'title' => 'Case Study 2', 'url' => 'https://example.com/item/1270034/'],
], $attrs1['content.select_casestudies'], 'Raw field_xxx post_object must hydrate to {id, title, url}');
awx_assert_same($attrs1['content.select_casestudies'], $attrs1['_data']['select_casestudies'], '_data bare key must be populated');

// Backward compatibility if field_map still references raw key
$attrs1Compat = Migration_Blocks::convert_acf_attrs_to_dgb($data1, ['field_675ac50eabb76' => 'content.custom_ind']);
awx_assert_same('319', $attrs1Compat['content.custom_ind'], 'Raw key compatibility in field_map must work');

// 2. FAQ post-select hydration ({id, title, url} + _data)
$data2 = [
    'section_title' => 'FAQs',
    '_section_title' => 'field_676a720de34cd',
    'select_post' => ['1265884', '1265885', '9999999'],
    '_select_post' => 'field_676aaeee6c81f',
];
$attrs2 = Migration_Blocks::convert_acf_attrs_to_dgb($data2, [
    'section_title' => 'content.section_title',
    'select_post' => 'content.select_post',
]);
awx_assert_same(3, count($attrs2['content.select_post']), 'All 3 post-select entries should hydrate');
awx_assert_same(1265884, $attrs2['content.select_post'][0]['id'], 'First post id must be integer');
awx_assert_same('Post #9999999', $attrs2['content.select_post'][2]['title'], 'Missing post must keep fallback title');
awx_assert_same($attrs2['content.select_post'], $attrs2['_data']['content.select_post'], '_data full key must match');
awx_assert_same($attrs2['content.select_post'], $attrs2['_data']['select_post'], '_data bare key must match');

// 3. Taxonomy-select hydration ({id, name, slug} + _data) for both array & single scalar
$attrs3 = Migration_Blocks::convert_acf_attrs_to_dgb(
    ['select_portfolio_industry' => ['337'], '_select_portfolio_industry' => 'field_676bdb62c84c6'],
    ['select_portfolio_industry' => 'content.select_portfolio_industry']
);
awx_assert_same([['id' => 337, 'name' => 'Technology', 'slug' => 'technology']], $attrs3['content.select_portfolio_industry'], 'Taxonomy array must hydrate to [{id, name, slug}]');
awx_assert_same($attrs3['content.select_portfolio_industry'], $attrs3['_data']['select_portfolio_industry'], 'Taxonomy _data must match');

$attrs4 = Migration_Blocks::convert_acf_attrs_to_dgb(
    ['select_industry' => '319', '_select_industry' => 'field_single_tax'],
    ['select_industry' => 'content.select_industry']
);
awx_assert_same([['id' => 319, 'name' => 'Healthcare', 'slug' => 'healthcare']], $attrs4['content.select_industry'], 'Single taxonomy scalar must hydrate to array [{id, name, slug}]');

// 4. SFC control defaults: array defaults ([]) for multi-select, post-select, and taxonomy-select
$sfc = Migration_Blocks::generate_dgb_sfc(
    'control-defaults-test',
    'Control Defaults Test',
    [
        'select_post' => 'content.select_post',
        'select_industry' => 'content.select_industry',
        'multi_choices' => 'content.multi_choices',
    ],
    [],
    [],
    '',
    ['array_fields' => ['select_post', 'multi_choices']],
    [
        'select_post' => acf_get_field('field_676aaeee6c81f'),
        'select_industry' => acf_get_field('field_single_tax'),
        'multi_choices' => acf_get_field('field_multi_select'),
    ]
);
awx_assert_same(3, substr_count($sfc, '"default": []'), 'All three controls must use "default": []');
awx_assert_contains('"multiple": true', $sfc, 'Multi-select controls must set multiple: true');
