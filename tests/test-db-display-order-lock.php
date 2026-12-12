<?php
/**
 * Regression tests for category-scoped display-order locking.
 *
 * Run with: php tests/test-db-display-order-lock.php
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

class Polycor_Display_Order_Test_WPDB {
    public $prefix = 'wp_';
    public $engine = 'InnoDB';
    public $lock_result = '1';
    public $current_ids = [11, 12];
    public $update_result = 1;
    public $fail_start = false;
    public $fail_commit = false;
    public $queries = [];
    public $lock_calls = [];
    public $release_calls = [];
    public $updates = [];

    public function prepare($query, ...$args) {
        foreach ($args as $value) {
            $replacement = is_int($value) ? (string) $value : "'" . addslashes((string) $value) . "'";
            $query = preg_replace('/%[ds]/', $replacement, $query, 1);
        }
        return $query;
    }

    public function get_row($query, $format = null) {
        return ['Engine' => $this->engine];
    }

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
        if ($query === 'START TRANSACTION' && $this->fail_start) return false;
        if ($query === 'COMMIT' && $this->fail_commit) return false;
        return 1;
    }

    public function get_col($query) {
        return $this->current_ids;
    }

    public function update($table, $data, $where, $data_format, $where_format) {
        $this->updates[] = [$data, $where];
        return $this->update_result;
    }
}

require_once dirname(__DIR__) . '/includes/class-polycor-db.php';

$wpdb = new Polycor_Display_Order_Test_WPDB();
$GLOBALS['wpdb'] = $wpdb;
$db = new PolyCor_DB();

assert_same(true, $db->update_display_order([11 => 1, 12 => 0], 7), 'persists a valid category reorder');
assert_same(1, count($wpdb->lock_calls), 'acquires the category-scoped advisory lock');
assert_same(1, count($wpdb->release_calls), 'releases the advisory lock after commit');
assert_same(['START TRANSACTION', 'COMMIT'], $wpdb->queries, 'wraps reorder writes in a transaction');
assert_same(2, count($wpdb->updates), 'updates every submitted mapping');

$wpdb->queries = [];
$wpdb->lock_calls = [];
$wpdb->release_calls = [];
$wpdb->updates = [];
$wpdb->lock_result = '0';
assert_same(false, $db->update_display_order([11 => 1, 12 => 0], 7), 'rejects advisory lock timeout');
assert_same([], $wpdb->queries, 'does not start a transaction without the lock');
assert_same([], $wpdb->updates, 'does not write when the lock is unavailable');
assert_same([], $wpdb->release_calls, 'does not release a lock it did not acquire');

$wpdb->lock_result = '1';
$wpdb->queries = [];
$wpdb->release_calls = [];
$wpdb->current_ids = [11, 12, 13];
assert_same(false, $db->update_display_order([11 => 1, 12 => 0], 7), 'rejects a stale incomplete mapping set');
assert_same(['START TRANSACTION', 'ROLLBACK'], $wpdb->queries, 'rolls back a stale reorder payload');
assert_same(1, count($wpdb->release_calls), 'releases the lock after stale payload rejection');

$wpdb->current_ids = [11, 12];
$wpdb->queries = [];
$wpdb->release_calls = [];
$wpdb->updates = [];
$wpdb->update_result = false;
assert_same(false, $db->update_display_order([11 => 1, 12 => 0], 7), 'reports a failed mapping update');
assert_same(['START TRANSACTION', 'ROLLBACK'], $wpdb->queries, 'rolls back partial reorder writes');
assert_same(1, count($wpdb->release_calls), 'releases the lock after update failure');

$wpdb->update_result = 1;
$wpdb->queries = [];
$wpdb->release_calls = [];
$wpdb->fail_commit = true;
assert_same(false, $db->update_display_order([11 => 1, 12 => 0], 7), 'reports commit failure');
assert_same(['START TRANSACTION', 'COMMIT', 'ROLLBACK'], $wpdb->queries, 'attempts rollback after commit failure');
assert_same(1, count($wpdb->release_calls), 'releases the lock after commit failure');

$wpdb->fail_commit = false;
$wpdb->queries = [];
$wpdb->release_calls = [];
$wpdb->engine = 'MyISAM';
assert_same(false, $db->update_display_order([11 => 1, 12 => 0], 7), 'rejects non-transactional table engines');
assert_same([], $wpdb->queries, 'does not start a transaction on a non-InnoDB table');

echo "\nAll display-order lock tests passed.\n";
