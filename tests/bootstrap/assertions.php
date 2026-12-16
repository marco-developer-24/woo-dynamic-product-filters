<?php
/**
 * Shared assertion helpers for standalone PHP tests.
 */

if (!function_exists('polycor_assert_same')) {
    function polycor_assert_same($expected, $actual, $message) {
        if ($expected !== $actual) {
            fwrite(STDERR, "FAIL: {$message}\n");
            fwrite(STDERR, 'Expected: ' . var_export($expected, true) . "\n");
            fwrite(STDERR, 'Actual:   ' . var_export($actual, true) . "\n");
            exit(1);
        }

        echo "PASS: {$message}\n";
    }
}
