<?php
/**
 * Regression tests for WooCommerce tax_query composition.
 *
 * Run with: php tests/test-query-composition.php
 */

define('ABSPATH', dirname(__DIR__) . '/');

$GLOBALS['polycor_test_is_admin'] = false;
$GLOBALS['polycor_test_is_product_category'] = true;
$GLOBALS['polycor_test_queried_object_id'] = 42;
$GLOBALS['polycor_test_taxonomies'] = ['pa_color', 'pa_brand'];

function add_action($hook, $callback, $priority = 10) {}
function wp_unslash($value) { return is_string($value) ? stripslashes($value) : $value; }
function is_admin() { return $GLOBALS['polycor_test_is_admin']; }
function is_product_category() { return $GLOBALS['polycor_test_is_product_category']; }
function get_queried_object_id() { return $GLOBALS['polycor_test_queried_object_id']; }
function taxonomy_exists($taxonomy) {
    return in_array($taxonomy, $GLOBALS['polycor_test_taxonomies'], true);
}
function sanitize_title($value) {
    return strtolower(trim((string) $value));
}

class PolyCor_Test_Category_Mapper {
    public function get_allowed_attribute_slugs($category_id) {
        return ['color', 'brand', 'retired'];
    }
}

class PolyCor_Test_WC_Query {
    public function get_tax_query() {
        return [
            'relation' => 'AND',
            [
                'taxonomy' => 'product_visibility',
                'field' => 'term_taxonomy_id',
                'terms' => [7],
                'operator' => 'NOT IN',
            ],
        ];
    }

    public function get_meta_query() {
        return ['relation' => 'AND'];
    }
}

function WC() {
    return (object) ['query' => new PolyCor_Test_WC_Query()];
}

class PolyCor_Test_WP_Query {
    public $values = [];
    public $main = true;

    public function __construct($values = [], $main = true) {
        $this->values = $values;
        $this->main = $main;
    }

    public function is_main_query() {
        return $this->main;
    }

    public function get($key) {
        return $this->values[$key] ?? null;
    }

    public function set($key, $value) {
        $this->values[$key] = $value;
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

require_once dirname(__DIR__) . '/includes/class-polycor-dynamic-filters.php';

$reflection = new ReflectionClass('PolyCor_Dynamic_Filters');
$filters = $reflection->newInstanceWithoutConstructor();
$mapper = $reflection->getProperty('mapper');
$mapper->setAccessible(true);
$mapper->setValue($filters, new PolyCor_Test_Category_Mapper());

$_GET = ['filter_color' => 'red', 'filter_brand' => 'acme'];

$original = [
    'relation' => 'OR',
    [
        'taxonomy' => 'product_cat',
        'field' => 'term_id',
        'terms' => [42],
    ],
    [
        'taxonomy' => 'product_tag',
        'field' => 'slug',
        'terms' => ['featured'],
    ],
];

$query = new PolyCor_Test_WP_Query([
    'tax_query' => $original,
    'meta_query' => ['relation' => 'OR', ['key' => '_custom', 'value' => 'yes']],
]);
$filters->modify_wc_query($query);

$actual = $query->get('tax_query');
assert_same('AND', $actual['relation'], 'combines existing constraints and plugin filters with AND');
assert_same($original, $actual[0], 'preserves the original nested OR tax_query unchanged');
assert_same('pa_color', $actual[1]['taxonomy'], 'adds the first allowed attribute taxonomy');
assert_same(['red'], $actual[1]['terms'], 'uses sanitized URL terms for the first attribute');
assert_same('pa_brand', $actual[2]['taxonomy'], 'adds the second allowed attribute taxonomy');
assert_same(['acme'], $actual[2]['terms'], 'uses sanitized URL terms for the second attribute');
assert_same(
    ['relation' => 'OR', ['key' => '_custom', 'value' => 'yes']],
    $query->get('meta_query'),
    'does not overwrite an existing meta_query'
);

$query = new PolyCor_Test_WP_Query();
$filters->modify_wc_query($query);
$actual = $query->get('tax_query');
assert_same('AND', $actual['relation'], 'creates an AND group when WooCommerce provides the base query');
assert_same('product_visibility', $actual[0][0]['taxonomy'], 'retains WooCommerce visibility constraints');
assert_same('pa_color', $actual[1]['taxonomy'], 'appends plugin filters after the WooCommerce query');

$_GET = ['filter_retired' => 'old-term'];
$query = new PolyCor_Test_WP_Query(['tax_query' => $original]);
$filters->modify_wc_query($query);
assert_same($original, $query->get('tax_query'), 'does not modify the query when mapped taxonomies no longer exist');

$_GET = ['filter_color' => 'red'];
$GLOBALS['polycor_test_is_admin'] = true;
$query = new PolyCor_Test_WP_Query(['tax_query' => $original]);
$filters->modify_wc_query($query);
assert_same($original, $query->get('tax_query'), 'does not modify administrative queries');
$GLOBALS['polycor_test_is_admin'] = false;

$query = new PolyCor_Test_WP_Query(['tax_query' => $original], false);
$filters->modify_wc_query($query);
assert_same($original, $query->get('tax_query'), 'does not modify secondary queries');

$GLOBALS['polycor_test_is_product_category'] = false;
$query = new PolyCor_Test_WP_Query(['tax_query' => $original]);
$filters->modify_wc_query($query);
assert_same($original, $query->get('tax_query'), 'does not modify queries outside product category archives');

echo "\nAll query composition tests passed.\n";
