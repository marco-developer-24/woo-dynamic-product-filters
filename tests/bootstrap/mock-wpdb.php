<?php
/**
 * Shared configurable wpdb test double.
 *
 * This is a focused test double, not a replacement for a real MySQL integration test.
 */
class Polycor_Test_WPDB {
    public $prefix = 'wp_';
    public $insert_id = 1;
    public $last_error = '';
    public $insert_result = 1;
    public $insert_error = '';
    public $table_engine = 'InnoDB';
    public $lock_result = '1';
    public $fail_delete = false;
    public $fail_insert = false;
    public $fail_commit = false;
    public $throw_insert = false;
    public $rows = [];
    public $query_results = [];
    public $queries = [];
    public $lock_calls = [];
    public $release_calls = [];
    public $inserts = [];
    public $inserted_data = [];

    public function prepare($query, ...$args) {
        foreach ($args as $value) {
            $replacement = is_int($value) ? (string) $value : "'" . addslashes((string) $value) . "'";
            $query = preg_replace('/%[ds]/', $replacement, $query, 1);
        }
        return $query;
    }

    public function get_row($query, $format = null) {
        return ['Engine' => $this->table_engine];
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
        if (array_key_exists($query, $this->query_results)) {
            return $this->query_results[$query];
        }
        if ($query === 'COMMIT' && $this->fail_commit) {
            return false;
        }
        return 1;
    }

    public function insert($table, $data, $format = null) {
        $this->inserted_data = $data;
        $this->inserts[] = $data;
        $this->last_error = $this->insert_error;
        if ($this->throw_insert) {
            throw new RuntimeException('Simulated insert exception');
        }
        return $this->fail_insert ? false : $this->insert_result;
    }

    public function delete($table, $where, $format = null) {
        return $this->fail_delete ? false : 2;
    }

    public function get_results($query, $format = null) {
        return $this->rows;
    }
}
