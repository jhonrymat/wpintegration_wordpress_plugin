<?php
/**
 * Plugin Name: Integración Moodle - WordPress
 * Description: Sincronización de cursos, matrícula automática (individual, por paquete/metacurso, y progresiva por variación) y SSO con Moodle, disparado por WooCommerce. Reemplazo propio de Edwiser Bridge.
 * Version: 0.2.0
 * Author: Equipo interno
 * Text Domain: wpintegration
 */

if (!defined('ABSPATH')) {
    exit; // Nunca acceder directo a este archivo.
}

define('WPINTEGRATION_VERSION', '0.2.0');
define('WPINTEGRATION_DIR', plugin_dir_path(__FILE__));
define('WPINTEGRATION_URL', plugin_dir_url(__FILE__));

require_once WPINTEGRATION_DIR . 'includes/class-logger.php';
require_once WPINTEGRATION_DIR . 'includes/class-settings.php';
require_once WPINTEGRATION_DIR . 'includes/class-moodle-client.php';
require_once WPINTEGRATION_DIR . 'includes/class-checkout-fields.php';
require_once WPINTEGRATION_DIR . 'includes/class-course-catalog.php';
require_once WPINTEGRATION_DIR . 'includes/class-course-catalog-admin.php';
require_once WPINTEGRATION_DIR . 'includes/class-webhook-receiver.php';
require_once WPINTEGRATION_DIR . 'includes/class-programs.php';
require_once WPINTEGRATION_DIR . 'includes/class-progress.php';
require_once WPINTEGRATION_DIR . 'includes/class-progress-admin.php';
require_once WPINTEGRATION_DIR . 'includes/class-unidentified.php';
require_once WPINTEGRATION_DIR . 'includes/class-unidentified-admin.php';
require_once WPINTEGRATION_DIR . 'includes/class-variation-meta.php';
require_once WPINTEGRATION_DIR . 'includes/class-enrollment-engine.php';
require_once WPINTEGRATION_DIR . 'includes/class-order-listener.php';
require_once WPINTEGRATION_DIR . 'includes/class-sso.php';
require_once WPINTEGRATION_DIR . 'includes/class-reconciliation.php';

/**
 * Al activar el plugin: crear todas las tablas propias si no existen, y
 * programar la reconciliación diaria con Moodle.
 */
function wpintegration_activate() {
    Wpintegration_Logger::create_table();
    Wpintegration_Course_Catalog::create_table();
    Wpintegration_Programs::create_table();
    Wpintegration_Progress::create_table();
    Wpintegration_Reconciliation::schedule();
}
register_activation_hook(__FILE__, 'wpintegration_activate');

/**
 * Al desactivar: cancelar el evento programado, para no dejar cron
 * "fantasma" corriendo si el plugin ya no está activo.
 */
function wpintegration_deactivate() {
    Wpintegration_Reconciliation::unschedule();
}
register_deactivation_hook(__FILE__, 'wpintegration_deactivate');

/**
 * Arranca todos los componentes del plugin una vez WordPress y los demas
 * plugins (WooCommerce incluido) ya cargaron.
 */
function wpintegration_init() {
    // Asegura que las tablas existan aunque el plugin ya estuviera activo
    // desde antes de agregar estas funcionalidades (no requiere
    // desactivar/reactivar para que aparezcan).
    if (get_option('wpintegration_tables_v4') !== 'created') {
        Wpintegration_Course_Catalog::create_table();
        Wpintegration_Programs::create_table();
        Wpintegration_Progress::create_table();
        Wpintegration_Unidentified::create_table();
        update_option('wpintegration_tables_v4', 'created');
    }

    if (!class_exists('WooCommerce')) {
        add_action('admin_notices', function () {
            echo '<div class="notice notice-warning"><p><strong>Integración Moodle - WordPress:</strong> WooCommerce no está activo. El plugin funciona, pero la matrícula automática por compra no se disparará hasta que WooCommerce esté instalado y activo.</p></div>';
        });
    }

    // Si el plugin ya estaba activo desde antes de agregar la
    // reconciliación, esto la programa igual sin requerir desactivar/
    // reactivar.
    Wpintegration_Reconciliation::schedule();

    Wpintegration_Settings::init();
    Wpintegration_Checkout_Fields::init();
    Wpintegration_Course_Catalog_Admin::init();
    Wpintegration_Programs::init();
    Wpintegration_Progress_Admin::init();
    Wpintegration_Unidentified_Admin::init();
    Wpintegration_Variation_Meta::init();
    Wpintegration_Order_Listener::init();
    Wpintegration_Webhook_Receiver::init();
    Wpintegration_SSO::init();
    Wpintegration_Reconciliation::init();
}
add_action('plugins_loaded', 'wpintegration_init');
