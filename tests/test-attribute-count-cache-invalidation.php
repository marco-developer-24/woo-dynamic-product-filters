<?php
/**
 * Regression tests for attribute-count cache invalidation.
 *
 * Run with: php tests/test-attribute-count-cache-invalidation.php
 */

define('ABSPATH', dirname(__DIR__) . '/');
define('HOUR_IN_SECONDS', 3600);

$GLOBALS['polycor_test_hooks'] = [];
$GLOBALS['polycor_test_options'] = ['polycor_attr_count_cache_version' => 'initial'];
$GLOBALS['polycor_test_uuid'] = 0;

function add_action($hook, $callback, $priority = 10, $accepted_args = 1) {
    $GLOBALS['polycor_test_hooks'][$hook][] = [
        'callback' => $callback,
        'accepted_args' => $accepted_args,
    ];
}
function wp_generate_uuid4() {
    $GLOBALS['polycor_test_uuid']++;
    return 'version-' . $GLOBALS['polycor_test_uuid'];
}
function update_option($name, $value, $autoload = null) {
    $GLOBALS['polycor_test_options'][$name] = $value;
    return true;
}
function get_option($name, $default = false) {
    return $GLOBALS['polycor_test_options'][$name] ?? $default;
}
function sanitize_title($value) {
    return strtolower(trim((string) $value));
}
function sanitize_key($value) {
    return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $value));
}
function taxonomy_exists($taxonomy) {
    return $taxonomy === 'pa_color';
}
function get_transient($key) {
    return false;
}
function get_terms($taxonomy, $args = []) {
    return [(object) ['term_id' => 10, 'slug' => 'red', 'name' => 'Red', 'count' => 1]];
}
function WC() {
    return (object) [
        'query' => new class {
            public function get_meta_query() {
                return [];
            }
            public function get_tax_query() {
                return ['relation' => 'AND'];
            }
        },
    ];
}
function wc_get_products($args) {
    return (object) ['products' => [], 'max_num_pages' => 1];
}
function is_wp_error($value) {
    return false;
}
function get_post_type($post_id) {
    return $GLOBALS['polycor_test_post_types'][$post_id] ?? null;
}
function absint($value) {
    return abs((int) $value);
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

$manager = new PolyCor_Attribute_Manager();

assert_same(
    ['save_post_product', 'deleted_post', 'woocommerce_product_set_stock_status', 'set_object_terms', 'created_term', 'edited_term', 'delete_term'],
    array_keys($GLOBALS['polycor_test_hooks']),
    'registers hooks for product and taxonomy mutations'
);
assert_same(2, $GLOBALS['polycor_test_hooks']['deleted_post'][0]['accepted_args'], 'receives the deleted product object for post-type validation');
assert_same(6, $GLOBALS['polycor_test_hooks']['set_object_terms'][0]['accepted_args'], 'receives all relationship hook arguments');
assert_same(3, $GLOBALS['polycor_test_hooks']['created_term'][0]['accepted_args'], 'receives taxonomy context when terms are created');
assert_same(3, $GLOBALS['polycor_test_hooks']['edited_term'][0]['accepted_args'], 'receives taxonomy context when terms are edited');
assert_same(3, $GLOBALS['polycor_test_hooks']['delete_term'][0]['accepted_args'], 'receives only the term context used by the deletion callback');

// Product save and stock changes advance the cache namespace.
$manager->invalidate_attribute_count_cache();
assert_same('version-1', get_option('polycor_attr_count_cache_version'), 'changes the cache version after a product mutation');

// Non-product objects and unrelated taxonomies must not invalidate counts.
$GLOBALS['polycor_test_post_types'][99] = 'page';
$manager->maybe_invalidate_attribute_count_cache(99, [], [], 'product_cat');
assert_same('version-1', get_option('polycor_attr_count_cache_version'), 'ignores category relationships on non-product objects');
$GLOBALS['polycor_test_post_types'][100] = 'product';
$manager->maybe_invalidate_attribute_count_cache(100, [], [], 'post_tag');
assert_same('version-1', get_option('polycor_attr_count_cache_version'), 'ignores unrelated product taxonomies');

// Product category and attribute relationships invalidate all count variants.
$manager->maybe_invalidate_attribute_count_cache(100, [], [], 'product_cat');
assert_same('version-2', get_option('polycor_attr_count_cache_version'), 'invalidates after product category relationships change');
$manager->maybe_invalidate_attribute_count_cache(100, [], [], 'pa_color');
assert_same('version-3', get_option('polycor_attr_count_cache_version'), 'invalidates after product attribute relationships change');
$manager->maybe_invalidate_attribute_count_cache(100, [], [], 'product_visibility');
assert_same('version-4', get_option('polycor_attr_count_cache_version'), 'invalidates after catalog visibility changes');

// Product category and attribute term edits also invalidate counts.
$manager->maybe_invalidate_attribute_count_for_term(10, 10, 'product_cat');
assert_same('version-5', get_option('polycor_attr_count_cache_version'), 'invalidates after a product category term changes');
$manager->maybe_invalidate_attribute_count_for_term(11, 11, 'pa_color');
assert_same('version-6', get_option('polycor_attr_count_cache_version'), 'invalidates after an attribute term changes');
$manager->maybe_invalidate_attribute_count_for_term(12, 12, 'product_visibility');
assert_same('version-7', get_option('polycor_attr_count_cache_version'), 'invalidates after catalog visibility terms change');

// Deleted products only invalidate when the deleted object was a product.
$manager->invalidate_attribute_count_cache_for_deleted_post(100, (object) ['post_type' => 'product']);
assert_same('version-8', get_option('polycor_attr_count_cache_version'), 'invalidates after a product is deleted');
$manager->invalidate_attribute_count_cache_for_deleted_post(99, (object) ['post_type' => 'page']);
assert_same('version-8', get_option('polycor_attr_count_cache_version'), 'does not invalidate after a page is deleted');

echo "\nAll cache invalidation tests passed.\n";
