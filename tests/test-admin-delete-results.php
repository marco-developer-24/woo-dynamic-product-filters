<?php
/**
 * Regression tests for mapping deletion result semantics.
 *
 * Run with: php tests/test-admin-delete-results.php
 */

define('ABSPATH', dirname(__DIR__) . '/');
define('ARRAY_A', 'ARRAY_A');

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

class Polycor_Delete_Test_WPDB {
    public $prefix = 'wp_';
    public $delete_result = 1;
    public $delete_calls = [];

    public function delete($table, $where, $format) {
        $this->delete_calls[] = ['table' => $table, 'where' => $where, 'format' => $format];
        return $this->delete_result;
    }
}

require_once dirname(__DIR__) . '/includes/class-polycor-db.php';

$wpdb = new Polycor_Delete_Test_WPDB();
$GLOBALS['wpdb'] = $wpdb;
$db = new PolyCor_DB();

assert_same(1, $db->delete_mapping(7), 'returns the number of rows deleted for a mapping');
assert_same(['id' => 7], $wpdb->delete_calls[0]['where'], 'deletes by mapping ID');

$wpdb->delete_result = 0;
assert_same(0, $db->delete_mapping(7), 'preserves zero rows affected for a missing mapping');

$wpdb->delete_result = false;
assert_same(false, $db->delete_mapping(7), 'preserves database errors for a mapping');

$call_count = count($wpdb->delete_calls);
assert_same(false, $db->delete_mapping(0), 'rejects an invalid mapping ID');
assert_same($call_count, count($wpdb->delete_calls), 'does not query the database for an invalid mapping ID');

$wpdb->delete_result = 3;
assert_same(3, $db->delete_mappings_by_category(12), 'returns the number of mappings deleted for a category');
assert_same(['category_id' => 12], $wpdb->delete_calls[3]['where'], 'deletes by category ID');

$wpdb->delete_result = 0;
assert_same(0, $db->delete_mappings_by_category(12), 'preserves zero rows affected for an empty category');

$wpdb->delete_result = false;
assert_same(false, $db->delete_mappings_by_category(12), 'preserves category deletion database errors');

$call_count = count($wpdb->delete_calls);
assert_same(false, $db->delete_mappings_by_category(0), 'rejects an invalid category ID');
assert_same($call_count, count($wpdb->delete_calls), 'does not query the database for an invalid category ID');

echo "\nAll admin delete result tests passed.\n";
