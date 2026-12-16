<?php
/**
 * Regression tests for database mapping insert result classification.
 *
 * Run with: php tests/test-db-insert-result.php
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
    private $message;

    public function __construct($code, $message = '') {
        $this->code = $code;
        $this->message = $message;
    }

    public function get_error_code() {
        return $this->code;
    }

    public function get_error_message() {
        return $this->message;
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

class Polycor_Insert_Test_WPDB {
    public $prefix = 'wp_';
    public $insert_id = 41;
    public $last_error = '';
    public $insert_result = 1;
    public $insert_error = '';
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

    public function get_row($query, $format = null) {
        return ['Engine' => 'InnoDB'];
    }

    public function get_var($query) {
        if (strpos($query, 'GET_LOCK') !== false) {
            $this->lock_calls[] = $query;
            return '1';
        }
        if (strpos($query, 'RELEASE_LOCK') !== false) {
            $this->release_calls[] = $query;
            return 1;
        }
        return null;
    }

    public function query($query) {
        $this->queries[] = $query;
        return 1;
    }

    public function insert($table, $data, $format) {
        $this->last_error = $this->insert_error;
        return $this->insert_result;
    }
}

require_once dirname(__DIR__) . '/includes/class-polycor-db.php';

$wpdb = new Polycor_Insert_Test_WPDB();
$GLOBALS['wpdb'] = $wpdb;
$db = new PolyCor_DB();

assert_same(41, $db->insert_mapping(12, 4, 'color', 0), 'returns the inserted mapping ID');
assert_same(1, count($wpdb->lock_calls), 'acquires a category lock before direct insertion');
assert_same(1, count($wpdb->release_calls), 'releases the category lock after direct insertion');
assert_same(['START TRANSACTION', 'COMMIT'], $wpdb->queries, 'wraps direct insertion in a transaction');

$wpdb->queries = [];
$wpdb->lock_calls = [];
$wpdb->release_calls = [];

$wpdb->insert_result = false;
$wpdb->insert_error = "Duplicate entry '12-4' for key 'unique_cat_attr'";
$result = $db->insert_mapping(12, 4, 'color', 0);
assert_same(true, $result instanceof WP_Error, 'returns a typed error for a failed insert');
assert_same('duplicate_category_attribute', $result->get_error_code(), 'classifies unique-index conflicts separately');
assert_same('Este atributo ya está asignado a la categoría.', $result->get_error_message(), 'returns a safe duplicate message without SQL details');
assert_same(['START TRANSACTION', 'ROLLBACK'], $wpdb->queries, 'rolls back a duplicate insert');
assert_same(1, count($wpdb->release_calls), 'releases the lock after duplicate insert failure');

$wpdb->queries = [];
$wpdb->lock_calls = [];
$wpdb->release_calls = [];

$wpdb->insert_error = 'Unknown column in field list';
$result = $db->insert_mapping(12, 4, 'color', 0);
assert_same(true, $result instanceof WP_Error, 'returns a typed error for other SQL failures');
assert_same('mapping_insert_failed', $result->get_error_code(), 'does not misclassify unrelated database errors');
assert_same('No se pudo guardar el atributo por un error de base de datos.', $result->get_error_message(), 'does not expose raw database diagnostics');
assert_same(['START TRANSACTION', 'ROLLBACK'], $wpdb->queries, 'rolls back an unexpected insert failure');
assert_same(1, count($wpdb->release_calls), 'releases the lock after unexpected insert failure');

echo "\nAll database insert result tests passed.\n";
