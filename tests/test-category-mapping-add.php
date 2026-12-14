<?php
/**
 * Regression tests for individual category attribute assignment.
 *
 * Run with: php tests/test-category-mapping-add.php
 */

define('ABSPATH', dirname(__DIR__) . '/');

function absint($value) {
    return abs((int) $value);
}

function sanitize_title($value) {
    return strtolower(trim(preg_replace('/[^a-zA-Z0-9_-]+/', '-', (string) $value), '-'));
}

function is_wp_error($value) {
    return false;
}

function get_term($term_id, $taxonomy) {
    if ((int) $term_id !== 12 || $taxonomy !== 'product_cat') {
        return false;
    }

    return (object) [
        'term_id' => 12,
        'name' => 'Shoes',
        'slug' => 'shoes',
        'description' => '',
        'count' => 1,
        'parent' => 0,
    ];
}

function wc_attribute_taxonomy_id_by_name($slug) {
    return $slug === 'color' ? 4 : 0;
}

function wc_get_attribute($attribute_id) {
    return (int) $attribute_id === 4 ? (object) ['id' => 4, 'name' => 'Color'] : false;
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

require_once dirname(__DIR__) . '/includes/class-polycor-category-mapper.php';

class Polycor_Add_Mapping_Test_DB {
    public $mappings = [];
    public $insert_calls = [];
    public $insert_result = 25;

    public function get_mappings_by_category($category_id, $active_only = true) {
        return $this->mappings;
    }

    public function insert_mapping_at_next_order($category_id, $attribute_id, $slug) {
        $max_order = -1;
        foreach ($this->mappings as $mapping) {
            $max_order = max($max_order, absint($mapping['display_order'] ?? 0));
        }

        $order = $max_order + 1;
        $this->insert_calls[] = compact('category_id', 'attribute_id', 'slug', 'order');
        return $this->insert_result;
    }
}

$db = new Polycor_Add_Mapping_Test_DB();
$mapper = new PolyCor_Category_Mapper($db);

assert_same(false, $mapper->add_attribute_to_category(999, 'color'), 'rejects a category that no longer exists');
assert_same([], $db->insert_calls, 'does not insert for a missing category');

assert_same(false, $mapper->add_attribute_to_category(12, ['color']), 'rejects non-scalar attribute slugs');
assert_same([], $db->insert_calls, 'does not insert malformed attribute input');

assert_same(false, $mapper->add_attribute_to_category(12, 'unknown'), 'rejects an unregistered WooCommerce attribute');
assert_same([], $db->insert_calls, 'does not insert an unknown attribute');

assert_same(25, $mapper->add_attribute_to_category(12, 'color'), 'returns the inserted mapping ID');
assert_same([
    'category_id' => 12,
    'attribute_id' => 4,
    'slug' => 'color',
    'order' => 0,
], $db->insert_calls[0], 'starts a new category order at zero');

$db->mappings = [
    ['display_order' => 0],
    ['display_order' => 2],
];
assert_same(25, $mapper->add_attribute_to_category(12, 'color'), 'delegates duplicate arbitration to the database insert');
assert_same(3, $db->insert_calls[1]['order'], 'appends after the highest existing display position');

$db->insert_result = false;
assert_same(false, $mapper->add_attribute_to_category(12, 'color'), 'propagates a database insert failure');

echo "\nAll category mapping add tests passed.\n";
