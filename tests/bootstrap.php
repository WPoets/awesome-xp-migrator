<?php
/**
 * Shared test bootstrap for Awesome XP Migrator CLI regression tests.
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

define('ABSPATH', dirname(__DIR__) . '/');
define('AWX_MIGRATOR_TEST_MODE', true);

function awx_assert(bool $cond, string $message): void
{
    if (!$cond) {
        fwrite(STDERR, "ASSERTION FAILED: {$message}\n");
        exit(1);
    }
}

function awx_assert_same($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        fwrite(
            STDERR,
            "ASSERTION FAILED: {$message}\nExpected: " . var_export($expected, true) . "\nActual:   " . var_export($actual, true) . "\n"
        );
        exit(1);
    }
}

function awx_assert_contains(string $needle, string $haystack, string $message): void
{
    if (strpos($haystack, $needle) === false) {
        fwrite(STDERR, "ASSERTION FAILED: {$message}\nMissing substring: {$needle}\n");
        exit(1);
    }
}

function awx_assert_not_contains(string $needle, string $haystack, string $message): void
{
    if (strpos($haystack, $needle) !== false) {
        fwrite(STDERR, "ASSERTION FAILED: {$message}\nUnexpected substring: {$needle}\n");
        exit(1);
    }
}

// Minimal WordPress function shims (tests may override registries via $GLOBALS)
if (!function_exists('sanitize_key')) {
    function sanitize_key($key) {
        return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $key));
    }
}
if (!function_exists('sanitize_title')) {
    function sanitize_title($title) {
        return trim(preg_replace('/[^a-z0-9\-]+/', '-', strtolower((string) $title)), '-');
    }
}
if (!function_exists('esc_attr')) {
    function esc_attr($text) {
        return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
    }
}
if (!function_exists('wp_json_encode')) {
    function wp_json_encode($data, $options = 0) {
        return json_encode($data, $options);
    }
}
if (!function_exists('wp_slash')) {
    function wp_slash($value) {
        return $value;
    }
}
if (!function_exists('wp_unslash')) {
    function wp_unslash($value) {
        return $value;
    }
}
if (!function_exists('is_wp_error')) {
    function is_wp_error($thing) {
        return false;
    }
}
if (!function_exists('sanitize_text_field')) {
    function sanitize_text_field($str) {
        return trim(strip_tags((string) $str));
    }
}
if (!function_exists('add_action')) {
    function add_action($hook, $cb, $priority = 10) {}
}
