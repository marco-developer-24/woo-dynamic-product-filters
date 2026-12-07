<?php
/**
 * Regression tests for active filter selection parsing.
 *
 * Run with: php tests/test-active-filter-selections.php
 */

define('ABSPATH', dirname(__DIR__) . '/');

function add_action($hook, $callback, $priority = 10) {}
function wp_unslash($value) { return is_string($value) ? stripslashes($value) : $value; }
function sanitize_title($value) {
    $value = strtolower(trim((string) $value));
    $value = preg_replace('/[^a-z0-9_\\-]+/', '-', $value);
    return trim($value, '-');
}

require_once dirname(__DIR__) . '/includes/class-polycor-filter-renderer.php';

function assert_same($expected, $actual, $message) {
    if ($expected !== $actual) {
        fwrite(STDERR, "FAIL: {$message}\n");
        fwrite(STDERR, 'Expected: ' . var_export($expected, true) . "\n");
        fwrite(STDERR, 'Actual:   ' . var_export($actual, true) . "\n");
        exit(1);
    }

    echo "PASS: {$message}\n";
}

$reflection = new ReflectionClass('PolyCor_Filter_Renderer');
$renderer = $reflection->newInstanceWithoutConstructor();

$_GET = [
    'filter_color' => 'red, blue,red',
    'orderby' => 'price',
];
assert_same(
    ['filter_color' => ['red', 'blue']],
    $renderer->get_selected_filters(),
    'parses and deduplicates comma-separated active terms'
);

$_GET = [
    'filter_color' => ['red', 'blue'],
    'filter_brand' => ',,,',
    'filter_size' => '0',
    'filter_code' => 'dark\\ blue',
];
assert_same(
    [
        'filter_size' => ['0'],
        'filter_code' => ['dark-blue'],
    ],
    $renderer->get_selected_filters(),
    'ignores arrays and empty values while preserving zero and sanitizing slugs'
);

$_GET = [
    'filter_color' => '',
    'filter_brand' => ', ,',
    'page' => '2',
];
assert_same(
    [],
    $renderer->get_selected_filters(),
    'returns no active selections when values contain no valid terms'
);

echo "\nAll active filter selection tests passed.\n";
