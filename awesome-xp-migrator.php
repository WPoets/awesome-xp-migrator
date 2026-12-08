<?php
/**
 * Plugin Name: Awesome XP Migrator
 * Plugin URI: https://www.awxdocs.com
 * Description: Checklist-driven migration wizard to migrate Awesome Enterprise WP sites (site-skin tokens, legacy CSS wrapper, ACF blocks, and page content) to Awesome XP. Safe to deactivate and delete once migration is complete.
 * Version: 1.0.0
 * Author: WPoets Team
 * Author URI: https://www.wpoets.com
 * License: GPLv3 or Later
 * Requires Plugins: awesome-xp
 */

if (!defined('ABSPATH')) {
    exit;
}

define('AWX_MIGRATOR_VERSION', '1.0.0');
define('AWX_MIGRATOR_PATH', __DIR__);

add_action('plugins_loaded', function () {
    if (!class_exists('aw2_library') || !defined('AWESOME_CORE_POST_TYPE')) {
        add_action('admin_notices', function () {
            if (!current_user_can('activate_plugins')) {
                return;
            }
            echo '<div class="notice notice-error"><p><strong>Awesome XP Migrator</strong> requires the <strong>Awesome XP</strong> plugin to be installed and active.</p></div>';
        });
        return;
    }

    require_once AWX_MIGRATOR_PATH . '/includes/migration-init.php';
}, 20);

add_filter('plugin_action_links_' . plugin_basename(__FILE__), function (array $links) {
    if (class_exists('aw2_library')) {
        $url = admin_url('admin.php?page=awx-migration');
        array_unshift($links, '<a href="' . esc_url($url) . '">Migration Wizard</a>');
    }
    return $links;
});
