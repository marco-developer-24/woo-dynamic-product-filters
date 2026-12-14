<?php
/**
 * Regression tests for atomic, category-scoped admin attribute ordering.
 *
 * Run with: php tests/test-admin-order-persistence.php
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

class Polycor_Test_WPDB {
    public $prefix = 'wp_';
    public $category_ids = [10, 11];
    public $fail_update_id = 0;
    public $fail_commit = false;
    public $queries = [];
    public $updates = [];
    public $lock_queries = [];

    public function prepare($query, ...$args) {
        foreach ($args as $value) {
            $replacement = is_int($value) ? (string) $value : "'" . addslashes((string) $value) . "'";
            $query = preg_replace('/%[ds]/', $replacement, $query, 1);
        }
        return $query;
    }

    public function get_var($query) {
        if (strpos($query, 'GET_LOCK') !== false) {
            $this->lock_queries[] = $query;
            return '1';
        }
        if (strpos($query, 'RELEASE_LOCK') !== false) {
            return 1;
        }
        return null;
    }

    public function get_row($query, $format = null) {
        return ['Engine' => 'InnoDB'];
    }

    public function get_col($query) {
        $this->lock_queries[] = $query;
        return $this->category_ids;
    }

    public function query($query) {
        $this->queries[] = $query;
        if ($query === 'COMMIT' && $this->fail_commit) {
            return false;
        }
        return 1;
    }

    public function update($table, $data, $where, $data_format, $where_format) {
        $this->updates[] = ['data' => $data, 'where' => $where];
        return (int) $where['id'] === $this->fail_update_id ? false : 1;
    }
}

require_once dirname(__DIR__) . '/includes/class-polycor-db.php';

$wpdb = new Polycor_Test_WPDB();
$GLOBALS['wpdb'] = $wpdb;
$db = new PolyCor_DB();

assert_same(true, $db->update_display_order([10 => 1, 11 => 0], 5), 'persists a complete category order');
assert_same(['START TRANSACTION', 'COMMIT'], $wpdb->queries, 'commits successful reorders atomically');
assert_same(2, count($wpdb->updates), 'updates each mapping in the submitted category');
assert_same(true, strpos($wpdb->lock_queries[0], 'GET_LOCK') !== false, 'acquires the category advisory lock before reordering');
assert_same(true, strpos($wpdb->queries[0], 'START TRANSACTION') !== false, 'starts a transaction after acquiring the advisory lock');

$wpdb->queries = [];
$wpdb->updates = [];
assert_same(false, $db->update_display_order([10 => 0, 99 => 1], 5), 'rejects mapping IDs outside the category mapping set');
assert_same(['START TRANSACTION', 'ROLLBACK'], $wpdb->queries, 'rolls back when the locked mapping set does not match the request');

assert_same(false, $db->update_display_order([10 => 0], 5), 'rejects incomplete mapping sets');
assert_same(false, $db->update_display_order([10 => 0, 11 => 0], 5), 'rejects duplicate display positions');
assert_same(false, $db->update_display_order([10 => 0, 11 => 2], 5), 'rejects gaps in display positions');

$wpdb->fail_update_id = 11;
$wpdb->queries = [];
$wpdb->updates = [];
assert_same(false, $db->update_display_order([10 => 1, 11 => 0], 5), 'reports an update failure');
assert_same(['START TRANSACTION', 'ROLLBACK'], $wpdb->queries, 'rolls back partial reorder writes');

$wpdb->fail_update_id = 0;
$wpdb->fail_commit = true;
$wpdb->queries = [];
assert_same(false, $db->update_display_order([10 => 1, 11 => 0], 5), 'reports a commit failure');
assert_same(['START TRANSACTION', 'COMMIT', 'ROLLBACK'], $wpdb->queries, 'attempts rollback when commit fails');

echo "\nAll admin order persistence tests passed.\n";
