<?php
/**
 * Regression tests for batched product attribute counts.
 *
 * Run with: php tests/test-attribute-count-batching.php
 */

define('ABSPATH', dirname(__DIR__) . '/');
define('HOUR_IN_SECONDS', 3600);

$GLOBALS['polycor_test_terms'] = [];
$GLOBALS['polycor_test_transients'] = [];
$GLOBALS['polycor_test_product_pages'] = [];
$GLOBALS['polycor_test_product_queries'] = [];
$GLOBALS['polycor_test_term_batches'] = [];
$GLOBALS['polycor_test_fail_product_query'] = false;
$GLOBALS['polycor_test_fail_term_query'] = false;

function add_action($hook, $callback, $priority = 10, $accepted_args = 1) {
    // Hook registration is covered independently by the cache invalidation suite.
}
function get_option($name, $default = false) {
    return $default;
}
function sanitize_key($value) {
    return preg_replace('/[^a-z0-9_\\-]/', '', strtolower((string) $value));
}
function absint($value) {
    return abs((int) $value);
}
function sanitize_title($value) {
    return strtolower(trim((string) $value));
}
function taxonomy_exists($taxonomy) {
    return $taxonomy === 'pa_color';
}
function get_transient($key) {
    return $GLOBALS['polycor_test_transients'][$key] ?? false;
}
function set_transient($key, $value, $expiration) {
    $GLOBALS['polycor_test_transients'][$key] = $value;
    return true;
}
function get_terms($taxonomy, $args = []) {
    return $GLOBALS['polycor_test_terms'];
}
class PolyCor_Test_WP_Error {}

function is_wp_error($value) {
    return $value instanceof PolyCor_Test_WP_Error;
}
function WC() {
    return (object) [
        'query' => new class {
            public function get_meta_query() {
                return [
                    'relation' => 'AND',
                    ['key' => '_stock_status', 'value' => 'instock'],
                ];
            }
            public function get_tax_query() {
                return [
                    'relation' => 'AND',
                    [
                        'taxonomy' => 'product_visibility',
                        'field' => 'term_taxonomy_id',
                        'terms' => [99],
                        'operator' => 'NOT IN',
                    ],
                ];
            }
        },
    ];
}
function wc_get_products($args) {
    $GLOBALS['polycor_test_product_queries'][] = $args;

    if ($GLOBALS['polycor_test_fail_product_query']) {
        return new PolyCor_Test_WP_Error();
    }
    $page = (int) $args['page'];
    $ids = $GLOBALS['polycor_test_product_pages'][$page] ?? [];

    return (object) [
        'products' => $ids,
        'total' => 202,
        'max_num_pages' => 2,
    ];
}
function wp_get_object_terms($product_ids, $taxonomy, $args = []) {
    $GLOBALS['polycor_test_term_batches'][] = $product_ids;

    if ($GLOBALS['polycor_test_fail_term_query']) {
        return new PolyCor_Test_WP_Error();
    }
    $relationships = [];

    foreach ($GLOBALS['polycor_test_terms_by_product'] as $product_id => $term_ids) {
        if (!in_array($product_id, $product_ids, true)) {
            continue;
        }

        foreach ($term_ids as $term_id) {
            $relationships[] = (object) [
                'term_id' => $term_id,
                'object_id' => $product_id,
            ];
        }
    }

    return $relationships;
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

require_once dirname(__DIR__) . '/includes/class-polycor-attribute-manager.php';

$GLOBALS['polycor_test_terms'] = [
    (object) ['term_id' => 10, 'slug' => 'red', 'name' => 'Red', 'count' => 999],
    (object) ['term_id' => 20, 'slug' => 'blue', 'name' => 'Blue', 'count' => 999],
];

$GLOBALS['polycor_test_product_pages'] = [
    1 => range(1, 200),
    2 => [201, 202],
];

$GLOBALS['polycor_test_terms_by_product'] = [
    1 => [10, 10], // Duplicate relation in the same batch must count once.
    2 => [10, 20],
    201 => [10],
    202 => [20],
];

$manager = new PolyCor_Attribute_Manager();
$terms = $manager->get_attribute_terms_with_count('color', 42);

assert_same([10, 20], array_map(static function ($term) { return $term->term_id; }, $terms), 'returns only terms found in the category');
assert_same([3, 2], array_map(static function ($term) { return $term->count; }, $terms), 'counts unique product-term relationships across batches');
assert_same(2, count($GLOBALS['polycor_test_product_queries']), 'requests each product page separately');
assert_same(2, count($GLOBALS['polycor_test_term_batches']), 'fetches term relationships once per product batch');
assert_same(200, $GLOBALS['polycor_test_product_queries'][0]['limit'], 'caps each product query at 200 IDs');
assert_same(2, $GLOBALS['polycor_test_product_queries'][1]['page'], 'advances to the second product page');
assert_same(true, $GLOBALS['polycor_test_product_queries'][0]['paginate'], 'uses WooCommerce paginated results');
assert_same('ids', $GLOBALS['polycor_test_product_queries'][0]['return'], 'requests product IDs rather than product objects');
assert_same('ID', $GLOBALS['polycor_test_product_queries'][0]['orderby'], 'uses stable ID ordering between pages');
assert_same('ASC', $GLOBALS['polycor_test_product_queries'][0]['order'], 'uses ascending ID ordering');
assert_same('publish', $GLOBALS['polycor_test_product_queries'][0]['status'], 'preserves the published-product constraint');
assert_same('product_visibility', $GLOBALS['polycor_test_product_queries'][0]['tax_query'][0]['taxonomy'], 'preserves WooCommerce catalog visibility constraints');
assert_same(99, $GLOBALS['polycor_test_product_queries'][0]['tax_query'][0]['terms'][0], 'excludes products hidden from the catalog');
assert_same(42, $GLOBALS['polycor_test_product_queries'][0]['tax_query'][1]['terms'][0], 'preserves the category constraint');
assert_same(true, $GLOBALS['polycor_test_product_queries'][0]['tax_query'][1]['include_children'], 'includes products assigned to descendant categories');
assert_same(
    WC()->query->get_meta_query(),
    $GLOBALS['polycor_test_product_queries'][0]['meta_query'],
    'preserves WooCommerce stock meta constraints'
);

// A second call must use the transient without issuing more product queries.
$cached_terms = $manager->get_attribute_terms_with_count('color', 42);
assert_same(2, count($GLOBALS['polycor_test_product_queries']), 'reuses the cached result on subsequent calls');
assert_same([3, 2], array_map(static function ($term) { return $term->count; }, $cached_terms), 'returns the cached term counts');

// Empty catalogs are valid results and can be cached.
$GLOBALS['polycor_test_product_pages'] = [];
$empty_terms = $manager->get_attribute_terms_with_count('color', 43);
assert_same([], $empty_terms, 'returns an empty result when the category has no matching products');
assert_same([], get_transient('polycor_attr_color_cat_43_1'), 'caches a valid empty result');

// Query failures must not be cached as if they were a valid empty catalog.
$GLOBALS['polycor_test_fail_product_query'] = true;
$product_error_result = $manager->get_attribute_terms_with_count('color', 44);
assert_same([], $product_error_result, 'returns safely when WooCommerce product pagination fails');
assert_same(false, get_transient('polycor_attr_color_cat_44_1'), 'does not cache a failed WooCommerce product query');
$GLOBALS['polycor_test_fail_product_query'] = false;

$GLOBALS['polycor_test_product_pages'] = [1 => [301]];
$GLOBALS['polycor_test_fail_term_query'] = true;
$term_error_result = $manager->get_attribute_terms_with_count('color', 45);
assert_same([], $term_error_result, 'returns safely when term relationship retrieval fails');
assert_same(false, get_transient('polycor_attr_color_cat_45_1'), 'does not cache a failed term relationship query');


echo "\nAll batched attribute count tests passed.\n";
