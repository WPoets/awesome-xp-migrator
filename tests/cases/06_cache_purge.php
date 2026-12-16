<?php
namespace DynamicGutenbergBlocks {
    class MockDGB {
        public array $calls = [];
        public function invalidate_registry() { $this->calls[] = 'invalidate_registry'; }
        public function recompile_single_block_assets($slug) { $this->calls[] = "recompile:{$slug}"; }
    }
    function dgb() {
        static $inst = null;
        if ($inst === null) {
            $inst = new MockDGB();
        }
        return $inst;
    }
}

namespace {
    require_once dirname(__DIR__) . '/bootstrap.php';

    function get_posts($args = []) {
        return [(object) ['post_name' => 'faq-block'], (object) ['post_name' => 'why-choose-us-block']];
    }
    function wp_cache_flush() {
        $GLOBALS['wp_flushed'] = true;
    }

    class aw2_library {
        public static array $calls = [];
        public static function clear_cache() {
            self::$calls[] = 'clear_cache';
        }
        public static function parse_shortcode($sc) {
            echo "noisy_shortcode_output";
            self::$calls[] = $sc;
        }
    }

    require_once ABSPATH . 'includes/migration-init.php';

    ob_start();
    $res = \aw2\migration\purge_caches(true);
    $leaked = ob_get_clean();

    awx_assert_same('', $leaked, 'purge_caches must trap shortcode output stream leaks');
    awx_assert($res['ok'] === true, 'purge_caches should return ok=true');
    awx_assert(in_array('invalidate_registry', \DynamicGutenbergBlocks\dgb()->calls, true), 'Must invalidate DGB registry');
    awx_assert(in_array('recompile:faq-block', \DynamicGutenbergBlocks\dgb()->calls, true), 'Must recompile faq-block assets');
    awx_assert(in_array('recompile:why-choose-us-block', \DynamicGutenbergBlocks\dgb()->calls, true), 'Must recompile why-choose-us-block assets');
    awx_assert(in_array('clear_cache', \aw2_library::$calls, true), 'Must call aw2_library::clear_cache()');
    awx_assert(in_array('[global_cache.flush /]', \aw2_library::$calls, true), 'Must flush Awesome global cache');
    awx_assert(!empty($GLOBALS['wp_flushed']), 'Must flush WP object cache');
}
