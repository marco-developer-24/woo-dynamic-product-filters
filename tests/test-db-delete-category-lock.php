<?php
/**
 * Regression tests for category mapping deletion locking.
 *
 * Run with: php tests/test-db-delete-category-lock.php
 */

define('ABSPATH', dirname(__DIR__) . '/');
define('ARRAY_A', 'ARRAY_A');

function absint($value) { return abs((int) $value); }

function assert_same($expected, $actual, $message) {
    if ($expected !== $actual) {
        fwrite(STDERR, "FAIL: {$message}\n");
        fwrite(STDERR, 'Expected: ' . var_export($expected, true) . "\n");
        fwrite(STDERR, 'Actual:   ' . var_export($actual, true) . "\n");
        exit(1);
    }
    echo "PASS: {$message}\n";
}

class Polycor_Delete_Category_Test_WPDB {
    public $prefix = 'wp_';
    public $lock_result = '1';
    public $delete_result = 3;
    public $fail_start = false;
    public $fail_commit = false;
    public $engine = 'InnoDB';
    public $queries = [];
    public $lock_calls = [];
    public $release_calls = [];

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
        return null;
    }

    public function get_row($query, $format = null) {
        return ['Engine' => $this->engine];
    }

    public function query($query) {
        $this->queries[] = $query;
        if ($query === 'START TRANSACTION' && $this->fail_start) return false;
        if ($query === 'COMMIT' && $this->fail_commit) return false;
        return 1;
    }

    public function delete($table, $where, $format) {
        return $this->delete_result;
    }
}

require_once dirname(__DIR__) . '/includes/class-polycor-db.php';

$wpdb = new Polycor_Delete_Category_Test_WPDB();
$GLOBALS['wpdb'] = $wpdb;
$db = new PolyCor_DB();

assert_same(3, $db->delete_mappings_by_category(12), 'returns the number of deleted mappings');
assert_same(1, count($wpdb->lock_calls), 'acquires the category-scoped lock');
assert_same(1, count($wpdb->release_calls), 'releases the lock after commit');
assert_same(['START TRANSACTION', 'COMMIT'], $wpdb->queries, 'deletes inside a transaction');

$wpdb->queries = [];
$wpdb->release_calls = [];
$wpdb->delete_result = 0;
assert_same(0, $db->delete_mappings_by_category(12), 'preserves zero when no mappings existed');
assert_same(['START TRANSACTION', 'COMMIT'], $wpdb->queries, 'commits a valid no-op deletion');

$wpdb->queries = [];
$wpdb->release_calls = [];
$wpdb->delete_result = false;
assert_same(false, $db->delete_mappings_by_category(12), 'reports a database deletion error');
assert_same(['START TRANSACTION', 'ROLLBACK'], $wpdb->queries, 'rolls back a failed deletion');
assert_same(1, count($wpdb->release_calls), 'releases the lock after rollback');

$wpdb->queries = [];
$wpdb->release_calls = [];
$wpdb->delete_result = 3;
$wpdb->lock_result = '0';
assert_same(false, $db->delete_mappings_by_category(12), 'rejects lock acquisition timeout');
assert_same([], $wpdb->queries, 'does not start a transaction without the lock');
assert_same(0, count($wpdb->release_calls), 'does not release a lock it did not acquire');

$wpdb->lock_result = '1';
$wpdb->queries = [];
$wpdb->release_calls = [];
$wpdb->engine = 'MyISAM';
assert_same(false, $db->delete_mappings_by_category(12), 'rejects tables without transactional storage');
assert_same([], $wpdb->queries, 'does not start a transaction on a non-InnoDB table');
assert_same(1, count($wpdb->release_calls), 'releases the lock when the table engine is unsupported');

$wpdb->engine = 'InnoDB';
$wpdb->queries = [];
$wpdb->release_calls = [];
$wpdb->fail_start = true;
assert_same(false, $db->delete_mappings_by_category(12), 'reports transaction start failure');
assert_same(['START TRANSACTION'], $wpdb->queries, 'does not attempt deletion when transaction start fails');
assert_same(1, count($wpdb->release_calls), 'releases the lock after transaction start failure');

$wpdb->fail_start = false;
$wpdb->queries = [];
$wpdb->release_calls = [];
$wpdb->fail_commit = true;
assert_same(false, $db->delete_mappings_by_category(12), 'reports transaction commit failure');
assert_same(['START TRANSACTION', 'COMMIT', 'ROLLBACK'], $wpdb->queries, 'attempts rollback after commit failure');
assert_same(1, count($wpdb->release_calls), 'releases the lock after commit failure');

echo "\nAll category deletion lock tests passed.\n";
