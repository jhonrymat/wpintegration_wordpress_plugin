<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Pequeno cliente para llamar a webservice/rest/server.php de Moodle,
 * usando las funciones de local_wpintegration ya probadas en la Fase 3
 * (get_updated_courses, enrol_user, generate_sso_token).
 */
class Wpintegration_Moodle_Client {

    private static function base_url(): string {
        return trailingslashit(get_option('wpintegration_moodle_url', ''));
    }

    private static function token(): string {
        return get_option('wpintegration_moodle_token', '');
    }

    /**
     * Llama a una funcion del webservice de Moodle.
     *
     * @return array{ok: bool, data: mixed, error: string|null}
     */
    public static function call(string $function, array $params = []): array {
        $baseurl = self::base_url();
        $token = self::token();

        if (empty($baseurl) || empty($token)) {
            return ['ok' => false, 'data' => null, 'error' => 'URL o token de Moodle no configurados.'];
        }

        $body = array_merge($params, [
            'wstoken'           => $token,
            'moodlewsrestformat'=> 'json',
            'wsfunction'        => $function,
        ]);

        $response = wp_remote_post($baseurl . 'webservice/rest/server.php', [
            'timeout' => 15,
            'body'    => $body,
        ]);

        if (is_wp_error($response)) {
            $error = $response->get_error_message();
            Wpintegration_Logger::log('error', 'moodle_client', "$function -> $error");
            return ['ok' => false, 'data' => null, 'error' => $error];
        }

        $code = wp_remote_retrieve_response_code($response);
        $decoded = json_decode(wp_remote_retrieve_body($response), true);

        // Moodle devuelve HTTP 200 incluso en errores de negocio; el error
        // real viene en el cuerpo como "exception"/"errorcode".
        if (is_array($decoded) && isset($decoded['exception'])) {
            $msg = $decoded['message'] ?? 'Error desconocido de Moodle';
            Wpintegration_Logger::log('error', 'moodle_client', "$function -> $msg");
            return ['ok' => false, 'data' => null, 'error' => $msg];
        }

        if ($code !== 200) {
            Wpintegration_Logger::log('error', 'moodle_client', "$function -> HTTP $code");
            return ['ok' => false, 'data' => null, 'error' => "HTTP $code"];
        }

        return ['ok' => true, 'data' => $decoded, 'error' => null];
    }

    public static function get_updated_courses(int $since): array {
        return self::call('local_wpintegration_get_updated_courses', ['since' => $since]);
    }

    public static function enrol_user(string $documento, string $firstname, string $lastname, string $email, int $courseid): array {
        return self::call('local_wpintegration_enrol_user', [
            'documento' => $documento,
            'firstname' => $firstname,
            'lastname'  => $lastname,
            'email'     => $email,
            'course_id' => $courseid,
        ]);
    }

    public static function generate_sso_token(string $username): array {
        return self::call('local_wpintegration_generate_sso_token', ['username' => $username]);
    }

    /**
     * Funcion NATIVA de Moodle (core_enrol_get_enrolled_users) - hay que
     * agregarla al servicio web en Moodle, igual que las demas. Devuelve
     * todos los usuarios matriculados en un curso, sin importar como
     * llegaron ahi (compra en WordPress, ventanilla, o matricula manual
     * previa a este proyecto).
     */
    public static function get_enrolled_users(int $course_id): array {
        return self::call('core_enrol_get_enrolled_users', [
            'courseid' => $course_id,
        ]);
    }

    /**
     * Funcion NATIVA de Moodle (core_user_update_users) - ya deberia estar
     * en el servicio (se agrego en la Fase 3). Cambia el username de un
     * usuario existente, identificado por su ID de Moodle.
     */
    public static function update_username(int $moodle_userid, string $nuevo_documento): array {
        return self::call('core_user_update_users', [
            'users' => [[
                'id'       => $moodle_userid,
                'username' => strtolower(trim($nuevo_documento)),
            ]],
        ]);
    }

    /**
     * Funcion PERSONALIZADA (hay que agregarla al plugin de Moodle):
     * devuelve los cursos hijo vinculados a un metacurso via meta-enlace.
     */
    public static function get_metacourse_children(int $metacurso_id): array {
        return self::call('local_wpintegration_get_metacourse_children', [
            'metacurso_id' => $metacurso_id,
        ]);
    }
}
