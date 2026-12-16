<?php
/**
 * Regression tests for category-scoped atomic mapping appends.
 *
 * Run with: php tests/test-db-insert-category-lock.php
 */

define('ABSPATH', dirname(__DIR__) . '/');
define('ARRAY_A', 'ARRAY_A');

function absint($value) {
    return abs((int) $value);
}

function sanitize_title($value) {
    return strtolower(trim((string) $value, '-'));
}

function is_wp_error($value) {
    return $value instanceof WP_Error;
}

class WP_Error {
    public function __construct($code, $message = '') {}
}

function __( $message, $domain = null ) {
    return $message;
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

class Polycor_Insert_Category_Lock_Test_WPDB {
    public $prefix = 'wp_';
    public $engine = 'InnoDB';
    public $lock_result = '1';
    public $rows = [];
    public $insert_result = 1;
    public $insert_id = 91;
    public $last_error = '';
    public $fail_start = false;
    public $fail_commit = false;
    public $queries = [];
    public $lock_calls = [];
    public $release_calls = [];
    public $inserted = [];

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

    public function get_results($query, $format = null) {
        return $this->rows;
    }

    public function insert($table, $data, $format = null) {
        $this->inserted[] = $data;
        return $this->insert_result;
    }
}

require_once dirname(__DIR__) . '/includes/class-polycor-db.php';

$wpdb = new Polycor_Insert_Category_Lock_Test_WPDB();
$GLOBALS['wpdb'] = $wpdb;
$db = new PolyCor_DB();

assert_same(91, $db->insert_mapping_at_next_order(8, 4, 'color'), 'returns the inserted mapping ID');
assert_same(1, count($wpdb->lock_calls), 'acquires the category-scoped advisory lock');
assert_same(1, count($wpdb->release_calls), 'releases the advisory lock after commit');
assert_same(['START TRANSACTION', 'COMMIT'], $wpdb->queries, 'wraps order allocation and insertion in a transaction');
assert_same(0, $wpdb->inserted[0]['display_order'], 'starts an empty category at order zero');

$wpdb->rows = [['display_order' => 0], ['display_order' => 3]];
$wpdb->queries = [];
$wpdb->lock_calls = [];
$wpdb->release_calls = [];
assert_same(91, $db->insert_mapping_at_next_order(8, 5, 'size'), 'appends to a category with existing mappings');
assert_same(4, $wpdb->inserted[1]['display_order'], 'allocates the next position after the current maximum');

$wpdb->queries = [];
$wpdb->lock_calls = [];
$wpdb->release_calls = [];
$wpdb->lock_result = '0';
assert_same(false, $db->insert_mapping_at_next_order(8, 6, 'material'), 'rejects advisory lock timeout');
assert_same([], $wpdb->queries, 'does not start a transaction when lock acquisition fails');
assert_same(2, count($wpdb->inserted), 'does not insert when lock acquisition fails');
assert_same([], $wpdb->release_calls, 'does not release a lock it did not acquire');

$wpdb->lock_result = '1';
$wpdb->queries = [];
$wpdb->release_calls = [];
$wpdb->insert_result = false;
assert_same(true, is_wp_error($db->insert_mapping_at_next_order(8, 6, 'material')), 'returns a typed error for insertion failure');
assert_same(['START TRANSACTION', 'ROLLBACK'], $wpdb->queries, 'rolls back a failed insertion');
assert_same(1, count($wpdb->release_calls), 'releases the lock after insertion failure');

$wpdb->insert_result = 1;
$wpdb->queries = [];
$wpdb->release_calls = [];
$wpdb->fail_commit = true;
assert_same(false, $db->insert_mapping_at_next_order(8, 6, 'material'), 'reports commit failure');
assert_same(['START TRANSACTION', 'COMMIT', 'ROLLBACK'], $wpdb->queries, 'attempts rollback after commit failure');
assert_same(1, count($wpdb->release_calls), 'releases the lock after commit failure');

$wpdb->fail_commit = false;
$wpdb->queries = [];
$wpdb->release_calls = [];
$wpdb->engine = 'MyISAM';
assert_same(false, $db->insert_mapping_at_next_order(8, 6, 'material'), 'rejects non-transactional storage');
assert_same([], $wpdb->queries, 'does not start a transaction on a non-InnoDB table');

echo "\nAll category insert lock tests passed.\n";
