<?php
/**
 * Clase para gestionar atributos de WooCommerce
 *
 * @package PolyCor_Dynamic_Filters
 * @since 1.0.0
 */

if (!defined('ABSPATH')) {
    exit;
}

class PolyCor_Attribute_Manager {

    /**
     * Prevent duplicate hook registration when multiple managers are created.
     *
     * @var bool
     */
    private static $cache_hooks_registered = false;

    /**
     * Register cache invalidation hooks once per request.
     */
    public function __construct() {

        if (self::$cache_hooks_registered) {
            return;
        }

        self::$cache_hooks_registered = true;

        add_action('save_post_product', [$this, 'invalidate_attribute_count_cache']);
        add_action('deleted_post', [$this, 'invalidate_attribute_count_cache_for_deleted_post'], 10, 2);
        add_action('woocommerce_product_set_stock_status', [$this, 'invalidate_attribute_count_cache']);
        add_action('set_object_terms', [$this, 'maybe_invalidate_attribute_count_cache'], 10, 6);
        add_action('created_term', [$this, 'maybe_invalidate_attribute_count_for_term'], 10, 3);
        add_action('edited_term', [$this, 'maybe_invalidate_attribute_count_for_term'], 10, 3);
        add_action('delete_term', [$this, 'maybe_invalidate_attribute_count_for_term'], 10, 3);
    }

    /**
     * Change the cache namespace so old category/attribute counts are ignored.
     */
    public function invalidate_attribute_count_cache() {
        if (!function_exists('wp_generate_uuid4')) {
            return;
        }

        update_option('polycor_attr_count_cache_version', wp_generate_uuid4(), false);
    }

    /**
     * Invalidate cached counts when a product is deleted.
     *
     * @param int      $post_id Deleted post ID.
     * @param WP_Post  $post    Deleted post object.
     */
    public function invalidate_attribute_count_cache_for_deleted_post($post_id, $post = null) {
        if ($post && isset($post->post_type) && $post->post_type === 'product') {
            $this->invalidate_attribute_count_cache();
        }
    }

    /**
     * Invalidate counts when product category or attribute relationships change.
     *
     * @param int    $object_id Product ID.
     * @param array  $terms     Assigned terms.
     * @param array  $tt_ids    Term taxonomy IDs.
     * @param string $taxonomy  Changed taxonomy.
     */
    public function maybe_invalidate_attribute_count_cache($object_id, $terms, $tt_ids, $taxonomy) {
        if (
            get_post_type($object_id) !== 'product'
            || ($taxonomy !== 'product_cat' && strpos($taxonomy, 'pa_') !== 0 && $taxonomy !== 'product_visibility')
        ) {
            return;
        }

        $this->invalidate_attribute_count_cache();
    }

    /**
     * Invalidate counts when product categories or product attributes change.
     *
     * @param int    $term_id  Term ID.
     * @param int    $tt_id    Term taxonomy ID.
     * @param string $taxonomy Taxonomy name.
     */
    public function maybe_invalidate_attribute_count_for_term($term_id, $tt_id, $taxonomy) {
        if ($taxonomy === 'product_cat' || strpos($taxonomy, 'pa_') === 0 || $taxonomy === 'product_visibility') {
            $this->invalidate_attribute_count_cache();
        }
    }
    
    /**
     * Obtener todos los atributos de WooCommerce
     *
     * @return array Array de atributos
     */
    public function get_all_attributes() {
        $attributes = array();
        
        if (!function_exists('wc_get_attribute_taxonomies')) {
            return $attributes;
        }
        
        $attribute_taxonomies = wc_get_attribute_taxonomies();
        
        foreach ($attribute_taxonomies as $tax) {
            $attributes[] = array(
                'id'    => $tax->attribute_id,
                'name'  => $tax->attribute_label,
                'slug'  => $tax->attribute_name,
                'type'  => $tax->attribute_type,
                'order' => $tax->attribute_orderby
            );
        }
        
        return $attributes;
    }
    
    /**
     * Obtener atributo por ID
     *
     * @param int $attribute_id ID del atributo
     * @return object|null
     */
    public function get_attribute_by_id($attribute_id) {
        if (!function_exists('wc_get_attribute')) {
            return null;
        }
        
        return wc_get_attribute($attribute_id);
    }
    
    /**
     * Obtener atributo por slug
     *
     * @param string $slug Slug del atributo
     * @return object|null
     */
    public function get_attribute_by_slug($slug) {
        global $wpdb;
        
        $attribute = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}woocommerce_attribute_taxonomies WHERE attribute_name = %s",
                sanitize_title($slug)
            )
        );
        
        return $attribute;
    }
    
    /**
     * Obtener términos de un atributo
     *
     * @param string $attribute_slug Slug del atributo
     * @param array $args Argumentos adicionales
     * @return array
     */
    public function get_attribute_terms($attribute_slug, $args = array()) {
        $taxonomy = 'pa_' . sanitize_title($attribute_slug);
        
        if (!taxonomy_exists($taxonomy)) {
            return array();
        }
        
        $defaults = array(
            'orderby'    => 'name',
            'order'      => 'ASC',
            'hide_empty' => true,
        );
        
        $args = wp_parse_args($args, $defaults);
        
        $terms = get_terms($taxonomy, $args);
        
        if (is_wp_error($terms)) {
            return array();
        }
        
        return $terms;
    }
    
    /**
     * Obtener términos con conteo de productos para una categoría
     *
     * @param string $attribute_slug Slug del atributo
     * @param int $category_id ID de categoría (opcional)
     * @return array
     */

   
   /**
 * Obtener términos de un atributo SOLO con productos dentro de la categoría actual.
 *
 * @param string $attribute_slug Slug del atributo (sin "pa_")
 * @param int    $category_id ID de la categoría actual
 * @return array Lista de términos con conteo real (>0)
 */
 
 
    /**
 * Obtener términos de un atributo que tengan productos dentro de la categoría actual.
 * OPTIMIZADO con caché por atributo + categoría.
 *
 * @param string $attribute_slug
 * @param int    $category_id
 * @return array
 */
public function get_attribute_terms_with_count($attribute_slug, $category_id) {

    if (empty($attribute_slug) || empty($category_id)) {
        return [];
    }

    $taxonomy = 'pa_' . sanitize_title($attribute_slug);

    if (!taxonomy_exists($taxonomy)) {
        return [];
    }

    // Namespace cached results by a version changed on product/term mutations.
    $cache_version = get_option('polycor_attr_count_cache_version', '1');
    $cache_key = sprintf(
        'polycor_attr_%s_cat_%d_%s',
        sanitize_title($attribute_slug),
        absint($category_id),
        sanitize_key($cache_version)
    );
    $cached = get_transient($cache_key);

    if ($cached !== false) {
        return $cached; // 🚀 Devuelve cache instantáneo
    }

    // Obtener todos los términos del atributo
    $terms = get_terms([
        'taxonomy'   => $taxonomy,
        'hide_empty' => false,
    ]);

    if (empty($terms) || is_wp_error($terms)) {
        return [];
    }

    // WooCommerce stores stock constraints in meta_query and catalog visibility in tax_query.
    $wc_meta_query = WC()->query->get_meta_query();

    // Process products in bounded batches instead of loading every product
    // ID and every term relationship into memory at once.
    $batch_size = 200;
    $product_query_args = [
        'status'     => 'publish',
        'limit'      => $batch_size,
        'page'       => 1,
        'paginate'   => true,
        'return'     => 'ids',
        // Use a deterministic order for repeatable pagination.
        'orderby'    => 'ID',
        'order'      => 'ASC',
        'tax_query'  => array_merge(
            WC()->query->get_tax_query(),
            [
                [
                    'taxonomy' => 'product_cat',
                    'field'    => 'term_id',
                    'terms'           => [$category_id],
                    'include_children' => true,
                ],
            ]
        ),
        'meta_query' => $wc_meta_query,
    ];

    $counts = [];

    do {
        $product_result = wc_get_products($product_query_args);

        if (
            is_wp_error($product_result)
            || !is_object($product_result)
            || !isset($product_result->products)
            || !is_array($product_result->products)
        ) {
            return [];
        }

        $product_ids = array_values(array_filter(array_map('intval', $product_result->products)));

        if (empty($product_ids)) {
            break;
        }

        // Fetch relationships for this batch only.
        $product_terms = wp_get_object_terms(
            $product_ids,
            $taxonomy,
            ['fields' => 'all_with_object_id']
        );

        if (is_wp_error($product_terms)) {
            return [];
        }

        // De-duplicate relationships within the current bounded batch.
        $batch_relationships = [];

        foreach ($product_terms as $product_term) {
            if (!isset($product_term->term_id, $product_term->object_id)) {
                continue;
            }

            $term_id   = (int) $product_term->term_id;
            $object_id = (int) $product_term->object_id;

            if (isset($batch_relationships[$term_id][$object_id])) {
                continue;
            }

            $batch_relationships[$term_id][$object_id] = true;
            $counts[$term_id] = ($counts[$term_id] ?? 0) + 1;
        }

        $max_num_pages = max(1, (int) ($product_result->max_num_pages ?? 1));
        $product_query_args['page']++;
    } while ($product_query_args['page'] <= $max_num_pages);

    $results = [];

    foreach ($terms as $term) {
        $count = $counts[$term->term_id] ?? 0;

        if ($count > 0) {
            $term->count = $count;
            $results[] = $term;
        }
    }

    // ---------------------------------------------------------
    // Guardar en caché 6 horas (ideal para catálogos dinámicos)
    // ---------------------------------------------------------
    set_transient($cache_key, $results, 6 * HOUR_IN_SECONDS);

    return $results;
}


    /**
     * Verificar si un atributo existe
     *
     * @param string $slug Slug del atributo
     * @return bool
     */
    public function attribute_exists($slug) {
        $taxonomy = 'pa_' . sanitize_title($slug);
        return taxonomy_exists($taxonomy);
    }
    
    /**
     * Obtener nombre legible del atributo
     *
     * @param string $slug Slug del atributo
     * @return string
     */
    public function get_attribute_label($slug) {
        $attribute = $this->get_attribute_by_slug($slug);
        
        if ($attribute && isset($attribute->attribute_label)) {
            return $attribute->attribute_label;
        }
        
        return ucfirst(str_replace('-', ' ', $slug));
    }
    
    /**
     * Obtener atributos formateados para select
     *
     * @return array Array con formato ['value' => 'label']
     */
    public function get_attributes_for_select() {
        $attributes = $this->get_all_attributes();
        $options = array();
        
        foreach ($attributes as $attr) {
            $options[$attr['slug']] = $attr['name'];
        }
        
        return $options;
    }
    
    /**
     * Validar que los atributos existen
     *
     * @param array $attribute_slugs Array de slugs
     * @return array Array de slugs válidos
     */
    public function validate_attributes($attribute_slugs) {
        $valid = array();
        
        foreach ($attribute_slugs as $slug) {
            if ($this->attribute_exists($slug)) {
                $valid[] = sanitize_title($slug);
            }
        }
        
        return $valid;
    }

    /**
 * Verificar si un término existe dentro de un atributo
 *
 * @param string $attribute_slug Slug del atributo (sin "pa_")
 * @param string $term_slug Slug del término
 * @return bool
 */
public function term_exists_in_attribute($attribute_slug, $term_slug) {

    $taxonomy = 'pa_' . sanitize_title($attribute_slug);

    if (!taxonomy_exists($taxonomy)) {
        return false;
    }

    $term = get_term_by('slug', sanitize_title($term_slug), $taxonomy);

    return ($term && !is_wp_error($term));
}


}

