<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Punto unico de entrada para "esta persona pago/renovo algo, matricula
 * lo que corresponda". Lo usan tanto el listener de pedidos como (si
 * aplica) el de renovaciones de suscripcion - misma logica, sin duplicar
 * codigo.
 */
class Wpintegration_Enrollment_Engine {

    /**
     * @param int $variation_id 0 si el producto no tiene variaciones
     *                          (compatibilidad con el mecanismo anterior
     *                          basado en SKU del producto simple).
     * @return bool true si se matriculo correctamente (o si ya no habia
     *              nada pendiente por hacer); false si hubo un error real
     *              que amerita reintentar mas tarde.
     */
    public static function process(
        string $documento,
        string $firstname,
        string $lastname,
        string $email,
        WC_Product $product,
        int $variation_id,
        string $context_log
    ): bool {
        if ($variation_id) {
            return self::process_variation($documento, $firstname, $lastname, $email, $variation_id, $context_log);
        }
        return self::process_simple_product($documento, $firstname, $lastname, $email, $product, $context_log);
    }

    /**
     * Compatibilidad con productos SIN variaciones: se sigue usando el
     * SKU directo como course_id, matriculando una sola vez (equivalente
     * a un plan "completo").
     */
    private static function process_simple_product(string $documento, string $firstname, string $lastname, string $email, WC_Product $product, string $context_log): bool {
        $sku = $product->get_sku();
        if (empty($sku) || !ctype_digit((string) $sku)) {
            Wpintegration_Logger::log('error', $context_log, "Producto '{$product->get_name()}' sin SKU válido (course_id). No se pudo matricular a documento $documento.");
            return false;
        }
        return self::enrol_and_log($documento, $firstname, $lastname, $email, (int) $sku, $context_log);
    }

    private static function process_variation(string $documento, string $firstname, string $lastname, string $email, int $variation_id, string $context_log): bool {
        $programa_id = Wpintegration_Variation_Meta::get_programa_id($variation_id);
        $tipo_plan = Wpintegration_Variation_Meta::get_tipo_plan($variation_id);

        if (!$programa_id) {
            Wpintegration_Logger::log('error', $context_log, "La variación #$variation_id no tiene un Programa vinculado. Ve a editar el producto y vincúlala en Programas Moodle.");
            return false;
        }

        $programa = Wpintegration_Programs::get($programa_id);
        if (!$programa) {
            Wpintegration_Logger::log('error', $context_log, "El programa #$programa_id vinculado a la variación #$variation_id ya no existe.");
            return false;
        }

        switch ($tipo_plan) {
            case 'completo':
                return self::procesar_completo($documento, $firstname, $lastname, $email, $programa, $context_log);
            case 'semestral':
                return self::procesar_progresivo($documento, $firstname, $lastname, $email, $programa, 'semestral', $programa->semestres, $context_log);
            case 'mensual':
                return self::procesar_progresivo($documento, $firstname, $lastname, $email, $programa, 'mensual', $programa->cursos_orden, $context_log);
            default:
                Wpintegration_Logger::log('error', $context_log, "Tipo de plan desconocido '$tipo_plan' en variación #$variation_id.");
                return false;
        }
    }

    private static function procesar_completo(string $documento, string $firstname, string $lastname, string $email, $programa, string $context_log): bool {
        if (!$programa->metacurso_id) {
            Wpintegration_Logger::log('error', $context_log, "El programa '{$programa->nombre}' no tiene metacurso completo configurado.");
            return false;
        }
        // Se trata como un "bloque unico" para que quede registrado en la
        // misma tabla de progreso que semestral/mensual, y asi el panel de
        // Progreso de estudiantes pueda mostrar tambien estas matriculas.
        return self::procesar_progresivo($documento, $firstname, $lastname, $email, $programa, 'completo', [(int) $programa->metacurso_id], $context_log);
    }

    /**
     * Logica compartida por "semestral" y "mensual": mira el progreso
     * previo, calcula el siguiente bloque de la lista, matricula, y
     * avanza el progreso. Si ya no quedan bloques, notifica en vez de
     * matricular de nuevo (esto SI cuenta como manejado con exito: no hay
     * nada roto, solo no habia nada que hacer).
     */
    private static function procesar_progresivo(string $documento, string $firstname, string $lastname, string $email, $programa, string $tipo_plan, array $bloques, string $context_log): bool {
        if (empty($bloques)) {
            Wpintegration_Logger::log('error', $context_log, "El programa '{$programa->nombre}' no tiene bloques configurados para el plan $tipo_plan.");
            return false;
        }

        $indice = Wpintegration_Progress::get_indice_actual($documento, (int) $programa->id, $tipo_plan);

        if ($indice >= count($bloques)) {
            self::notificar_programa_completo($documento, $programa, $tipo_plan);
            return true;
        }

        $course_id = (int) $bloques[$indice];
        $result = Wpintegration_Moodle_Client::enrol_user($documento, $firstname, $lastname, $email, $course_id);

        if ($result['ok']) {
            Wpintegration_Progress::avanzar($documento, (int) $programa->id, $tipo_plan, $course_id);
            $bloque_num = $indice + 1;
            Wpintegration_Logger::log(
                'info',
                $context_log,
                "Documento $documento matriculado en bloque $bloque_num de " . count($bloques) . " ($tipo_plan) del programa '{$programa->nombre}': course_id $course_id."
            );
            return true;
        }

        Wpintegration_Logger::log('error', $context_log, "Fallo matrícula progresiva ($tipo_plan) documento $documento, course_id $course_id: {$result['error']}");
        return false;
    }

    private static function enrol_and_log(string $documento, string $firstname, string $lastname, string $email, int $course_id, string $context_log): bool {
        $result = Wpintegration_Moodle_Client::enrol_user($documento, $firstname, $lastname, $email, $course_id);
        if ($result['ok']) {
            Wpintegration_Logger::log('info', $context_log, "Documento $documento matriculado en course_id $course_id (Moodle user_id: {$result['data']['user_id']}).");
            return true;
        }
        Wpintegration_Logger::log('error', $context_log, "Fallo matrícula documento $documento en course_id $course_id: {$result['error']}");
        return false;
    }

    /**
     * Estudiante ya curso todos los bloques del plan y la suscripcion
     * intento renovarse de nuevo. Segun lo definido: se registra en el
     * log y se avisa al administrador por correo, sin tocar la
     * suscripcion ni matricular de mas.
     */
    /**
     * Estudiante llego al final de los bloques configurados. Puede ser
     * porque de verdad ya termino TODO el programa (estado 'completo'), o
     * porque el programa aun esta en construccion y sencillamente no hay
     * mas cursos cargados todavia (estado 'construccion') - son avisos
     * muy distintos y no hay que confundirlos.
     */
    private static function notificar_programa_completo(string $documento, $programa, string $tipo_plan): void {
        $en_construccion = ($programa->estado ?? 'construccion') === 'construccion';

        if ($en_construccion) {
            $mensaje = "El documento $documento llegó al final de los bloques cargados hasta ahora ($tipo_plan) del programa '{$programa->nombre}', que sigue marcado como EN CONSTRUCCIÓN. No se le matriculó en nada nuevo porque aún no hay más cursos configurados — agrega el siguiente curso en Programas Moodle en cuanto esté listo en Moodle; no hace falta hacer nada más.";
            Wpintegration_Logger::log('info', 'enrollment_engine', $mensaje);
            return; // No se manda correo: esto es esperado mientras se construye el programa, no una alerta.
        }

        $mensaje = "El documento $documento ya completó todos los bloques ($tipo_plan) del programa '{$programa->nombre}', pero se intentó procesar un nuevo pago/renovación. Revisar manualmente qué hacer con la suscripción.";

        Wpintegration_Logger::log('error', 'enrollment_engine', $mensaje);

        $admin_email = get_option('admin_email');
        if ($admin_email) {
            wp_mail(
                $admin_email,
                '[Integración Moodle] Estudiante completó el programa - revisar suscripción',
                $mensaje
            );
        }
    }
}
