<?php
/**
 * Clase para gestionar la base de datos del plugin
 *
 * @package PolyCor_Dynamic_Filters
 * @since 1.0.0
 */

if (!defined('ABSPATH')) {
    exit;
}

class PolyCor_DB {
    
    /**
     * Nombre de la tabla
     *
     * @var string
     */
    private $table_name;
    
    /**
     * Instancia de WPDB
     *
     * @var wpdb
     */
    private $wpdb;
    
    /**
     * Constructor
     */
    public function __construct() {
        global $wpdb;
        $this->wpdb = $wpdb;
        $this->table_name = $wpdb->prefix . 'polycor_cat_attrs';
    }
    
    /**
     * Crear tabla en la base de datos
     */
    public function create_tables() {
        $charset_collate = $this->wpdb->get_charset_collate();
        
        $sql = "CREATE TABLE IF NOT EXISTS {$this->table_name} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            category_id bigint(20) unsigned NOT NULL,
            attribute_id bigint(20) unsigned NOT NULL,
            attribute_slug varchar(200) NOT NULL,
            display_order int(11) NOT NULL DEFAULT 0,
            is_active tinyint(1) NOT NULL DEFAULT 1,
            created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY category_id (category_id),
            KEY attribute_slug (attribute_slug),
            KEY is_active (is_active),
            UNIQUE KEY unique_cat_attr (category_id, attribute_id)
        ) $charset_collate;";
        
        require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
        dbDelta($sql);
    }
    
    /**
     * Reemplazar todos los mappings de una categoría de forma atómica.
     *
     * Requiere InnoDB para garantizar rollback ante fallos de inserción.
     *
     * @param int   $category_id ID de categoría.
     * @param array $mappings    Filas normalizadas para insertar.
     * @return bool
     */
    public function replace_mappings_for_category($category_id, $mappings) {
        $category_id = absint($category_id);

        if (!$category_id || !is_array($mappings)) {
            return false;
        }

        // Validate the complete replacement set before deleting existing rows.
        $normalized_mappings = [];
        $seen_attribute_ids = [];
        $seen_slugs = [];
        $seen_orders = [];

        foreach ($mappings as $mapping) {
            if (!is_array($mapping)) {
                return false;
            }

            $attribute_id = absint($mapping['attribute_id'] ?? 0);
            $attribute_slug = sanitize_title($mapping['attribute_slug'] ?? '');
            $display_order = absint($mapping['display_order'] ?? 0);

            if (!$attribute_id || $attribute_slug === '') {
                return false;
            }

            if (
                isset($seen_attribute_ids[$attribute_id]) ||
                isset($seen_slugs[$attribute_slug]) ||
                isset($seen_orders[$display_order])
            ) {
                return false;
            }

            $seen_attribute_ids[$attribute_id] = true;
            $seen_slugs[$attribute_slug] = true;
            $seen_orders[$display_order] = true;

            $normalized_mappings[] = [
                'attribute_id'   => $attribute_id,
                'attribute_slug' => $attribute_slug,
                'display_order'  => $display_order,
            ];
        }

        // Display order must be contiguous and deterministic.
        $positions = array_keys($seen_orders);
        sort($positions, SORT_NUMERIC);
        if (!empty($positions) && $positions !== range(0, count($positions) - 1)) {
            return false;
        }

        // Refuse destructive writes when the table cannot roll back.
        if (!$this->supports_transactional_writes()) {
            return false;
        }

        $lock_name = $this->get_category_lock_name($category_id);
        if (!$this->acquire_category_lock($lock_name)) {
            return false;
        }

        try {
            if ($this->wpdb->query('START TRANSACTION') === false) {
                return false;
            }

            $deleted = $this->wpdb->delete(
                $this->table_name,
                array('category_id' => $category_id),
                array('%d')
            );

            if ($deleted === false) {
                $this->wpdb->query('ROLLBACK');
                return false;
            }

            foreach ($normalized_mappings as $mapping) {
                $result = $this->wpdb->insert(
                    $this->table_name,
                    array(
                        'category_id'    => $category_id,
                        'attribute_id'   => $mapping['attribute_id'],
                        'attribute_slug' => $mapping['attribute_slug'],
                        'display_order'  => $mapping['display_order'],
                        'is_active'      => 1,
                    ),
                    array('%d', '%d', '%s', '%d', '%d')
                );

                if ($result === false) {
                    $this->wpdb->query('ROLLBACK');
                    return false;
                }
            }

            if ($this->wpdb->query('COMMIT') === false) {
                $this->wpdb->query('ROLLBACK');
                return false;
            }

            return true;
        } catch (Throwable $exception) {
            $this->wpdb->query('ROLLBACK');
            throw $exception;
        } finally {
            // Advisory locks survive transaction completion and must always be released.
            $this->release_category_lock($lock_name);
        }
    }

    /**
     * Comprobar que la tabla admite transacciones.
     */
    private function supports_transactional_writes() {
        $table_status = $this->wpdb->get_row(
            $this->wpdb->prepare(
                "SHOW TABLE STATUS WHERE Name = %s",
                $this->table_name
            ),
            ARRAY_A
        );

        return is_array($table_status)
            && !empty($table_status['Engine'])
            && strtolower($table_status['Engine']) === 'innodb';
    }

    /**
     * Construir un nombre de bloqueo estable y limitado por categoría.
     */
    private function get_category_lock_name($category_id) {
        return 'polycor_map_' . md5($this->table_name . ':' . absint($category_id));
    }

    /**
     * Adquirir el bloqueo nominal compartido por todas las escrituras.
     */
    private function acquire_category_lock($lock_name) {
        $result = $this->wpdb->get_var(
            $this->wpdb->prepare('SELECT GET_LOCK(%s, %d)', $lock_name, 5)
        );

        return (string) $result === '1';
    }

    /**
     * Liberar un bloqueo nominal de categoría.
     */
    private function release_category_lock($lock_name) {
        return $this->wpdb->get_var(
            $this->wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock_name)
        );
    }

    /**
     * Obtener nombre de la tabla
     *
     * @return string
     */
    public function get_table_name() {
        return $this->table_name;
    }
    
    /**
     * Insertar mapeo de categoría y atributo
     *
     * @param int $category_id ID de categoría
     * @param int $attribute_id ID de atributo
     * @param string $attribute_slug Slug del atributo
     * @param int $display_order Orden de visualización
     * @return int|false ID insertado o false en error
     */
    public function insert_mapping($category_id, $attribute_id, $attribute_slug, $display_order = 0) {
        $category_id = absint($category_id);
        $attribute_id = absint($attribute_id);
        $attribute_slug = sanitize_title($attribute_slug);
        $display_order = absint($display_order);

        if (!$category_id || !$attribute_id || $attribute_slug === '') {
            return false;
        }

        if (!$this->supports_transactional_writes()) {
            return false;
        }

        $lock_name = $this->get_category_lock_name($category_id);
        if (!$this->acquire_category_lock($lock_name)) {
            return false;
        }

        $transaction_started = false;

        try {
            if ($this->wpdb->query('START TRANSACTION') === false) {
                return false;
            }
            $transaction_started = true;

            $inserted = $this->insert_mapping_unlocked(
                $category_id,
                $attribute_id,
                $attribute_slug,
                $display_order
            );

            if ($inserted === false || is_wp_error($inserted)) {
                $this->wpdb->query('ROLLBACK');
                $transaction_started = false;
                return $inserted;
            }

            if ($this->wpdb->query('COMMIT') === false) {
                $this->wpdb->query('ROLLBACK');
                $transaction_started = false;
                return false;
            }

            $transaction_started = false;
            return $inserted;
        } catch (Throwable $exception) {
            if ($transaction_started) {
                $this->wpdb->query('ROLLBACK');
            }
            throw $exception;
        } finally {
            $this->release_category_lock($lock_name);
        }
    }

    /**
     * Insertar un mapeo cuando el llamador ya posee el bloqueo de categoría
     * y una transacción activa.
     *
     * @return int|WP_Error
     */
    private function insert_mapping_unlocked($category_id, $attribute_id, $attribute_slug, $display_order = 0) {
        $this->wpdb->last_error = '';

        $result = $this->wpdb->insert(
            $this->table_name,
            array(
                'category_id'    => absint($category_id),
                'attribute_id'   => absint($attribute_id),
                'attribute_slug' => sanitize_title($attribute_slug),
                'display_order'  => absint($display_order),
                'is_active'      => 1
            ),
            array('%d', '%d', '%s', '%d', '%d')
        );

        if ($result !== false) {
            return absint($this->wpdb->insert_id);
        }

        $last_error = (string) $this->wpdb->last_error;
        if (
            stripos($last_error, 'duplicate entry') !== false &&
            stripos($last_error, 'unique_cat_attr') !== false
        ) {
            return new WP_Error(
                'duplicate_category_attribute',
                __('Este atributo ya está asignado a la categoría.', 'polycor-filters')
            );
        }

        return new WP_Error(
            'mapping_insert_failed',
            __('No se pudo guardar el atributo por un error de base de datos.', 'polycor-filters')
        );
    }

    /**
     * Insertar un atributo al final del orden de una categoría de forma atómica.
     *
     * El bloqueo de rango InnoDB serializa inserciones concurrentes para la
     * misma categoría, incluso cuando todavía no existen mapeos.
     *
     * @param int    $category_id ID de categoría.
     * @param int    $attribute_id ID de atributo.
     * @param string $attribute_slug Slug del atributo.
     * @return int|WP_Error|false ID insertado o error.
     */
    public function insert_mapping_at_next_order($category_id, $attribute_id, $attribute_slug) {
        $category_id = absint($category_id);
        $attribute_id = absint($attribute_id);
        $attribute_slug = sanitize_title($attribute_slug);

        if (!$category_id || !$attribute_id || $attribute_slug === '') {
            return false;
        }

        $table_status = $this->wpdb->get_row(
            $this->wpdb->prepare(
                "SHOW TABLE STATUS WHERE Name = %s",
                $this->table_name
            ),
            ARRAY_A
        );

        if (
            !is_array($table_status) ||
            empty($table_status['Engine']) ||
            strtolower($table_status['Engine']) !== 'innodb'
        ) {
            return false;
        }

        // Use the same category-scoped advisory lock as replacement,
        // deletion and reordering so all category writes are serialized.
        $lock_name = 'polycor_map_' . md5($this->table_name . ':' . $category_id);
        $lock_acquired = $this->wpdb->get_var(
            $this->wpdb->prepare('SELECT GET_LOCK(%s, %d)', $lock_name, 5)
        );

        if ((string) $lock_acquired !== '1') {
            return false;
        }

        $transaction_started = false;

        try {
            if ($this->wpdb->query('START TRANSACTION') === false) {
                return false;
            }
            $transaction_started = true;

            // The advisory lock serializes cooperating writers; row locks
            // protect the selected records during order calculation.
            $existing = $this->wpdb->get_results(
                $this->wpdb->prepare(
                    "SELECT display_order FROM {$this->table_name} WHERE category_id = %d ORDER BY display_order ASC, id ASC FOR UPDATE",
                    $category_id
                ),
                ARRAY_A
            );

            if (!is_array($existing)) {
                $this->wpdb->query('ROLLBACK');
                $transaction_started = false;
                return false;
            }

            $max_order = -1;
            foreach ($existing as $mapping) {
                $max_order = max($max_order, absint($mapping['display_order'] ?? 0));
            }

            $inserted = $this->insert_mapping_unlocked(
                $category_id,
                $attribute_id,
                $attribute_slug,
                $max_order + 1
            );

            if ($inserted === false || is_wp_error($inserted)) {
                $this->wpdb->query('ROLLBACK');
                $transaction_started = false;
                return $inserted;
            }

            if ($this->wpdb->query('COMMIT') === false) {
                $this->wpdb->query('ROLLBACK');
                $transaction_started = false;
                return false;
            }

            $transaction_started = false;
            return $inserted;
        } catch (Throwable $exception) {
            if ($transaction_started) {
                $this->wpdb->query('ROLLBACK');
            }
            throw $exception;
        } finally {
            // MySQL advisory locks survive transaction completion.
            $this->wpdb->get_var(
                $this->wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock_name)
            );
        }
    }

    /**
     * Actualizar mapeo
     *
     * @param int $id ID del registro
     * @param array $data Datos a actualizar
     * @return bool
     */
    public function update_mapping($id, $data) {
        $id = absint($id);

        if (!$id || !is_array($data) || empty($data)) {
            return false;
        }

        $allowed_fields = array('category_id', 'attribute_id', 'attribute_slug', 'display_order', 'is_active');
        $update_data = array();
        $format = array();

        foreach ($data as $key => $value) {
            if (!in_array($key, $allowed_fields, true)) {
                continue;
            }

            if ($key === 'attribute_slug') {
                if (!is_scalar($value)) {
                    return false;
                }
                $normalized_slug = sanitize_title((string) $value);
                if ($normalized_slug === '') {
                    return false;
                }
                $update_data[$key] = $normalized_slug;
                $format[] = '%s';
            } else {
                $update_data[$key] = absint($value);
                $format[] = '%d';
            }
        }

        if (empty($update_data)) {
            return false;
        }

        // Resolve the current category before acquiring its shared writer lock.
        $category_id = absint($this->wpdb->get_var(
            $this->wpdb->prepare(
                "SELECT category_id FROM {$this->table_name} WHERE id = %d",
                $id
            )
        ));

        if (!$category_id) {
            return false;
        }

        // Moving a mapping between categories requires a coordinated two-category
        // operation. Keep this method scoped to its current category.
        if (
            isset($update_data['category_id']) &&
            $update_data['category_id'] !== $category_id
        ) {
            return false;
        }

        $table_status = $this->wpdb->get_row(
            $this->wpdb->prepare("SHOW TABLE STATUS WHERE Name = %s", $this->table_name),
            ARRAY_A
        );

        if (!is_array($table_status) || strtolower($table_status['Engine'] ?? '') !== 'innodb') {
            return false;
        }

        $lock_name = 'polycor_map_' . md5($this->table_name . ':' . $category_id);
        $lock_acquired = $this->wpdb->get_var(
            $this->wpdb->prepare('SELECT GET_LOCK(%s, %d)', $lock_name, 5)
        );

        if ((string) $lock_acquired !== '1') {
            return false;
        }

        try {
            if ($this->wpdb->query('START TRANSACTION') === false) {
                return false;
            }

            $current = $this->wpdb->get_row(
                $this->wpdb->prepare(
                    "SELECT category_id FROM {$this->table_name} WHERE id = %d FOR UPDATE",
                    $id
                ),
                ARRAY_A
            );

            if (!is_array($current) || absint($current['category_id'] ?? 0) !== $category_id) {
                $this->wpdb->query('ROLLBACK');
                return false;
            }

            $updated = $this->wpdb->update(
                $this->table_name,
                $update_data,
                array('id' => $id, 'category_id' => $category_id),
                $format,
                array('%d', '%d')
            );

            if ($updated === false) {
                $this->wpdb->query('ROLLBACK');
                return false;
            }

            if ($this->wpdb->query('COMMIT') === false) {
                $this->wpdb->query('ROLLBACK');
                return false;
            }

            return true;
        } finally {
            $this->wpdb->get_var(
                $this->wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock_name)
            );
        }
    }

    /**
     * Eliminar mapeo dentro del bloqueo compartido de su categoría.
     *
     * @param int $id ID del registro.
     * @return int|false Número de filas eliminadas o false en error.
     */
    public function delete_mapping($id) {
        $id = absint($id);

        if (!$id) {
            return false;
        }

        $category_id = absint($this->wpdb->get_var(
            $this->wpdb->prepare(
                "SELECT category_id FROM {$this->table_name} WHERE id = %d",
                $id
            )
        ));

        if (!$category_id) {
            return 0;
        }

        $table_status = $this->wpdb->get_row(
            $this->wpdb->prepare("SHOW TABLE STATUS WHERE Name = %s", $this->table_name),
            ARRAY_A
        );

        if (!is_array($table_status) || strtolower($table_status['Engine'] ?? '') !== 'innodb') {
            return false;
        }

        $lock_name = 'polycor_map_' . md5($this->table_name . ':' . $category_id);
        $lock_acquired = $this->wpdb->get_var(
            $this->wpdb->prepare('SELECT GET_LOCK(%s, %d)', $lock_name, 5)
        );

        if ((string) $lock_acquired !== '1') {
            return false;
        }

        try {
            if ($this->wpdb->query('START TRANSACTION') === false) {
                return false;
            }

            $current = $this->wpdb->get_row(
                $this->wpdb->prepare(
                    "SELECT category_id FROM {$this->table_name} WHERE id = %d FOR UPDATE",
                    $id
                ),
                ARRAY_A
            );

            if (!is_array($current) || absint($current['category_id'] ?? 0) !== $category_id) {
                $this->wpdb->query('ROLLBACK');
                return 0;
            }

            $deleted = $this->wpdb->delete(
                $this->table_name,
                array('id' => $id, 'category_id' => $category_id),
                array('%d', '%d')
            );

            if ($deleted === false) {
                $this->wpdb->query('ROLLBACK');
                return false;
            }

            if ($this->wpdb->query('COMMIT') === false) {
                $this->wpdb->query('ROLLBACK');
                return false;
            }

            // Preserve affected-row semantics: zero is a valid no-op result.
            return $deleted;
        } finally {
            $this->wpdb->get_var(
                $this->wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock_name)
            );
        }
    }

    /**
     * Obtener mapeos por categoría
     *
     * @param int $category_id ID de categoría
     * @param bool $active_only Solo activos
     * @return array
     */
    public function get_mappings_by_category($category_id, $active_only = true) {
        $sql = $this->wpdb->prepare(
            "SELECT * FROM {$this->table_name} WHERE category_id = %d",
            absint($category_id)
        );
        
        if ($active_only) {
            $sql .= " AND is_active = 1";
        }
        
        $sql .= " ORDER BY display_order ASC, id ASC";
        
        return $this->wpdb->get_results($sql, ARRAY_A);
    }
    
    /**
     * Obtener todos los mapeos
     *
     * @param bool $active_only Solo activos
     * @return array
     */
    public function get_all_mappings($active_only = true) {
        $sql = "SELECT * FROM {$this->table_name}";
        
        if ($active_only) {
            $sql .= " WHERE is_active = 1";
        }
        
        $sql .= " ORDER BY category_id ASC, display_order ASC";
        
        return $this->wpdb->get_results($sql, ARRAY_A);
    }
    
    /**
     * Verificar si existe un mapeo
     *
     * @param int $category_id ID de categoría
     * @param int $attribute_id ID de atributo
     * @return bool
     */
    public function mapping_exists($category_id, $attribute_id) {
        $result = $this->wpdb->get_var(
            $this->wpdb->prepare(
                "SELECT COUNT(*) FROM {$this->table_name} WHERE category_id = %d AND attribute_id = %d",
                absint($category_id),
                absint($attribute_id)
            )
        );
        
        return $result > 0;
    }
    
    /**
     * Eliminar mapeos por categoría
     *
     * @param int $category_id ID de categoría
     * @return bool
     */
    public function delete_mappings_by_category($category_id) {
        $category_id = absint($category_id);

        if (!$category_id) {
            return false;
        }

        // Use the same category-scoped lock as full replacements so a
        // delete cannot race with a replacement for this category.
        $lock_name = 'polycor_map_' . md5($this->table_name . ':' . $category_id);
        $lock_acquired = $this->wpdb->get_var(
            $this->wpdb->prepare('SELECT GET_LOCK(%s, %d)', $lock_name, 5)
        );

        if ((string) $lock_acquired !== '1') {
            return false;
        }

        $transaction_started = false;

        try {
            $table_status = $this->wpdb->get_row(
                $this->wpdb->prepare(
                    "SHOW TABLE STATUS WHERE Name = %s",
                    $this->table_name
                ),
                ARRAY_A
            );

            if (
                !is_array($table_status) ||
                empty($table_status['Engine']) ||
                strtolower($table_status['Engine']) !== 'innodb'
            ) {
                return false;
            }

            if ($this->wpdb->query('START TRANSACTION') === false) {
                return false;
            }
            $transaction_started = true;

            $deleted = $this->wpdb->delete(
                $this->table_name,
                array('category_id' => $category_id),
                array('%d')
            );

            if ($deleted === false) {
                $this->wpdb->query('ROLLBACK');
                $transaction_started = false;
                return false;
            }

            if ($this->wpdb->query('COMMIT') === false) {
                $this->wpdb->query('ROLLBACK');
                $transaction_started = false;
                return false;
            }

            $transaction_started = false;

            // Preserve the affected-row count: 0 means no mappings existed.
            return $deleted;
        } catch (Throwable $exception) {
            if ($transaction_started) {
                $this->wpdb->query('ROLLBACK');
            }
            throw $exception;
        } finally {
            // Advisory locks are connection-scoped and must always be released.
            $this->wpdb->get_var(
                $this->wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock_name)
            );
        }
    }

    /**
     * Actualizar orden de visualización
     *
     * @param array $order_data Array de ['id' => orden]
     * @return bool
     */
    public function update_display_order($order_data, $category_id) {
        $category_id = absint($category_id);

        if (!$category_id || !is_array($order_data) || empty($order_data)) {
            return false;
        }

        // Normalize and reject invalid or duplicate mapping IDs before writing.
        $normalized = [];
        foreach ($order_data as $id => $order) {
            $mapping_id = absint($id);
            if (!$mapping_id || isset($normalized[$mapping_id])) {
                return false;
            }

            $normalized[$mapping_id] = absint($order);
        }

        // Display positions must be a unique, contiguous sequence starting at zero.
        $positions = array_values($normalized);
        sort($positions, SORT_NUMERIC);
        if ($positions !== range(0, count($positions) - 1)) {
            return false;
        }

        // Reordering must use the same category-scoped advisory lock as
        // replacement and deletion, not only InnoDB row locks.
        $table_status = $this->wpdb->get_row(
            $this->wpdb->prepare(
                "SHOW TABLE STATUS WHERE Name = %s",
                $this->table_name
            ),
            ARRAY_A
        );

        if (
            !is_array($table_status) ||
            empty($table_status['Engine']) ||
            strtolower($table_status['Engine']) !== 'innodb'
        ) {
            return false;
        }

        $lock_name = 'polycor_map_' . md5($this->table_name . ':' . $category_id);
        $lock_acquired = $this->wpdb->get_var(
            $this->wpdb->prepare('SELECT GET_LOCK(%s, %d)', $lock_name, 5)
        );

        if ((string) $lock_acquired !== '1') {
            return false;
        }

        try {
            if ($this->wpdb->query('START TRANSACTION') === false) {
                return false;
            }

            // Verify and lock the complete category set after acquiring the
            // shared category lock. This rejects stale or partial reorder payloads.
            $current_ids = $this->wpdb->get_col(
                $this->wpdb->prepare(
                    "SELECT id FROM {$this->table_name} WHERE category_id = %d ORDER BY id ASC FOR UPDATE",
                    $category_id
                )
            );

            if (!is_array($current_ids)) {
                $this->wpdb->query('ROLLBACK');
                return false;
            }

            $current_ids = array_map('absint', $current_ids);
            $submitted_ids = array_keys($normalized);
            sort($current_ids, SORT_NUMERIC);
            sort($submitted_ids, SORT_NUMERIC);

            if ($current_ids !== $submitted_ids) {
                $this->wpdb->query('ROLLBACK');
                return false;
            }

            foreach ($normalized as $mapping_id => $display_order) {
                $result = $this->wpdb->update(
                    $this->table_name,
                    array('display_order' => $display_order),
                    array('id' => $mapping_id, 'category_id' => $category_id),
                    array('%d'),
                    array('%d', '%d')
                );

                if ($result === false) {
                    $this->wpdb->query('ROLLBACK');
                    return false;
                }
            }

            if ($this->wpdb->query('COMMIT') === false) {
                $this->wpdb->query('ROLLBACK');
                return false;
            }

            return true;
        } finally {
            // Advisory locks are connection-scoped and are not released by COMMIT.
            $this->wpdb->get_var(
                $this->wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock_name)
            );
        }
    }
}