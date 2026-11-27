<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Registro simple de actividad (para la "vista de logs" del plan de trabajo).
 * Guarda en una tabla propia para no llenar de ruido las opciones de WP.
 */
class Wpintegration_Logger {

    public static function table_name(): string {
        global $wpdb;
        return $wpdb->prefix . 'wpintegration_logs';
    }

    public static function create_table(): void {
        global $wpdb;
        $table = self::table_name();
        $charset = $wpdb->get_charset_collate();

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $sql = "CREATE TABLE {$table} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            created_at DATETIME NOT NULL,
            level VARCHAR(20) NOT NULL,
            context VARCHAR(60) NOT NULL,
            message TEXT NOT NULL,
            PRIMARY KEY (id)
        ) {$charset};";

        dbDelta($sql);
    }

    /**
     * @param string $level   'info' | 'error'
     * @param string $context ej. 'order_listener', 'webhook', 'sso'
     */
    public static function log(string $level, string $context, string $message): void {
        global $wpdb;
        $wpdb->insert(self::table_name(), [
            'created_at' => current_time('mysql'),
            'level'      => $level,
            'context'    => $context,
            'message'    => $message,
        ]);
    }

    public static function get_recent(int $limit = 50): array {
        global $wpdb;
        $table = self::table_name();
        return $wpdb->get_results(
            $wpdb->prepare("SELECT * FROM {$table} ORDER BY id DESC LIMIT %d", $limit)
        );
    }
}
