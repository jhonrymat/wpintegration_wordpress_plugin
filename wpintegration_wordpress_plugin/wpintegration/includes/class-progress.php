<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Memoria de avance: por cada (documento, programa, tipo de plan), guarda
 * cuantos bloques ya se le asignaron. Es lo que le permite al sistema
 * responder "¿que le toca ahora a esta persona?" en cada compra o
 * renovacion, sin depender de que el estudiante o el admin lo recuerden.
 */
class Wpintegration_Progress {

    public static function table_name(): string {
        global $wpdb;
        return $wpdb->prefix . 'wpintegration_progress';
    }

    public static function create_table(): void {
        global $wpdb;
        $table = self::table_name();
        $charset = $wpdb->get_charset_collate();

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $sql = "CREATE TABLE {$table} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            documento VARCHAR(50) NOT NULL,
            programa_id BIGINT UNSIGNED NOT NULL,
            tipo_plan VARCHAR(20) NOT NULL,
            indice_actual INT NOT NULL DEFAULT 0,
            historial LONGTEXT NULL,
            updated_at DATETIME NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY documento_programa_tipo (documento, programa_id, tipo_plan)
        ) {$charset};";

        dbDelta($sql);
    }

    private static function get_row(string $documento, int $programa_id, string $tipo_plan) {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM " . self::table_name() . " WHERE documento = %s AND programa_id = %d AND tipo_plan = %s",
            $documento, $programa_id, $tipo_plan
        ));
    }

    /**
     * Cuantos bloques ya se le asignaron a esta persona en este programa
     * y este tipo de plan (0 = ninguno todavia).
     */
    public static function get_indice_actual(string $documento, int $programa_id, string $tipo_plan): int {
        $row = self::get_row($documento, $programa_id, $tipo_plan);
        return $row ? (int) $row->indice_actual : 0;
    }

    /**
     * Registra que se le acaba de asignar un bloque mas (avanza el indice).
     */
    public static function avanzar(string $documento, int $programa_id, string $tipo_plan, int $course_id_asignado): void {
        global $wpdb;
        $row = self::get_row($documento, $programa_id, $tipo_plan);

        $historial = $row ? json_decode((string) $row->historial, true) : [];
        if (!is_array($historial)) {
            $historial = [];
        }
        $historial[] = ['course_id' => $course_id_asignado, 'fecha' => current_time('mysql')];

        $nuevo_indice = ($row ? (int) $row->indice_actual : 0) + 1;

        if ($row) {
            $wpdb->update(self::table_name(), [
                'indice_actual' => $nuevo_indice,
                'historial'     => wp_json_encode($historial),
                'updated_at'    => current_time('mysql'),
            ], ['id' => $row->id]);
        } else {
            $wpdb->insert(self::table_name(), [
                'documento'     => $documento,
                'programa_id'   => $programa_id,
                'tipo_plan'     => $tipo_plan,
                'indice_actual' => $nuevo_indice,
                'historial'     => wp_json_encode($historial),
                'updated_at'    => current_time('mysql'),
            ]);
        }
    }

    public static function get_historial(string $documento, int $programa_id, string $tipo_plan): array {
        $row = self::get_row($documento, $programa_id, $tipo_plan);
        if (!$row) {
            return [];
        }
        $historial = json_decode((string) $row->historial, true);
        return is_array($historial) ? $historial : [];
    }

    /**
     * Todas las filas de progreso, opcionalmente filtradas por documento
     * (busqueda parcial). Usado por el panel "Progreso de estudiantes".
     */
    public static function get_all(string $search = ''): array {
        global $wpdb;
        $table = self::table_name();
        if ($search !== '') {
            return $wpdb->get_results($wpdb->prepare(
                "SELECT * FROM {$table} WHERE documento LIKE %s ORDER BY updated_at DESC",
                '%' . $wpdb->esc_like($search) . '%'
            ));
        }
        return $wpdb->get_results("SELECT * FROM {$table} ORDER BY updated_at DESC");
    }
}
