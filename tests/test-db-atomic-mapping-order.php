<?php
/**
 * Regression tests for atomic mapping order allocation.
 *
 * Run with: php tests/test-db-atomic-mapping-order.php
 */

define('ABSPATH', dirname(__DIR__) . '/');
define('ARRAY_A', 'ARRAY_A');

function absint($value) {
    return abs((int) $value);
}

function sanitize_title($value) {
    return strtolower(trim((string) $value, '-'));
}

function __( $message, $domain = null ) {
    return $message;
}

function is_wp_error($value) {
    return $value instanceof WP_Error;
}

class WP_Error {
    private $code;
    public function __construct($code, $message = '') {
        $this->code = $code;
    }
    public function get_error_code() {
        return $this->code;
    }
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

class Polycor_Atomic_Order_Test_WPDB {
    public $prefix = 'wp_';
    public $insert_id = 73;
    public $last_error = '';
    public $table_engine = 'InnoDB';
    public $rows = [];
    public $insert_result = 1;
    public $query_results = [];
    public $queries = [];
    public $inserted_data = [];

    public function prepare($query, ...$args) {
        return $query;
    }

    public function get_var($query) {
        if (strpos($query, 'GET_LOCK') !== false) {
            return '1';
        }
        if (strpos($query, 'RELEASE_LOCK') !== false) {
            return 1;
        }
        return null;
    }

    public function get_row($query, $output = null) {
        return ['Engine' => $this->table_engine];
    }

    public function query($query) {
        $this->queries[] = $query;
        if (isset($this->query_results[$query])) {
            return $this->query_results[$query];
        }
        return 1;
    }

    public function get_results($query, $output = null) {
        return $this->rows;
    }

    public function insert($table, $data, $format = null) {
        $this->inserted_data = $data;
        return $this->insert_result;
    }
}

require_once dirname(__DIR__) . '/includes/class-polycor-db.php';

$wpdb = new Polycor_Atomic_Order_Test_WPDB();
$GLOBALS['wpdb'] = $wpdb;
$db = new PolyCor_DB();

$wpdb->rows = [
    ['display_order' => 0],
    ['display_order' => 4],
    ['display_order' => 2],
];
assert_same(73, $db->insert_mapping_at_next_order(12, 4, 'color'), 'returns the inserted mapping ID');
assert_same(5, $wpdb->inserted_data['display_order'], 'appends after the highest existing position');
assert_same(['START TRANSACTION', 'COMMIT'], $wpdb->queries, 'wraps order allocation and insertion in one transaction');

$wpdb->queries = [];
$wpdb->rows = [];
assert_same(73, $db->insert_mapping_at_next_order(12, 4, 'color'), 'supports an empty category');
assert_same(0, $wpdb->inserted_data['display_order'], 'starts an empty category at position zero');

$wpdb->queries = [];
$wpdb->insert_result = false;
$wpdb->last_error = 'Duplicate entry';
$result = $db->insert_mapping_at_next_order(12, 4, 'color');
assert_same(true, is_wp_error($result), 'propagates a classified insert conflict');
assert_same('START TRANSACTION', $wpdb->queries[0], 'starts a transaction before attempting insertion');
assert_same('ROLLBACK', $wpdb->queries[1], 'rolls back when insertion fails');

$wpdb->queries = [];
$wpdb->table_engine = 'MyISAM';
assert_same(false, $db->insert_mapping_at_next_order(12, 4, 'color'), 'refuses non-transactional storage engines');
assert_same([], $wpdb->queries, 'does not start a transaction on a non-transactional table');

echo "\nAll atomic mapping order tests passed.\n";
