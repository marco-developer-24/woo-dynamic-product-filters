<?php
/**
 * Regression tests for public AJAX filter input validation.
 *
 * Run with: php tests/test-ajax-filter-input.php
 */

define('ABSPATH', dirname(__DIR__) . '/');

function add_action($hook, $callback) {}
function wp_unslash($value) {
    return is_string($value) ? stripslashes($value) : $value;
}
function sanitize_title($value) {
    return strtolower(trim((string) $value));
}
function sanitize_text_field($value) {
    if (!is_string($value)) {
        throw new TypeError('sanitize_text_field expects a string');
    }
    return trim(strip_tags($value));
}

class PolyCor_Test_Category_Mapper {
    public function get_allowed_attribute_slugs($category_id) {
        return $category_id === 42 ? ['color', 'brand'] : [];
    }
}

class PolyCor_Test_Attribute_Manager {}

function assert_same($expected, $actual, $message) {
    if ($expected !== $actual) {
        fwrite(STDERR, "FAIL: {$message}\n");
        fwrite(STDERR, 'Expected: ' . var_export($expected, true) . "\n");
        fwrite(STDERR, 'Actual:   ' . var_export($actual, true) . "\n");
        exit(1);
    }

    echo "PASS: {$message}\n";
}

require_once dirname(__DIR__) . '/includes/class-polycor-ajax-handler.php';

$handler = new PolyCor_Ajax_Handler(
    new PolyCor_Test_Category_Mapper(),
    new PolyCor_Test_Attribute_Manager()
);

$reflection = new ReflectionMethod('PolyCor_Ajax_Handler', 'sanitize_filters');
$reflection->setAccessible(true);

$result = $reflection->invoke($handler, [
    'color' => ['red', ' blue ', ['nested' => 'value'], new stdClass()],
    'brand' => 'acme',
    'unmapped' => ['secret'],
    ['invalid-key'],
    'unknown' => 'value',
], 42);

assert_same(
    ['color' => ['red', 'blue'], 'brand' => 'acme'],
    $result,
    'keeps mapped scalar filters and ignores nested or non-scalar input'
);

assert_same(
    [],
    $reflection->invoke($handler, ['color' => ['red']], 0),
    'rejects filters when no valid category is supplied'
);

assert_same(
    [],
    $reflection->invoke($handler, ['color' => ['red']], 999),
    'rejects filters for categories without mapped attributes'
);

assert_same(
    [],
    $reflection->invoke($handler, 'not-an-array', 42),
    'rejects non-array filter payloads'
);

echo "\nAll AJAX filter input tests passed.\n";
