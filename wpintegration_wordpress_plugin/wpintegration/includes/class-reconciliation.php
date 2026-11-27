<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Resuelve el vacio de "estudiantes que no pasaron por WordPress": trae
 * de Moodle quien esta matriculado en cada curso de cada Programa, y
 * actualiza (o crea) su fila en la tabla de Progreso segun lo que
 * encuentra - sin importar si llegaron por compra en WordPress, por
 * ventanilla, o si ya estaban ahi desde antes de este proyecto.
 *
 * Filosofia importante: el indice de progreso SOLO avanza, nunca
 * retrocede automaticamente. Si algo raro pasa (ej. Moodle no responde a
 * medias), nunca queremos "borrar" avance real que ya estaba registrado.
 */
class Wpintegration_Reconciliation {

    const CRON_HOOK = 'wpintegration_daily_reconciliation';

    public static function init(): void {
        add_action(self::CRON_HOOK, [__CLASS__, 'run']);
    }

    public static function schedule(): void {
        if (wp_next_scheduled(self::CRON_HOOK)) {
            return;
        }
        // Primera ejecucion: la proxima medianoche (hora del sitio).
        $next_midnight = strtotime('tomorrow midnight', current_time('timestamp'));
        wp_schedule_event($next_midnight, 'daily', self::CRON_HOOK);
    }

    public static function unschedule(): void {
        $timestamp = wp_next_scheduled(self::CRON_HOOK);
        if ($timestamp) {
            wp_unschedule_event($timestamp, self::CRON_HOOK);
        }
    }

    /**
     * Corre la reconciliacion completa, para todos los programas.
     * Publico para que tambien lo use el boton "Reconciliar ahora".
     */
    public static function run(): array {
        $programas = Wpintegration_Programs::get_all();
        $resumen = ['actualizados' => 0];
        $no_identificados = [];

        foreach ($programas as $programa) {
            $resultado = self::reconciliar_programa($programa);
            $resumen['actualizados'] += $resultado['actualizados'];
            $no_identificados = array_merge($no_identificados, $resultado['no_identificados']);
        }

        Wpintegration_Unidentified::replace_all($no_identificados);

        update_option('wpintegration_last_reconciliation', current_time('mysql'));

        Wpintegration_Logger::log(
            'info',
            'reconciliation',
            "Reconciliación completa: {$resumen['actualizados']} estudiante(s) actualizados. " . count($no_identificados) . ' username(s) no identificados como documento.'
        );

        $resumen['no_identificados_count'] = count($no_identificados);
        return $resumen;
    }

    private static function reconciliar_programa($programa): array {
        $cursos = $programa->cursos_orden;
        $actualizados = 0;
        $no_identificados = [];

        if (empty($cursos)) {
            return ['actualizados' => 0, 'no_identificados' => []];
        }

        // Paso 1: para cada curso del programa (en orden), traer quien esta
        // matriculado. Vamos armando, por username, hasta que posicion
        // (indice) de la secuencia llega matriculado de forma continua.
        $matriculas_por_usuario = []; // username => [course_index => true]

        foreach ($cursos as $posicion => $course_id) {
            $result = Wpintegration_Moodle_Client::get_enrolled_users((int) $course_id);
            if (!$result['ok']) {
                Wpintegration_Logger::log('error', 'reconciliation', "No se pudo consultar matriculados del curso $course_id (programa '{$programa->nombre}'): {$result['error']}");
                continue;
            }

            foreach ($result['data'] as $user) {
                $username = strtolower(trim($user['username'] ?? ''));
                if ($username === '') {
                    continue;
                }
                if (!ctype_digit($username)) {
                    // No parece un numero de documento - se reporta para
                    // revision manual en vez de ignorarse en silencio.
                    $no_identificados[] = [
                        'moodle_userid' => (int) ($user['id'] ?? 0),
                        'username' => $username,
                        'fullname' => trim(($user['firstname'] ?? '') . ' ' . ($user['lastname'] ?? '')),
                        'course_id' => $course_id,
                        'programa' => $programa->nombre,
                    ];
                    continue;
                }
                $matriculas_por_usuario[$username][$posicion] = true;
            }
        }

        $total_cursos = count($cursos);
        $tamano_bloque = !empty($programa->semestres) ? (int) ceil($total_cursos / count($programa->semestres)) : 0;

        // Paso 2: por cada estudiante encontrado, calcular cuantos cursos
        // consecutivos desde el inicio tiene matriculados, y actualizar
        // progreso (mensual, semestral equivalente, y completo si aplica).
        foreach ($matriculas_por_usuario as $username => $posiciones) {
            $consecutivos = 0;
            while (isset($posiciones[$consecutivos])) {
                $consecutivos++;
            }

            if ($consecutivos === 0) {
                continue; // Matriculado en algo fuera de secuencia desde el inicio; no se puede inferir progreso lineal.
            }

            // Si tiene matriculas fuera de la racha inicial, se deja
            // constancia (no bloquea, solo informa).
            if (count($posiciones) > $consecutivos) {
                Wpintegration_Logger::log(
                    'info',
                    'reconciliation',
                    "Documento $username: matrícula no secuencial detectada en '{$programa->nombre}' (matriculado en cursos fuera de orden). Se usó el avance continuo desde el inicio ($consecutivos) para no adivinar."
                );
            }

            $avanzo = false;

            // Mensual: 1 bloque = 1 curso.
            $avanzo = self::actualizar_si_mayor($username, $programa, 'mensual', $consecutivos) || $avanzo;

            // Semestral (equivalente, aunque no exista metacurso de
            // semestre todavia): agrupa de a "tamano_bloque".
            if ($tamano_bloque > 0) {
                $indice_semestral = intdiv($consecutivos, $tamano_bloque);
                $avanzo = self::actualizar_si_mayor($username, $programa, 'semestral', $indice_semestral) || $avanzo;
            }

            // Completo: si esta matriculado en la secuencia completa.
            if ($consecutivos >= $total_cursos) {
                $avanzo = self::actualizar_si_mayor($username, $programa, 'completo', 1) || $avanzo;
            }

            if ($avanzo) {
                $actualizados++;
            }
        }

        return ['actualizados' => $actualizados, 'no_identificados' => $no_identificados];
    }

    /**
     * Solo actualiza si el nuevo indice es MAYOR al que ya habia
     * registrado (nunca retrocede automaticamente).
     */
    private static function actualizar_si_mayor(string $documento, $programa, string $tipo_plan, int $nuevo_indice): bool {
        if ($nuevo_indice <= 0) {
            return false;
        }
        $actual = Wpintegration_Progress::get_indice_actual($documento, (int) $programa->id, $tipo_plan);
        if ($nuevo_indice <= $actual) {
            return false;
        }

        // Avanza de a uno, dejando registro en el historial de cada paso
        // (asi el historial sigue siendo coherente con "avanzar()").
        for ($i = $actual; $i < $nuevo_indice; $i++) {
            $bloques = $tipo_plan === 'semestral' ? $programa->semestres
                : ($tipo_plan === 'mensual' ? $programa->cursos_orden : [(int) $programa->metacurso_id]);
            $course_id = $bloques[$i] ?? 0;
            Wpintegration_Progress::avanzar($documento, (int) $programa->id, $tipo_plan, (int) $course_id);
        }

        return true;
    }
}
