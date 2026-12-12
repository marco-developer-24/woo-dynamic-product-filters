<?php
/**
 * Regression tests for individual mapping write coordination.
 *
 * Run with: php tests/test-db-individual-mapping-lock.php
 */

define('ABSPATH', dirname(__DIR__) . '/');
define('ARRAY_A', 'ARRAY_A');

function absint($value) {
    return abs((int) $value);
}

function sanitize_title($value) {
    return strtolower(trim((string) $value, '-'));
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

class Polycor_Individual_Mapping_Test_WPDB {
    public $prefix = 'wp_';
    public $category_id = 9;
    public $engine = 'InnoDB';
    public $lock_result = '1';
    public $update_result = 1;
    public $delete_result = 1;
    public $fail_start = false;
    public $fail_commit = false;
    public $queries = [];
    public $lock_calls = [];
    public $release_calls = [];
    public $updates = [];
    public $deletes = [];

    public function prepare($query, ...$args) {
        foreach ($args as $value) {
            $replacement = is_int($value) ? (string) $value : "'" . addslashes((string) $value) . "'";
            $query = preg_replace('/%[ds]/', $replacement, $query, 1);
        }
        return $query;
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
        if (strpos($query, 'SELECT category_id') !== false) {
            return $this->category_id;
        }
        return null;
    }

    public function get_row($query, $format = null) {
        if (strpos($query, 'SHOW TABLE STATUS') !== false) {
            return ['Engine' => $this->engine];
        }
        if (strpos($query, 'FOR UPDATE') !== false) {
            return ['category_id' => $this->category_id];
        }
        return null;
    }

    public function query($query) {
        $this->queries[] = $query;
        if ($query === 'START TRANSACTION' && $this->fail_start) return false;
        if ($query === 'COMMIT' && $this->fail_commit) return false;
        return 1;
    }

    public function update($table, $data, $where, $data_format, $where_format) {
        $this->updates[] = [$data, $where];
        return $this->update_result;
    }

    public function delete($table, $where, $format) {
        $this->deletes[] = $where;
        return $this->delete_result;
    }
}

require_once dirname(__DIR__) . '/includes/class-polycor-db.php';

$wpdb = new Polycor_Individual_Mapping_Test_WPDB();
$GLOBALS['wpdb'] = $wpdb;
$db = new PolyCor_DB();

assert_same(true, $db->update_mapping(21, ['is_active' => 0]), 'updates an individual mapping');
assert_same(1, count($wpdb->lock_calls), 'acquires the category lock before update');
assert_same(1, count($wpdb->release_calls), 'releases the category lock after update');
assert_same(['START TRANSACTION', 'COMMIT'], $wpdb->queries, 'wraps update in a transaction');

$wpdb->queries = [];
$wpdb->lock_calls = [];
$wpdb->release_calls = [];
$wpdb->updates = [];
$wpdb->lock_result = '0';
assert_same(false, $db->update_mapping(21, ['is_active' => 1]), 'rejects update when lock acquisition times out');
assert_same([], $wpdb->queries, 'does not start a transaction without the lock');
assert_same([], $wpdb->updates, 'does not write without the lock');

$wpdb->lock_result = '1';
$wpdb->queries = [];
$wpdb->lock_calls = [];
$wpdb->release_calls = [];
$wpdb->delete_result = 1;
assert_same(1, $db->delete_mapping(21), 'deletes an individual mapping and preserves affected-row count');
assert_same(1, count($wpdb->lock_calls), 'acquires the category lock before delete');
assert_same(1, count($wpdb->release_calls), 'releases the category lock after delete');
assert_same(['START TRANSACTION', 'COMMIT'], $wpdb->queries, 'wraps delete in a transaction');

$wpdb->queries = [];
$wpdb->release_calls = [];
$wpdb->delete_result = false;
assert_same(false, $db->delete_mapping(21), 'reports an individual delete error');
assert_same(['START TRANSACTION', 'ROLLBACK'], $wpdb->queries, 'rolls back a failed delete');
assert_same(1, count($wpdb->release_calls), 'releases the lock after delete failure');

$wpdb->delete_result = 0;
$wpdb->category_id = 0;
assert_same(0, $db->delete_mapping(21), 'returns zero when the mapping no longer exists');

echo "\nAll individual mapping lock tests passed.\n";
