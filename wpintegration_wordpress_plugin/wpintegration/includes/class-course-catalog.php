<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Los cursos de Moodle se guardan en una tabla propia, solo como cache de
 * referencia - no generan contenido publico duplicado en WordPress.
 */
class Wpintegration_Course_Catalog {

    public static function table_name(): string {
        global $wpdb;
        return $wpdb->prefix . 'wpintegration_courses';
    }

    public static function create_table(): void {
        global $wpdb;
        $table = self::table_name();
        $charset = $wpdb->get_charset_collate();

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $sql = "CREATE TABLE {$table} (
            course_id BIGINT UNSIGNED NOT NULL,
            fullname VARCHAR(255) NOT NULL,
            shortname VARCHAR(255) NULL,
            summary TEXT NULL,
            visible TINYINT(1) NOT NULL DEFAULT 1,
            timemodified BIGINT UNSIGNED NOT NULL DEFAULT 0,
            synced_at DATETIME NOT NULL,
            PRIMARY KEY (course_id)
        ) {$charset};";

        dbDelta($sql);
    }

    public static function upsert(array $course): void {
        global $wpdb;
        $wpdb->replace(self::table_name(), [
            'course_id'    => (int) $course['course_id'],
            'fullname'     => $course['fullname'],
            'shortname'    => $course['shortname'] ?? '',
            'summary'      => $course['summary'] ?? '',
            'visible'      => !empty($course['visible']) ? 1 : 0,
            'timemodified' => (int) ($course['timemodified'] ?? 0),
            'synced_at'    => current_time('mysql'),
        ]);
    }

    public static function get_all(): array {
        global $wpdb;
        $table = self::table_name();
        return $wpdb->get_results("SELECT * FROM {$table} ORDER BY fullname ASC");
    }

    /**
     * Busca si existe un producto de WooCommerce cuyo SKU coincide con
     * este course_id. Devuelve el producto o null.
     */
    public static function find_linked_product(int $course_id): ?WC_Product {
        if (!function_exists('wc_get_products')) {
            return null;
        }
        $products = wc_get_products([
            'sku'   => (string) $course_id,
            'limit' => 1,
        ]);
        return !empty($products) ? $products[0] : null;
    }

    /**
     * Cursos de Moodle que todavia no tienen ningun producto vinculado.
     */
    public static function get_orphan_courses(): array {
        $orphans = [];
        foreach (self::get_all() as $course) {
            if (!self::find_linked_product((int) $course->course_id)) {
                $orphans[] = $course;
            }
        }
        return $orphans;
    }

    /**
     * Productos con un SKU numerico que "parece" un course_id, pero que no
     * corresponde a ningun curso real conocido (probable error de tipeo).
     */
    public static function get_orphan_skus(): array {
        if (!function_exists('wc_get_products')) {
            return [];
        }
        $known_ids = array_map(fn($c) => (int) $c->course_id, self::get_all());

        $products = wc_get_products(['limit' => -1]);
        $orphans = [];
        foreach ($products as $product) {
            $sku = $product->get_sku();
            if ($sku === '' || !ctype_digit((string) $sku)) {
                continue;
            }
            if (!in_array((int) $sku, $known_ids, true)) {
                $orphans[] = $product;
            }
        }
        return $orphans;
    }

    /**
     * Vincula un producto a un curso, escribiendo el course_id en su SKU.
     */
    public static function link_product_to_course(int $product_id, int $course_id): bool {
        $product = wc_get_product($product_id);
        if (!$product) {
            return false;
        }
        $product->set_sku((string) $course_id);
        $product->save();
        return true;
    }

    /**
     * Crea un producto nuevo minimo (solo nombre + SKU = course_id) para
     * un curso que todavia no tiene ninguno vinculado. Se crea en estado
     * "borrador" (draft) a proposito: falta precio, descripcion, imagen,
     * etc., asi que no debe quedar publicado ni comprable hasta que el
     * administrador complete esos datos y lo publique manualmente.
     */
    public static function create_minimal_product(int $course_id, string $fullname) {
        if (!class_exists('WC_Product_Simple')) {
            return new WP_Error('woocommerce_inactivo', 'WooCommerce no está activo.');
        }

        $product = new WC_Product_Simple();
        $product->set_name($fullname);
        $product->set_sku((string) $course_id);
        $product->set_status('draft');
        $product->set_catalog_visibility('hidden');
        $product_id = $product->save();

        if (!$product_id) {
            return new WP_Error('no_se_pudo_crear', 'No se pudo crear el producto.');
        }

        return $product_id;
    }
}
