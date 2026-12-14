<?php
/**
 * Regression tests for atomic mapping replacement.
 * Run with: php tests/test-admin-mapping-replacement.php
 */
define('ABSPATH', dirname(__DIR__) . '/');
define('ARRAY_A', 'ARRAY_A');

function absint($value) {
    return abs((int) $value);
}

function sanitize_title($value) {
    return strtolower(trim(preg_replace('/[^a-zA-Z0-9_-]+/', '-', (string) $value), '-'));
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

class Polycor_Replace_Test_WPDB {
    public $prefix = 'wp_';
    public $delete_result = 1;
    public $fail_insert_at = 0;
    public $fail_commit = false;
    public $insert_count = 0;
    public $queries = [];
    public $inserts = [];

    public function prepare($query, ...$args) {
        foreach ($args as $value) {
            $query = preg_replace('/%[ds]/', "'" . addslashes((string) $value) . "'", $query, 1);
        }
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

    public function get_row($query, $format = null) {
        return ['Engine' => 'InnoDB'];
    }

    public function query($query) {
        $this->queries[] = $query;
        if ($query === 'COMMIT' && $this->fail_commit) return false;
        return 1;
    }

    public function delete($table, $where, $format) {
        return $this->delete_result;
    }

    public function insert($table, $data, $format) {
        $this->insert_count++;
        $this->inserts[] = $data;
        return $this->insert_count === $this->fail_insert_at ? false : 1;
    }
}

require_once dirname(__DIR__) . '/includes/class-polycor-db.php';

$wpdb = new Polycor_Replace_Test_WPDB();
$GLOBALS['wpdb'] = $wpdb;
$db = new PolyCor_DB();

$valid = [
    ['attribute_id' => 4, 'attribute_slug' => 'pa_color', 'display_order' => 0],
    ['attribute_id' => 8, 'attribute_slug' => 'pa_size', 'display_order' => 1],
];

assert_same(true, $db->replace_mappings_for_category(12, $valid), 'replaces a complete valid mapping set');
assert_same(['START TRANSACTION', 'COMMIT'], $wpdb->queries, 'commits a successful replacement atomically');
assert_same(2, count($wpdb->inserts), 'inserts every normalized mapping');

$invalid_sets = [
    [['attribute_id' => 0, 'attribute_slug' => 'pa_color', 'display_order' => 0]],
    [['attribute_id' => 4, 'attribute_slug' => '', 'display_order' => 0]],
    [
        ['attribute_id' => 4, 'attribute_slug' => 'pa_color', 'display_order' => 0],
        ['attribute_id' => 4, 'attribute_slug' => 'pa_size', 'display_order' => 1],
    ],
    [
        ['attribute_id' => 4, 'attribute_slug' => 'pa_color', 'display_order' => 0],
        ['attribute_id' => 8, 'attribute_slug' => 'pa_color', 'display_order' => 1],
    ],
    [
        ['attribute_id' => 4, 'attribute_slug' => 'pa_color', 'display_order' => 0],
        ['attribute_id' => 8, 'attribute_slug' => 'pa_size', 'display_order' => 2],
    ],
];

foreach ($invalid_sets as $index => $invalid) {
    $wpdb->queries = [];
    assert_same(false, $db->replace_mappings_for_category(12, $invalid), 'rejects invalid replacement set ' . ($index + 1));
    assert_same([], $wpdb->queries, 'does not begin a transaction for invalid replacement set ' . ($index + 1));
}

$wpdb->queries = [];
$wpdb->insert_count = 0;
$wpdb->inserts = [];
$wpdb->fail_insert_at = 2;
assert_same(false, $db->replace_mappings_for_category(12, $valid), 'reports an insertion failure');
assert_same(['START TRANSACTION', 'ROLLBACK'], $wpdb->queries, 'rolls back deletion and earlier inserts after insertion failure');

$wpdb->fail_insert_at = 0;
$wpdb->insert_count = 0;
$wpdb->delete_result = false;
$wpdb->queries = [];
assert_same(false, $db->replace_mappings_for_category(12, $valid), 'reports a deletion failure');
assert_same(['START TRANSACTION', 'ROLLBACK'], $wpdb->queries, 'rolls back when deleting previous mappings fails');

$wpdb->delete_result = 1;
$wpdb->fail_commit = true;
$wpdb->queries = [];
assert_same(false, $db->replace_mappings_for_category(12, $valid), 'reports a commit failure');
assert_same(['START TRANSACTION', 'COMMIT', 'ROLLBACK'], $wpdb->queries, 'attempts rollback when replacement commit fails');

echo "\nAll admin mapping replacement tests passed.\n";
