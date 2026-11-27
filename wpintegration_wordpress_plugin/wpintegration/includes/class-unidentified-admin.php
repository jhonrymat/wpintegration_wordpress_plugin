<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Pantalla dedicada para resolver, uno por uno o en lote, a los
 * estudiantes cuyo username en Moodle no es su numero de documento.
 * Permite buscar (por username o nombre) y corregir directamente, sin
 * tener que entrar a Moodle manualmente para cada uno.
 */
class Wpintegration_Unidentified_Admin {

    public static function init(): void {
        add_action('admin_menu', [__CLASS__, 'add_menu']);
        add_action('admin_post_wpintegration_fix_username', [__CLASS__, 'handle_fix_username']);
    }

    public static function add_menu(): void {
        add_submenu_page(
            'wpintegration',
            'Estudiantes sin identificar',
            'Estudiantes sin identificar',
            'manage_woocommerce',
            'wpintegration-unidentified',
            [__CLASS__, 'render_page']
        );
    }

    public static function handle_fix_username(): void {
        if (!current_user_can('manage_woocommerce')) {
            wp_die('No autorizado.');
        }
        check_admin_referer('wpintegration_fix_username');

        $moodle_userid = (int) ($_POST['moodle_userid'] ?? 0);
        $nuevo_documento = trim((string) ($_POST['nuevo_documento'] ?? ''));
        $search = sanitize_text_field($_POST['s'] ?? '');
        $paged = (int) ($_POST['paged'] ?? 1);

        $redirect_base = admin_url('admin.php?page=wpintegration-unidentified&s=' . urlencode($search) . '&paged=' . $paged);

        if (!$moodle_userid || $nuevo_documento === '') {
            wp_safe_redirect($redirect_base . '&error=' . urlencode('Faltan datos.'));
            exit;
        }

        if (!ctype_digit($nuevo_documento)) {
            wp_safe_redirect($redirect_base . '&error=' . urlencode('El documento debe ser solo números.'));
            exit;
        }

        $result = Wpintegration_Moodle_Client::update_username($moodle_userid, $nuevo_documento);

        if ($result['ok']) {
            Wpintegration_Unidentified::remove($moodle_userid);
            Wpintegration_Logger::log('info', 'unidentified', "Username corregido: usuario Moodle #$moodle_userid ahora es '$nuevo_documento'.");
            wp_safe_redirect($redirect_base . '&fixed=1');
        } else {
            Wpintegration_Logger::log('error', 'unidentified', "No se pudo corregir el username del usuario Moodle #$moodle_userid a '$nuevo_documento': {$result['error']}");
            wp_safe_redirect($redirect_base . '&error=' . urlencode($result['error']));
        }
        exit;
    }

    private static function nombre_curso(int $course_id): string {
        global $wpdb;
        $table = Wpintegration_Course_Catalog::table_name();
        $nombre = $wpdb->get_var($wpdb->prepare("SELECT fullname FROM {$table} WHERE course_id = %d", $course_id));
        return $nombre ? $nombre : "course_id $course_id";
    }

    public static function render_page(): void {
        if (!current_user_can('manage_woocommerce')) {
            return;
        }

        $search = sanitize_text_field($_GET['s'] ?? '');
        $paged = max(1, (int) ($_GET['paged'] ?? 1));
        $per_page = 30;

        $total = Wpintegration_Unidentified::count($search);
        $rows = Wpintegration_Unidentified::get_page($search, $paged, $per_page);
        $total_paginas = (int) ceil($total / $per_page);
        ?>
        <div class="wrap">
            <h1>Estudiantes sin identificar</h1>
            <p class="description">
                Estudiantes matriculados en Moodle cuyo <strong>username no parece un número de documento</strong> —
                por eso la reconciliación no puede rastrear su avance. Corrige el documento aquí y desaparecen de esta lista
                (y empiezan a aparecer en Progreso de estudiantes desde la siguiente reconciliación).
            </p>

            <?php if (isset($_GET['fixed'])) : ?>
                <div class="notice notice-success"><p>✅ Documento corregido correctamente en Moodle.</p></div>
            <?php endif; ?>
            <?php if (isset($_GET['error'])) : ?>
                <div class="notice notice-error"><p>⚠ <?php echo esc_html($_GET['error']); ?></p></div>
            <?php endif; ?>

            <p><strong><?php echo (int) $total; ?></strong> estudiante(s) pendientes de identificar en total.</p>

            <form method="get" style="margin: 14px 0;">
                <input type="hidden" name="page" value="wpintegration-unidentified" />
                <input type="text" name="s" value="<?php echo esc_attr($search); ?>" placeholder="Buscar por username o nombre…" class="regular-text" />
                <button type="submit" class="button">Buscar</button>
                <?php if ($search) : ?>
                    <a href="<?php echo esc_url(admin_url('admin.php?page=wpintegration-unidentified')); ?>" class="button">Limpiar</a>
                <?php endif; ?>
            </form>

            <table class="widefat striped">
                <thead>
                    <tr>
                        <th>Username actual</th>
                        <th>Nombre</th>
                        <th>Curso donde se detectó</th>
                        <th>Programa</th>
                        <th>Corregir documento</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (empty($rows)) : ?>
                    <tr><td colspan="5">
                        <?php echo $search ? 'Sin resultados para esa búsqueda.' : '🎉 No hay estudiantes pendientes de identificar.'; ?>
                    </td></tr>
                <?php else : foreach ($rows as $row) : ?>
                    <tr>
                        <td><code><?php echo esc_html($row->username); ?></code></td>
                        <td><?php echo esc_html($row->fullname); ?></td>
                        <td><?php echo esc_html(self::nombre_curso((int) $row->course_id)); ?></td>
                        <td><?php echo esc_html($row->programa_nombre); ?></td>
                        <td>
                            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:flex; gap:6px;">
                                <?php wp_nonce_field('wpintegration_fix_username'); ?>
                                <input type="hidden" name="action" value="wpintegration_fix_username" />
                                <input type="hidden" name="moodle_userid" value="<?php echo (int) $row->moodle_userid; ?>" />
                                <input type="hidden" name="s" value="<?php echo esc_attr($search); ?>" />
                                <input type="hidden" name="paged" value="<?php echo (int) $paged; ?>" />
                                <input type="text" name="nuevo_documento" placeholder="Número de documento" pattern="[0-9]+" required style="width:160px;" />
                                <button type="submit" class="button button-small button-primary">Guardar</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>

            <?php if ($total_paginas > 1) : ?>
                <div style="margin-top:14px;">
                    <?php for ($p = 1; $p <= $total_paginas; $p++) : ?>
                        <?php if ($p === $paged) : ?>
                            <strong style="margin-right:8px;"><?php echo $p; ?></strong>
                        <?php else : ?>
                            <a style="margin-right:8px;" href="<?php echo esc_url(admin_url('admin.php?page=wpintegration-unidentified&s=' . urlencode($search) . '&paged=' . $p)); ?>"><?php echo $p; ?></a>
                        <?php endif; ?>
                    <?php endfor; ?>
                </div>
            <?php endif; ?>
        </div>
        <?php
    }
}
