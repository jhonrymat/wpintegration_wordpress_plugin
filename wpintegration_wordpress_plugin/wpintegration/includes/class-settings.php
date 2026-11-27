<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Pantalla de administracion del plugin (tarea "Pantalla de administracion"
 * de la Fase 4 del plan de trabajo).
 */
class Wpintegration_Settings {

    public static function init(): void {
        add_action('admin_menu', [__CLASS__, 'add_menu']);
        add_action('admin_init', [__CLASS__, 'register_settings']);
        add_action('admin_post_wpintegration_sync_now', [__CLASS__, 'handle_sync_now']);
        add_action('admin_post_wpintegration_sync_full', [__CLASS__, 'handle_sync_full']);
    }

    public static function add_menu(): void {
        add_menu_page(
            'Integración Moodle',
            'Integración Moodle',
            'manage_options',
            'wpintegration',
            [__CLASS__, 'render_page'],
            'dashicons-welcome-learn-more',
            58
        );
        add_submenu_page(
            'wpintegration',
            'Panel general',
            'Panel general',
            'manage_options',
            'wpintegration',
            [__CLASS__, 'render_page']
        );
    }

    public static function register_settings(): void {
        register_setting('wpintegration', 'wpintegration_moodle_url', ['sanitize_callback' => 'esc_url_raw']);
        register_setting('wpintegration', 'wpintegration_moodle_token', ['sanitize_callback' => 'sanitize_text_field']);
        register_setting('wpintegration', 'wpintegration_webhook_secret', ['sanitize_callback' => 'sanitize_text_field']);
        register_setting('wpintegration', 'wpintegration_sso_secret', ['sanitize_callback' => 'sanitize_text_field']);
    }

    /**
     * Boton "Sincronizar ahora": trae cursos actualizados desde Moodle
     * (incremental, desde la ultima sincronizacion) y actualiza el catalogo.
     */
    public static function handle_sync_now(): void {
        if (!current_user_can('manage_options')) {
            wp_die('No autorizado.');
        }
        check_admin_referer('wpintegration_sync_now');

        $last_sync = (int) get_option('wpintegration_last_sync', 0);
        $result = Wpintegration_Moodle_Client::get_updated_courses($last_sync);

        if ($result['ok']) {
            $courses = $result['data']['courses'] ?? [];
            foreach ($courses as $course) {
                Wpintegration_Webhook_Receiver::upsert_course($course);
            }
            update_option('wpintegration_last_sync', time());
            Wpintegration_Logger::log('info', 'sync_now', 'Sincronizacion manual: ' . count($courses) . ' curso(s) actualizados.');
        } else {
            Wpintegration_Logger::log('error', 'sync_now', 'Fallo la sincronizacion manual: ' . $result['error']);
        }

        wp_safe_redirect(admin_url('admin.php?page=wpintegration&synced=1'));
        exit;
    }

    /**
     * Igual que "Sincronizar ahora", pero ignora la fecha de la ultima
     * sincronizacion y trae TODOS los cursos (since=0). Util la primera
     * vez, o tras una actualizacion del plugin que cambio como se guardan
     * los cursos internamente.
     */
    public static function handle_sync_full(): void {
        if (!current_user_can('manage_options')) {
            wp_die('No autorizado.');
        }
        check_admin_referer('wpintegration_sync_full');

        $result = Wpintegration_Moodle_Client::get_updated_courses(0);

        if ($result['ok']) {
            $courses = $result['data']['courses'] ?? [];
            foreach ($courses as $course) {
                Wpintegration_Webhook_Receiver::upsert_course($course);
            }
            update_option('wpintegration_last_sync', time());
            Wpintegration_Logger::log('info', 'sync_full', 'Sincronizacion COMPLETA forzada: ' . count($courses) . ' curso(s).');
        } else {
            Wpintegration_Logger::log('error', 'sync_full', 'Fallo la sincronizacion completa: ' . $result['error']);
        }

        wp_safe_redirect(admin_url('admin.php?page=wpintegration&synced=1'));
        exit;
    }

    public static function render_page(): void {
        if (!current_user_can('manage_options')) {
            return;
        }
        $logs = Wpintegration_Logger::get_recent(30);
        ?>
        <div class="wrap">
            <h1>Integración Moodle - WordPress</h1>

            <?php if (isset($_GET['synced'])) : ?>
                <div class="notice notice-success"><p>Sincronización ejecutada. Revisa el log más abajo.</p></div>
            <?php endif; ?>

            <h2>Configuración</h2>
            <form method="post" action="options.php">
                <?php settings_fields('wpintegration'); ?>
                <table class="form-table">
                    <tr>
                        <th><label for="wpintegration_moodle_url">URL de Moodle</label></th>
                        <td><input type="url" id="wpintegration_moodle_url" name="wpintegration_moodle_url"
                                   value="<?php echo esc_attr(get_option('wpintegration_moodle_url', '')); ?>"
                                   class="regular-text" placeholder="https://campusvirtual.edu.co" />
                            <p class="description">Sin slash final. Ej: https://campusvirtual.edu.co</p></td>
                    </tr>
                    <tr>
                        <th><label for="wpintegration_moodle_token">Token del servicio web</label></th>
                        <td><input type="password" id="wpintegration_moodle_token" name="wpintegration_moodle_token"
                                   value="<?php echo esc_attr(get_option('wpintegration_moodle_token', '')); ?>"
                                   class="regular-text" autocomplete="off" />
                            <p class="description">El token del usuario de servicio (svc_wordpress_integration), del servicio "Integracion_WordPress".</p></td>
                    </tr>
                    <tr>
                        <th><label for="wpintegration_webhook_secret">Secreto del webhook</label></th>
                        <td><input type="password" id="wpintegration_webhook_secret" name="wpintegration_webhook_secret"
                                   value="<?php echo esc_attr(get_option('wpintegration_webhook_secret', '')); ?>"
                                   class="regular-text" autocomplete="off" />
                            <p class="description">Debe ser IDÉNTICO al "Secreto del webhook" configurado en el plugin de Moodle.</p></td>
                    </tr>
                    <tr>
                        <th><label for="wpintegration_sso_secret">Secreto de SSO</label></th>
                        <td><input type="password" id="wpintegration_sso_secret" name="wpintegration_sso_secret"
                                   value="<?php echo esc_attr(get_option('wpintegration_sso_secret', '')); ?>"
                                   class="regular-text" autocomplete="off" />
                            <p class="description">Debe ser IDÉNTICO al "Secreto de SSO" configurado en el plugin de Moodle.</p></td>
                    </tr>
                </table>
                <?php submit_button('Guardar cambios'); ?>
            </form>

            <hr />

            <h2>URL del webhook para Moodle</h2>
            <p>Copia esta URL y pégala en el plugin de Moodle, en el campo "URL del webhook en WordPress":</p>
            <code><?php echo esc_url(rest_url('wpintegration/v1/webhook')); ?></code>

            <hr />

            <h2>Sincronización manual</h2>
            <p>Trae ahora los cursos nuevos/modificados en Moodle, sin esperar al webhook. Última sincronización:
                <strong><?php
                    $last = (int) get_option('wpintegration_last_sync', 0);
                    echo $last ? esc_html(date_i18n('d/m/Y H:i', $last)) : 'Nunca';
                ?></strong>
            </p>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <?php wp_nonce_field('wpintegration_sync_now'); ?>
                <input type="hidden" name="action" value="wpintegration_sync_now" />
                <?php submit_button('Sincronizar ahora', 'secondary', 'submit', false); ?>
            </form>

            <p style="margin-top:10px;">
                <details>
                    <summary>¿No aparecen todos los cursos? Fuerza una sincronización completa</summary>
                    <p class="description">Trae absolutamente todos los cursos de Moodle, sin importar cuándo se sincronizaron por última vez. Útil justo después de instalar o actualizar el plugin.</p>
                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                        <?php wp_nonce_field('wpintegration_sync_full'); ?>
                        <input type="hidden" name="action" value="wpintegration_sync_full" />
                        <?php submit_button('Sincronizar TODO (forzar completa)', 'primary', 'submit', false); ?>
                    </form>
                </details>
            </p>

            <hr />

            <h2>Registro de actividad (últimos 30)</h2>
            <table class="widefat striped">
                <thead>
                    <tr><th>Fecha</th><th>Nivel</th><th>Contexto</th><th>Mensaje</th></tr>
                </thead>
                <tbody>
                <?php if (empty($logs)) : ?>
                    <tr><td colspan="4">Sin actividad registrada todavía.</td></tr>
                <?php else : foreach ($logs as $row) : ?>
                    <tr>
                        <td><?php echo esc_html($row->created_at); ?></td>
                        <td><?php echo esc_html($row->level); ?></td>
                        <td><?php echo esc_html($row->context); ?></td>
                        <td><?php echo esc_html($row->message); ?></td>
                    </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
        <?php
    }
}
