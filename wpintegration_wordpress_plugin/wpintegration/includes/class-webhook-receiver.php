<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Tarea "Consumo de sincronizacion de cursos" de la Fase 4.
 *
 * Expone /wp-json/wpintegration/v1/webhook, que es la URL que se configura
 * en el plugin de Moodle. Valida la firma HMAC para asegurarse de que la
 * notificacion realmente viene de Moodle y no de un tercero.
 *
 * Los cursos recibidos se guardan en la tabla de
 * Wpintegration_Course_Catalog (NO se crea contenido publico duplicado en
 * WordPress).
 */
class Wpintegration_Webhook_Receiver {

    public static function init(): void {
        add_action('rest_api_init', [__CLASS__, 'register_routes']);
    }

    public static function register_routes(): void {
        register_rest_route('wpintegration/v1', '/webhook', [
            'methods'             => 'POST',
            'callback'            => [__CLASS__, 'handle_webhook'],
            'permission_callback' => '__return_true', // La seguridad va por firma HMAC, no por permisos de WP.
        ]);
    }

    public static function handle_webhook(WP_REST_Request $request) {
        $secret = get_option('wpintegration_webhook_secret', '');
        $signature = $request->get_header('x-wpintegration-signature');
        $body = $request->get_body();

        if (empty($secret) || empty($signature)) {
            Wpintegration_Logger::log('error', 'webhook', 'Webhook recibido sin firma o sin secreto configurado.');
            return new WP_REST_Response(['error' => 'unauthorized'], 401);
        }

        $expected = hash_hmac('sha256', $body, $secret);
        if (!hash_equals($expected, $signature)) {
            Wpintegration_Logger::log('error', 'webhook', 'Firma invalida en webhook recibido.');
            return new WP_REST_Response(['error' => 'invalid signature'], 401);
        }

        $payload = json_decode($body, true);
        if (!is_array($payload) || empty($payload['event'])) {
            return new WP_REST_Response(['error' => 'invalid payload'], 400);
        }

        switch ($payload['event']) {
            case 'course_updated':
                self::handle_course_updated((int) ($payload['course_id'] ?? 0));
                break;
            case 'user_enrolled':
                Wpintegration_Logger::log(
                    'info',
                    'webhook',
                    "Aviso de matricula recibido: user_id {$payload['user_id']} en course_id {$payload['course_id']}."
                );
                break;
            default:
                Wpintegration_Logger::log('info', 'webhook', 'Evento no manejado: ' . $payload['event']);
        }

        return new WP_REST_Response(['status' => 'ok'], 200);
    }

    private static function handle_course_updated(int $course_id): void {
        if (!$course_id) {
            return;
        }
        $result = Wpintegration_Moodle_Client::get_updated_courses(time() - DAY_IN_SECONDS);
        if (!$result['ok']) {
            Wpintegration_Logger::log('error', 'webhook', "No se pudo obtener detalle del curso $course_id: {$result['error']}");
            return;
        }

        foreach ($result['data']['courses'] ?? [] as $course) {
            if ((int) $course['course_id'] === $course_id) {
                self::upsert_course($course);
                return;
            }
        }
    }

    /**
     * Guarda/actualiza el curso en el catalogo interno (tabla propia).
     * Publico para que la sincronizacion manual tambien lo use.
     */
    public static function upsert_course(array $course): void {
        Wpintegration_Course_Catalog::upsert($course);
        Wpintegration_Logger::log('info', 'webhook', "Curso sincronizado: {$course['fullname']} (course_id {$course['course_id']}).");
    }
}
