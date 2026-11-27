<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Tarea "Recepcion y validacion de token SSO" de la Fase 4 - lado
 * WordPress -> Moodle. El flujo inverso completo y el logout cruzado
 * quedan para la Fase 5, ya contemplados en el plan de trabajo.
 */
class Wpintegration_SSO {

    public static function init(): void {
        add_shortcode('wpintegration_ir_a_moodle', [__CLASS__, 'render_button']);
        add_action('admin_post_wpintegration_go_to_moodle', [__CLASS__, 'handle_redirect']);
        add_action('admin_post_nopriv_wpintegration_go_to_moodle', [__CLASS__, 'handle_redirect_guest']);
    }

    public static function render_button(array $atts): string {
        if (!is_user_logged_in()) {
            return '';
        }

        $atts = shortcode_atts([
            'curso' => '',
            'texto' => 'Ir a mi curso en Moodle',
        ], $atts);

        $url = add_query_arg([
            'action' => 'wpintegration_go_to_moodle',
            'curso'  => $atts['curso'],
            'nonce'  => wp_create_nonce('wpintegration_go_to_moodle'),
        ], admin_url('admin-post.php'));

        return sprintf(
            '<a class="button wpintegration-ir-a-moodle" href="%s">%s</a>',
            esc_url($url),
            esc_html($atts['texto'])
        );
    }

    public static function handle_redirect_guest(): void {
        wp_die('Debes iniciar sesión primero.', 'No autorizado', ['response' => 401]);
    }

    public static function handle_redirect(): void {
        if (!is_user_logged_in()) {
            self::handle_redirect_guest();
        }
        if (!wp_verify_nonce($_GET['nonce'] ?? '', 'wpintegration_go_to_moodle')) {
            wp_die('Solicitud inválida.', 'Error', ['response' => 400]);
        }

        $user = wp_get_current_user();
        $documento = self::get_documento_for_user($user->ID);

        if (empty($documento)) {
            Wpintegration_Logger::log('error', 'sso', "Usuario WP {$user->ID} sin numero de documento registrado, no se pudo generar SSO.");
            wp_die('No encontramos tu número de documento asociado a esta cuenta. Contacta a soporte.', 'No se pudo iniciar sesión en Moodle');
        }

        $result = Wpintegration_Moodle_Client::generate_sso_token($documento);

        if (!$result['ok']) {
            Wpintegration_Logger::log('error', 'sso', "Fallo al generar token SSO para documento $documento: {$result['error']}");
            wp_die('No pudimos conectar con la plataforma de cursos en este momento. Intenta de nuevo en unos minutos.', 'No se pudo iniciar sesión en Moodle');
        }

        $moodleurl = trailingslashit(get_option('wpintegration_moodle_url', ''));
        $token = $result['data']['token'];

        $curso = sanitize_text_field($_GET['curso'] ?? '');
        $returnurl = $curso && ctype_digit($curso) ? '/course/view.php?id=' . $curso : '/my/';

        $target = $moodleurl . 'local/wpintegration/sso.php?' . http_build_query([
            'token'     => $token,
            'returnurl' => $returnurl,
        ]);

        Wpintegration_Logger::log('info', 'sso', "SSO generado para documento $documento, redirigiendo a Moodle.");
        wp_redirect($target);
        exit;
    }

    private static function get_documento_for_user(int $wp_user_id): string {
        $orders = wc_get_orders([
            'customer_id' => $wp_user_id,
            'limit'       => 1,
            'orderby'     => 'date',
            'order'       => 'DESC',
            'status'      => 'completed',
        ]);

        if (empty($orders)) {
            return '';
        }

        return Wpintegration_Checkout_Fields::get_documento_from_order($orders[0]);
    }
}
