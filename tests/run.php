<?php
/**
 * Awesome XP Migrator Regression Test Runner
 *
 * Usage: php tests/run.php
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$root = dirname(__DIR__);

// 1. Lint all plugin PHP files
$phpFiles = array_merge(
    [$root . '/awesome-xp-migrator.php'],
    glob($root . '/includes/*.php') ?: []
);

foreach ($phpFiles as $file) {
    $cmd = escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($file) . ' 2>&1';
    exec($cmd, $out, $code);
    if ($code !== 0) {
        fwrite(STDERR, "LINT FAILED: {$file}\n" . implode("\n", $out) . "\n");
        exit(1);
    }
}
echo "[OK] Lint passed (" . count($phpFiles) . " files)\n";

// 2. Run each test case in an isolated PHP process so static caches never leak across cases
$cases = glob(__DIR__ . '/cases/*.php') ?: [];
sort($cases);

if (empty($cases)) {
    fwrite(STDERR, "No test cases found in tests/cases/\n");
    exit(1);
}

$passed = 0;
$failed = 0;

foreach ($cases as $case) {
    $name = basename($case);
    $cmd = escapeshellarg(PHP_BINARY) . ' -d zend.assertions=1 -d assert.exception=1 ' . escapeshellarg($case) . ' 2>&1';
    $output = [];
    $code = 0;
    exec($cmd, $output, $code);

    if ($code === 0) {
        $passed++;
        echo "[PASS] {$name}\n";
    } else {
        $failed++;
        echo "[FAIL] {$name}\n" . implode("\n", $output) . "\n";
    }
}

echo "\nSummary: {$passed} passed, {$failed} failed.\n";
exit($failed === 0 ? 0 : 1);
