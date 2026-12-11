<?php
/**
 * Regression tests for category mapping assignment validation.
 *
 * Run with: php tests/test-category-mapping-assignment.php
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
        'count' => 3,
        'parent' => 0,
    ];
}

function wc_attribute_taxonomy_id_by_name($slug) {
    $attributes = ['color' => 4, 'size' => 8];
    return $attributes[$slug] ?? 0;
}

function wc_get_attribute($attribute_id) {
    $attributes = [
        4 => (object) ['id' => 4, 'name' => 'Color'],
        8 => (object) ['id' => 8, 'name' => 'Size'],
    ];

    return $attributes[$attribute_id] ?? false;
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

class Polycor_Assignment_Test_DB {
    public $calls = [];

    public function replace_mappings_for_category($category_id, $mappings) {
        $this->calls[] = [
            'category_id' => $category_id,
            'mappings' => $mappings,
        ];

        return true;
    }
}

$db = new Polycor_Assignment_Test_DB();
$mapper = new PolyCor_Category_Mapper($db);

assert_same(false, $mapper->assign_attributes_to_category(999, ['color']), 'rejects a category that no longer exists');
assert_same([], $db->calls, 'does not replace mappings for a missing category');

assert_same(false, $mapper->assign_attributes_to_category(12, ['color', ['size']]), 'rejects non-scalar attribute input');
assert_same([], $db->calls, 'does not write when an attribute value is malformed');

assert_same(false, $mapper->assign_attributes_to_category(12, ['color', 'unknown']), 'rejects the complete set when one attribute is invalid');
assert_same([], $db->calls, 'preserves existing mappings when any selected attribute is invalid');

assert_same(true, $mapper->assign_attributes_to_category(12, ['color', 'size', 'color']), 'accepts a valid set and removes duplicate slugs');
assert_same(1, count($db->calls), 'writes only after the full set has been validated');
assert_same(12, $db->calls[0]['category_id'], 'writes against the validated category');
assert_same([
    ['attribute_id' => 4, 'attribute_slug' => 'color', 'display_order' => 0],
    ['attribute_id' => 8, 'attribute_slug' => 'size', 'display_order' => 1],
], $db->calls[0]['mappings'], 'preserves selection order with contiguous display positions');

echo "\nAll category mapping assignment tests passed.\n";
