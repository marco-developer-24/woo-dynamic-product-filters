<?php
/**
 * Core del sistema de filtros dinámicos PolyCor
 *
 * @package PolyCor_Dynamic_Filters
 */

if (!defined('ABSPATH')) exit;

class PolyCor_Dynamic_Filters {

    private static $instance = null;

    /** @var PolyCor_Category_Mapper */
    private $mapper;

    /** @var PolyCor_Attribute_Manager */
    private $attr_manager;

    /** 
     * Singleton 
     */
    public static function get_instance($mapper = null, $attr_manager = null) {

        if (self::$instance === null) {

            // Permitir que el bootstrap comparta las dependencias con los demás componentes.
            if ($mapper === null) {
                $db = new PolyCor_DB();
                $mapper = new PolyCor_Category_Mapper($db);
            }

            if ($attr_manager === null) {
                $attr_manager = new PolyCor_Attribute_Manager();
            }

            self::$instance = new self($mapper, $attr_manager);

            // Registrar los recursos del núcleo una sola vez.
            add_action('wp_enqueue_scripts', [self::$instance, 'enqueue_assets'], 20);
            add_action('admin_enqueue_scripts', [self::$instance, 'enqueue_admin_assets']);
        }

        return self::$instance;
    }


    private function __construct($mapper, $attr_manager) {
        $this->mapper       = $mapper;
        $this->attr_manager = $attr_manager;

        add_action('template_redirect', [$this, 'normalize_url'], 5);
        add_action('pre_get_posts',     [$this, 'modify_wc_query'], 20);
    }



    /* --------------------------------------------------------------
     *  NORMALIZAR/VALIDAR URL 
     * -------------------------------------------------------------- */
    public function normalize_url() {

        if (!is_product_category()) {
            return;
        }

        $cat_id  = get_queried_object_id();
        $allowed = $this->mapper->get_allowed_attribute_slugs($cat_id);
        $to_remove = $this->get_invalid_filter_query_args($allowed);

        if (!empty($to_remove)) {
            wp_safe_redirect(remove_query_arg($to_remove));
            exit;
        }
    }

    /**
     * Get filter query arguments that are not mapped to the current category.
     *
     * @param array $allowed Allowed attribute slugs.
     * @return array Query argument keys to remove.
     */
    private function get_invalid_filter_query_args($allowed) {

        $to_remove = [];

        foreach ($_GET as $key => $value) {

            if (!is_string($key) || strpos($key, 'filter_') !== 0) {
                continue;
            }

            $attr = substr($key, strlen('filter_'));

            if ($attr === '' || !in_array($attr, (array) $allowed, true)) {
                $to_remove[] = $key;
                continue;
            }

            // The frontend uses comma-separated scalar slugs. Array-shaped
            // values and values that sanitize to no terms cannot be applied.
            if (!is_string($value)) {
                $to_remove[] = $key;
                continue;
            }

            $terms = array_map(
                'sanitize_title',
                explode(',', wp_unslash($value))
            );

            $has_valid_term = (bool) array_filter(
                $terms,
                static function ($term) {
                    return $term !== '';
                }
            );

            if (!$has_valid_term) {
                $to_remove[] = $key;
            }
        }

        return $to_remove;
    }



    /* --------------------------------------------------------------
     *  PARSEAR FILTROS DE LA URL
     * -------------------------------------------------------------- */
    private function get_url_filters($cat_id) {

        $allowed = $this->mapper->get_allowed_attribute_slugs($cat_id);
        if (empty($allowed)) return [];

        $filters = [];

        foreach ($_GET as $key => $value) {

            if (strpos($key, 'filter_') !== 0) continue;

            $attr = substr($key, strlen('filter_'));

            if ($attr === '' || !in_array($attr, $allowed, true)) {
                continue;
            }

            // Query parameters can be arrays (e.g. filter_color[]=red).
            // Ignore malformed values before passing them to string functions.
            if (!is_string($value)) {
                continue;
            }

            $value = wp_unslash($value);
            $terms = array_map(
                'sanitize_title',
                explode(',', $value)
            );

            // Preserve the valid term slug "0": the default array_filter
            // callback would discard it because the string is falsey in PHP.
            $terms = array_values(array_unique(array_filter(
                $terms,
                static function ($term) {
                    return $term !== '';
                }
            )));

            if (!empty($terms)) {
                $filters[$attr] = $terms;
            }
        }

        return $filters;
    }



    /* --------------------------------------------------------------
     *  MODIFICAR LA QUERY PRINCIPAL DE WOOCOMMERCE
     * -------------------------------------------------------------- */
    public function modify_wc_query($query) {

        if (is_admin() || !$query->is_main_query() || !is_product_category()) return;

        $cat_id  = get_queried_object_id();
        $filters = $this->get_url_filters($cat_id);

        if (empty($filters)) return;

        // Preserve the complete query already assembled by WooCommerce and
        // other extensions. Nesting it prevents our relation from replacing
        // an existing OR relation or changing its internal grouping.
        $existing_tax_query = (array) $query->get('tax_query');

        if (empty($existing_tax_query)) {
            $existing_tax_query = (array) WC()->query->get_tax_query();
        }

        $filter_tax_query = [];

        foreach ($filters as $attr => $terms) {

            $taxonomy = 'pa_' . sanitize_title($attr);
            if (!taxonomy_exists($taxonomy)) {
                continue;
            }

            $filter_tax_query[] = [
                'taxonomy' => $taxonomy,
                'field'    => 'slug',
                'terms'    => $terms,
                'operator' => 'IN',
            ];
        }

        // An attribute may have been removed since its mapping was saved.
        // In that case, leave the original WooCommerce query untouched.
        if (empty($filter_tax_query)) {
            return;
        }

        $query->set('tax_query', [
            'relation' => 'AND',
            $existing_tax_query,
            ...$filter_tax_query,
        ]);

        // Aplicar meta_query estándar de WC (stock, visibilidad) si no está ya establecida
        if (!$query->get('meta_query')) {
            $query->set('meta_query', WC()->query->get_meta_query());
        }
    }



    /* --------------------------------------------------------------
     *  ENCOLAR CSS / JS EN UN ÚNICO LUGAR
     * -------------------------------------------------------------- */
    public function enqueue_assets() {

        if (!is_woocommerce()) return;

        wp_enqueue_style(
            'polycor-frontend',
            POLYCOR_PLUGIN_URL . 'assets/css/polycor-frontend.css',
            [],
            POLYCOR_VERSION
        );

        wp_enqueue_style(
            'polycor-chips',
            POLYCOR_PLUGIN_URL . 'assets/css/polycor-chips.css',
            ['polycor-frontend'],
            POLYCOR_VERSION
        );

        wp_enqueue_script(
            'polycor-frontend',
            POLYCOR_PLUGIN_URL . 'assets/js/polycor-frontend.js',
            ['jquery'],
            POLYCOR_VERSION,
            true
        );
        
    
    }
    public function enqueue_admin_assets($hook) {

    // Solo cargar en la pantalla real
    if ($hook !== 'woocommerce_page_polycor-filters') {
        return;
    }

    wp_enqueue_style(
        'polycor-admin',
        POLYCOR_PLUGIN_URL . 'assets/css/polycor-admin.css',
        [],
        POLYCOR_VERSION
    );

    wp_enqueue_script(
        'polycor-admin',
        POLYCOR_PLUGIN_URL . 'assets/js/polycor-admin.js',
        ['jquery', 'jquery-ui-sortable'],
        POLYCOR_VERSION,
        true
    );

    wp_localize_script('polycor-admin', 'polycorAdminData', [
        'ajaxUrl'       => admin_url('admin-ajax.php'),
        'nonce'         => wp_create_nonce('polycor_admin_action'),
        'confirmDelete' => __('¿Estás seguro de eliminar este mapeo?', 'polycor-filters'),
        'loadingText'   => 'Cargando…',
        'noFrequent'    => 'No hay atributos frecuentes.'
    ]);
}

}
