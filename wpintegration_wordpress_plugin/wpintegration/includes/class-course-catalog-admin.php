<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Pantalla "Cursos Moodle": panel funcional que muestra el estado real de
 * vinculacion con productos, permite vincular con un clic o crear un
 * producto minimo, y senala huerfanos en ambos sentidos.
 */
class Wpintegration_Course_Catalog_Admin {

    public static function init(): void {
        add_action('admin_menu', [__CLASS__, 'add_menu']);
        add_action('admin_post_wpintegration_link_product', [__CLASS__, 'handle_link_product']);
        add_action('admin_post_wpintegration_create_product', [__CLASS__, 'handle_create_product']);
        add_action('admin_notices', [__CLASS__, 'show_created_notice']);

        // Columna "Curso Moodle" en Productos > Todos los productos.
        add_filter('manage_edit-product_columns', [__CLASS__, 'add_product_column']);
        add_action('manage_product_posts_custom_column', [__CLASS__, 'render_product_column'], 10, 2);
        add_action('admin_head-edit.php', [__CLASS__, 'product_column_styles']);
    }

    public static function add_menu(): void {
        add_submenu_page(
            'wpintegration',
            'Cursos Moodle',
            'Cursos Moodle',
            'manage_woocommerce',
            'wpintegration-courses',
            [__CLASS__, 'render_page']
        );
    }

    /**
     * Evita que la columna "Curso Moodle" se comprima y el encabezado
     * termine partido letra por letra.
     */
    public static function product_column_styles(): void {
        $screen = get_current_screen();
        if (!$screen || $screen->post_type !== 'product') {
            return;
        }
        echo '<style>
            .column-wpintegration_curso { width: 160px; white-space: normal; }
            .wp-list-table th.column-wpintegration_curso { white-space: nowrap; }
        </style>';
    }

    public static function handle_link_product(): void {
        if (!current_user_can('manage_woocommerce')) {
            wp_die('No autorizado.');
        }
        check_admin_referer('wpintegration_link_product');

        $course_id = (int) ($_POST['course_id'] ?? 0);
        $product_id = (int) ($_POST['product_id'] ?? 0);

        if ($course_id && $product_id) {
            $ok = Wpintegration_Course_Catalog::link_product_to_course($product_id, $course_id);
            if ($ok) {
                Wpintegration_Logger::log('info', 'catalog', "Producto #$product_id vinculado manualmente al course_id $course_id.");
            }
        }

        wp_safe_redirect(admin_url('admin.php?page=wpintegration-courses&linked=1'));
        exit;
    }

    /**
     * Crea un producto minimo (nombre + SKU) para un curso sin vincular, y
     * redirige directo a la pantalla de edicion del producto.
     */
    public static function handle_create_product(): void {
        if (!current_user_can('manage_woocommerce')) {
            wp_die('No autorizado.');
        }
        check_admin_referer('wpintegration_create_product');

        $course_id = (int) ($_POST['course_id'] ?? 0);
        $fullname = sanitize_text_field($_POST['fullname'] ?? '');

        if (!$course_id || $fullname === '') {
            wp_die('Faltan datos del curso.');
        }

        $result = Wpintegration_Course_Catalog::create_minimal_product($course_id, $fullname);

        if (is_wp_error($result)) {
            Wpintegration_Logger::log('error', 'catalog', "No se pudo crear producto para course_id $course_id: " . $result->get_error_message());
            wp_die('No se pudo crear el producto: ' . esc_html($result->get_error_message()));
        }

        Wpintegration_Logger::log('info', 'catalog', "Producto #$result creado (borrador) para course_id $course_id: $fullname.");

        wp_safe_redirect(admin_url('post.php?post=' . (int) $result . '&action=edit&wpintegration_created=1'));
        exit;
    }

    public static function show_created_notice(): void {
        if (empty($_GET['wpintegration_created'])) {
            return;
        }
        echo '<div class="notice notice-success"><p><strong>Producto creado como borrador</strong>, con el nombre y el SKU ya cargados desde Moodle. Completa el precio, la descripción y la imagen, y publícalo cuando esté listo para vender.</p></div>';
    }

    public static function render_page(): void {
        if (!current_user_can('manage_woocommerce')) {
            return;
        }

        $courses = Wpintegration_Course_Catalog::get_all();
        $orphan_courses = Wpintegration_Course_Catalog::get_orphan_courses();
        $orphan_skus = Wpintegration_Course_Catalog::get_orphan_skus();
        $all_products = function_exists('wc_get_products') ? wc_get_products(['limit' => -1]) : [];
        ?>
        <div class="wrap">
            <h1>Cursos Moodle</h1>

            <?php if (isset($_GET['linked'])) : ?>
                <div class="notice notice-success"><p>Producto vinculado correctamente.</p></div>
            <?php endif; ?>

            <?php if (empty($courses)) : ?>
                <div class="notice notice-info">
                    <p>Todavía no hay cursos sincronizados. Ve a <a href="<?php echo esc_url(admin_url('admin.php?page=wpintegration')); ?>">Integración Moodle → Panel general</a> y haz clic en "Sincronizar ahora".</p>
                </div>
                <?php return; ?>
            <?php endif; ?>

            <?php if (!empty($orphan_courses)) : ?>
                <div class="notice notice-warning">
                    <p><strong>⚠ <?php echo count($orphan_courses); ?> curso(s) en Moodle sin ningún producto vinculado</strong> — nadie puede comprarlos todavía:</p>
                    <ul style="list-style: disc; margin-left: 20px;">
                        <?php foreach ($orphan_courses as $c) : ?>
                            <li><?php echo esc_html($c->fullname); ?> (ID <?php echo (int) $c->course_id; ?>)</li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>

            <?php if (!empty($orphan_skus)) : ?>
                <div class="notice notice-error">
                    <p><strong>⚠ <?php echo count($orphan_skus); ?> producto(s) con un SKU que parece un course_id, pero no corresponde a ningún curso real</strong> (revisa si hay un error de tipeo):</p>
                    <ul style="list-style: disc; margin-left: 20px;">
                        <?php foreach ($orphan_skus as $p) : ?>
                            <li>
                                <a href="<?php echo esc_url(get_edit_post_link($p->get_id())); ?>"><?php echo esc_html($p->get_name()); ?></a>
                                — SKU actual: <code><?php echo esc_html($p->get_sku()); ?></code>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>

            <h2>Estado de vinculación</h2>
            <table class="widefat striped">
                <thead>
                    <tr>
                        <th>Curso en Moodle</th>
                        <th>ID Moodle</th>
                        <th>Visible</th>
                        <th>Producto vinculado</th>
                        <th>Acción</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($courses as $course) :
                    $linked = Wpintegration_Course_Catalog::find_linked_product((int) $course->course_id);
                    ?>
                    <tr>
                        <td><?php echo esc_html($course->fullname); ?></td>
                        <td><?php echo (int) $course->course_id; ?></td>
                        <td><?php echo $course->visible ? '✅' : '🚫'; ?></td>
                        <td>
                            <?php if ($linked) : ?>
                                <a href="<?php echo esc_url(get_edit_post_link($linked->get_id())); ?>">
                                    <?php echo esc_html($linked->get_name()); ?>
                                </a>
                            <?php else : ?>
                                <span style="color:#a00;">Sin vincular</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if (!$linked) : ?>
                                <div style="display:flex; flex-direction:column; gap:6px;">
                                    <?php if (!empty($all_products)) : ?>
                                        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:flex; gap:6px;">
                                            <?php wp_nonce_field('wpintegration_link_product'); ?>
                                            <input type="hidden" name="action" value="wpintegration_link_product" />
                                            <input type="hidden" name="course_id" value="<?php echo (int) $course->course_id; ?>" />
                                            <select name="product_id" required>
                                                <option value="">Vincular a producto existente…</option>
                                                <?php foreach ($all_products as $p) : ?>
                                                    <option value="<?php echo (int) $p->get_id(); ?>"><?php echo esc_html($p->get_name()); ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                            <button type="submit" class="button button-small">Vincular</button>
                                        </form>
                                    <?php endif; ?>
                                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                                        <?php wp_nonce_field('wpintegration_create_product'); ?>
                                        <input type="hidden" name="action" value="wpintegration_create_product" />
                                        <input type="hidden" name="course_id" value="<?php echo (int) $course->course_id; ?>" />
                                        <input type="hidden" name="fullname" value="<?php echo esc_attr($course->fullname); ?>" />
                                        <button type="submit" class="button button-small button-primary">+ Crear producto nuevo</button>
                                    </form>
                                </div>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php
    }

    public static function add_product_column(array $columns): array {
        $new = [];
        foreach ($columns as $key => $label) {
            $new[$key] = $label;
            if ($key === 'sku') {
                $new['wpintegration_curso'] = 'Curso Moodle';
            }
        }
        return $new;
    }

    public static function render_product_column(string $column, int $post_id): void {
        if ($column !== 'wpintegration_curso') {
            return;
        }
        $product = wc_get_product($post_id);
        $sku = $product ? $product->get_sku() : '';

        if (empty($sku) || !ctype_digit((string) $sku)) {
            echo '—';
            return;
        }

        global $wpdb;
        $table = Wpintegration_Course_Catalog::table_name();
        $fullname = $wpdb->get_var($wpdb->prepare("SELECT fullname FROM {$table} WHERE course_id = %d", (int) $sku));

        if ($fullname) {
            echo esc_html($fullname);
        } else {
            echo '<span style="color:#a00;">SKU sin curso real (' . esc_html($sku) . ')</span>';
        }
    }
}
