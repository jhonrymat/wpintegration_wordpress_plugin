<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Estudiantes matriculados en Moodle cuyo username no parece un numero de
 * documento (asi que la reconciliacion no pudo rastrear su progreso).
 * Vive en tabla propia (no en un option) para poder buscar y paginar de
 * verdad con cientos de registros.
 */
class Wpintegration_Unidentified {

    public static function table_name(): string {
        global $wpdb;
        return $wpdb->prefix . 'wpintegration_unidentified';
    }

    public static function create_table(): void {
        global $wpdb;
        $table = self::table_name();
        $charset = $wpdb->get_charset_collate();

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $sql = "CREATE TABLE {$table} (
            moodle_userid BIGINT UNSIGNED NOT NULL,
            username VARCHAR(100) NOT NULL,
            fullname VARCHAR(255) NULL,
            course_id BIGINT UNSIGNED NULL,
            programa_nombre VARCHAR(255) NULL,
            detected_at DATETIME NOT NULL,
            PRIMARY KEY (moodle_userid)
        ) {$charset};";

        dbDelta($sql);
    }

    /**
     * Se reconstruye completa en cada corrida de reconciliacion (es un
     * reporte del estado ACTUAL, no un historial). Los que ya se
     * corrigieron manualmente entre una corrida y otra no vuelven a
     * aparecer porque su username ya seria numerico y no calificaria.
     */
    public static function replace_all(array $rows): void {
        global $wpdb;
        $table = self::table_name();
        $wpdb->query("TRUNCATE TABLE {$table}");

        foreach ($rows as $row) {
            $wpdb->replace($table, [
                'moodle_userid'   => (int) $row['moodle_userid'],
                'username'        => $row['username'],
                'fullname'        => $row['fullname'],
                'course_id'       => (int) $row['course_id'],
                'programa_nombre' => $row['programa'],
                'detected_at'     => current_time('mysql'),
            ]);
        }
    }

    public static function count(string $search = ''): int {
        global $wpdb;
        $table = self::table_name();
        if ($search !== '') {
            return (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$table} WHERE username LIKE %s OR fullname LIKE %s",
                '%' . $wpdb->esc_like($search) . '%',
                '%' . $wpdb->esc_like($search) . '%'
            ));
        }
        return (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table}");
    }

    public static function get_page(string $search = '', int $page = 1, int $per_page = 30): array {
        global $wpdb;
        $table = self::table_name();
        $offset = max(0, ($page - 1) * $per_page);

        if ($search !== '') {
            return $wpdb->get_results($wpdb->prepare(
                "SELECT * FROM {$table} WHERE username LIKE %s OR fullname LIKE %s ORDER BY fullname ASC LIMIT %d OFFSET %d",
                '%' . $wpdb->esc_like($search) . '%',
                '%' . $wpdb->esc_like($search) . '%',
                $per_page,
                $offset
            ));
        }
        return $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$table} ORDER BY fullname ASC LIMIT %d OFFSET %d",
            $per_page,
            $offset
        ));
    }

    public static function remove(int $moodle_userid): void {
        global $wpdb;
        $wpdb->delete(self::table_name(), ['moodle_userid' => $moodle_userid]);
    }
}
