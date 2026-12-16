<?php
/**
 * Regression tests for category mapping replacement locking.
 *
 * Run with: php tests/test-db-replace-lock.php
 */

define('ABSPATH', dirname(__DIR__) . '/');
define('ARRAY_A', 'ARRAY_A');

function absint($value) { return abs((int) $value); }
function sanitize_title($value) { return strtolower(trim((string) $value, '-')); }

function assert_same($expected, $actual, $message) {
    if ($expected !== $actual) {
        fwrite(STDERR, "FAIL: {$message}\n");
        fwrite(STDERR, 'Expected: ' . var_export($expected, true) . "\n");
        fwrite(STDERR, 'Actual:   ' . var_export($actual, true) . "\n");
        exit(1);
    }
    echo "PASS: {$message}\n";
}

class Polycor_Replace_Lock_Test_WPDB {
    public $prefix = 'wp_';
    public $last_error = '';
    public $insert_id = 1;
    public $lock_result = '1';
    public $fail_delete = false;
    public $fail_insert = false;
    public $fail_commit = false;
    public $throw_insert = false;
    public $queries = [];
    public $lock_calls = [];
    public $release_calls = [];
    public $inserts = [];

    public function prepare($query, ...$args) {
        foreach ($args as $value) {
            $replacement = is_int($value) ? (string) $value : "'" . addslashes((string) $value) . "'";
            $query = preg_replace('/%[ds]/', $replacement, $query, 1);
        }
        return $query;
    }

    public function get_row($query, $format = null) { return ['Engine' => 'InnoDB']; }

    public function get_var($query) {
        if (strpos($query, 'GET_LOCK') !== false) {
            $this->lock_calls[] = $query;
            return $this->lock_result;
        }
        if (strpos($query, 'RELEASE_LOCK') !== false) {
            $this->release_calls[] = $query;
            return 1;
        }
        return null;
    }

    public function query($query) {
        $this->queries[] = $query;
        if ($query === 'COMMIT' && $this->fail_commit) return false;
        return 1;
    }

    public function delete($table, $where, $format) {
        return $this->fail_delete ? false : 2;
    }

    public function insert($table, $data, $format) {
        $this->inserts[] = $data;
        if ($this->throw_insert) {
            throw new RuntimeException('Simulated insert exception');
        }
        return $this->fail_insert ? false : 1;
    }
}

require_once dirname(__DIR__) . '/includes/class-polycor-db.php';

$wpdb = new Polycor_Replace_Lock_Test_WPDB();
$GLOBALS['wpdb'] = $wpdb;
$db = new PolyCor_DB();
$mappings = [
    ['attribute_id' => 4, 'attribute_slug' => 'color', 'display_order' => 0],
    ['attribute_id' => 8, 'attribute_slug' => 'size', 'display_order' => 1],
];

assert_same(true, $db->replace_mappings_for_category(12, $mappings), 'replaces a category mapping set');
assert_same(1, count($wpdb->lock_calls), 'acquires one category-scoped advisory lock');
assert_same(1, count($wpdb->release_calls), 'releases the advisory lock after commit');

$wpdb->release_calls = [];
$wpdb->queries = [];
$wpdb->fail_insert = true;
assert_same(false, $db->replace_mappings_for_category(12, $mappings), 'reports insertion failure');
assert_same(['START TRANSACTION', 'ROLLBACK'], $wpdb->queries, 'rolls back failed replacement');
assert_same(1, count($wpdb->release_calls), 'releases the lock after rollback');

$wpdb->queries = [];
$wpdb->release_calls = [];
$wpdb->fail_insert = false;
$wpdb->lock_result = '0';
assert_same(false, $db->replace_mappings_for_category(12, $mappings), 'rejects a lock timeout');
assert_same([], $wpdb->queries, 'does not start a transaction when the lock is unavailable');
assert_same(0, count($wpdb->release_calls), 'does not release a lock it did not acquire');

$wpdb->queries = [];
$wpdb->release_calls = [];
$wpdb->lock_result = '1';
$wpdb->throw_insert = true;
$exception_caught = false;
try {
    $db->replace_mappings_for_category(12, $mappings);
} catch (RuntimeException $exception) {
    $exception_caught = true;
}
assert_same(true, $exception_caught, 'propagates unexpected insert exceptions');
assert_same(['START TRANSACTION', 'ROLLBACK'], $wpdb->queries, 'rolls back the transaction after an insert exception');
assert_same(1, count($wpdb->release_calls), 'releases the advisory lock after an insert exception');

echo "\nAll category replacement lock tests passed.\n";
