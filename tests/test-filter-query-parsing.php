<?php
/**
 * Regression tests for URL filter parameter parsing.
 *
 * Run with: php tests/test-filter-query-parsing.php
 */

define('ABSPATH', dirname(__DIR__) . '/');

function add_action($hook, $callback, $priority = 10) {}

function wp_unslash($value) {
    return is_string($value) ? stripslashes($value) : $value;
}

function sanitize_title($value) {
    $value = strtolower(trim((string) $value));
    $value = preg_replace('/[^a-z0-9_\\-]+/', '-', $value);
    return trim($value, '-');
}

require_once dirname(__DIR__) . '/includes/class-polycor-dynamic-filters.php';

class PolyCor_Test_Category_Mapper {
    private $allowed;

    public function __construct($allowed) {
        $this->allowed = $allowed;
    }

    public function get_allowed_attribute_slugs($category_id) {
        return $this->allowed;
    }
}

function assert_same($expected, $actual, $message) {
    if ($expected !== $actual) {
        fwrite(STDERR, "FAIL: {$message}\n");
        fwrite(STDERR, 'Expected: ' . var_export($expected, true) . "\n");
        fwrite(STDERR, 'Actual:   ' . var_export($actual, true) . "\n");
        exit(1);
    }

    echo "PASS: {$message}\n";
}

$reflection = new ReflectionClass('PolyCor_Dynamic_Filters');
$filters = $reflection->newInstanceWithoutConstructor();

$mapper_property = $reflection->getProperty('mapper');
$mapper_property->setAccessible(true);
$mapper_property->setValue($filters, new PolyCor_Test_Category_Mapper([
    'color',
    'brand',
    'size',
    'code',
]));

$parser = $reflection->getMethod('get_url_filters');
$parser->setAccessible(true);

$invalid_args = $reflection->getMethod('get_invalid_filter_query_args');
$invalid_args->setAccessible(true);

$_GET = [
    'filter_color' => ['red', 'blue'],
    'filter_unknown' => 'green',
    'filter_' => 'empty',
    'orderby' => 'price',
];
assert_same(
    ['filter_color', 'filter_unknown', 'filter_'],
    $invalid_args->invoke($filters, ['color']),
    'identifies array-shaped values and unknown or empty filter attributes'
);

$_GET = [
    'filter_filter_color' => 'red',
    'filter_color' => 'blue',
];
assert_same(
    ['filter_filter_color'],
    $invalid_args->invoke($filters, ['color']),
    'extracts the attribute slug from the filter prefix only once'
);

$_GET = ['orderby' => 'price', 'min_price' => '10'];
assert_same(
    [],
    $invalid_args->invoke($filters, []),
    'does not remove unrelated query arguments when no filters are present'
);

$_GET = ['filter_color' => 'red'];
assert_same(
    ['filter_color'],
    $invalid_args->invoke($filters, []),
    'marks filter arguments as invalid when the category has no mapped attributes'
);

$_GET = ['filter_color' => 'red'];
assert_same(
    ['color' => ['red']],
    $parser->invoke($filters, 12),
    'parses a single allowed term'
);

$_GET = [
    'filter_color' => ['red', 'blue'],
    'filter_brand' => ',,,',
    'filter_size' => '0',
    'filter_code' => 'red,blue',
];
assert_same(
    ['filter_color', 'filter_brand'],
    $invalid_args->invoke($filters, ['color', 'brand', 'size', 'code']),
    'removes array-shaped and empty filter values while preserving valid scalar slugs including zero'
);

$_GET = ['filter_color' => 'red, blue,red'];
assert_same(
    ['color' => ['red', 'blue']],
    $parser->invoke($filters, 12),
    'trims, sanitizes, and deduplicates comma-separated terms'
);

$_GET = ['filter_code' => '0'];
assert_same(
    ['code' => ['0']],
    $parser->invoke($filters, 12),
    'preserves the valid zero term slug'
);

$_GET = ['filter_color' => ['red', 'blue']];
assert_same(
    [],
    $parser->invoke($filters, 12),
    'ignores array-shaped query parameters'
);

$_GET = [
    'filter_unknown' => 'red',
    'filter_color' => 'blue',
];
assert_same(
    ['color' => ['blue']],
    $parser->invoke($filters, 12),
    'ignores attributes outside the category allowlist'
);

$_GET = [
    'filter_' => 'red',
    'filter_brand' => ',,,',
    'orderby' => 'price',
    'filter_size' => '',
];
assert_same(
    [],
    $parser->invoke($filters, 12),
    'ignores empty attribute names, empty terms, and unrelated parameters'
);

$_GET = ['filter_color' => 'dark\\ blue'];
assert_same(
    ['color' => ['dark-blue']],
    $parser->invoke($filters, 12),
    'unslashes and sanitizes incoming term values'
);

echo "\nAll URL filter parsing tests passed.\n";
