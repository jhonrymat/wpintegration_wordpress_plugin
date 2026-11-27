<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Tarea "Flujo de registro/matricula" de la Fase 4 (ampliada para
 * variaciones, planes progresivos, reintentos y suscripciones).
 */
class Wpintegration_Order_Listener {

    public static function init(): void {
        add_action('woocommerce_order_status_completed', [__CLASS__, 'handle_order_completed']);
        add_action('woocommerce_order_status_processing', [__CLASS__, 'handle_order_completed']);

        // Gancho especifico de WooCommerce Subscriptions: se dispara tanto
        // en el pago inicial como en cada renovacion automatica. Es
        // redundante con los hooks de arriba (a proposito, por seguridad):
        // si por algun motivo el pedido de renovacion no pasa por
        // "completed"/"processing" de forma estandar, este lo cubre igual.
        // La proteccion contra doble-procesamiento evita matricular dos veces.
        if (class_exists('WC_Subscriptions')) {
            add_action('woocommerce_subscription_payment_complete', [__CLASS__, 'handle_subscription_payment_complete']);
        }

        // Boton "Reintentar matricula Moodle" en el desplegable de
        // Acciones del pedido, para cuando un fallo (ej. Moodle caido)
        // dejo el pedido sin procesar.
        add_filter('woocommerce_order_actions', [__CLASS__, 'add_retry_action']);
        add_action('woocommerce_order_action_wpintegration_retry', [__CLASS__, 'process_order_object']);
    }

    public static function handle_order_completed(int $order_id): void {
        $order = wc_get_order($order_id);
        if ($order) {
            self::process_order_object($order);
        }
    }

    public static function handle_subscription_payment_complete($subscription): void {
        $order = $subscription->get_last_order('all');
        if ($order instanceof WC_Order) {
            self::process_order_object($order);
        }
    }

    public static function add_retry_action(array $actions): array {
        $actions['wpintegration_retry'] = 'Reintentar matrícula Moodle (Integración Moodle)';
        return $actions;
    }

    /**
     * Punto unico que procesa un pedido: crea/matricula en Moodle segun
     * cada item comprado. Solo se marca como "procesado" (y por lo tanto
     * ya no se vuelve a tocar automaticamente) si TODO salio bien. Si algo
     * fallo, queda disponible para reintentar - manualmente con el boton,
     * o automaticamente si el pedido cambia de estado de nuevo.
     */
    public static function process_order_object(WC_Order $order): void {
        $order_id = $order->get_id();

        if ($order->get_meta('_wpintegration_processed') === 'yes') {
            return;
        }

        $documento = Wpintegration_Checkout_Fields::get_documento_from_order($order);
        if (empty($documento)) {
            Wpintegration_Logger::log('error', 'order_listener', "Pedido #$order_id sin numero de documento. No se pudo matricular.");
            $order->add_order_note('Integración Moodle: no se pudo matricular — falta el número de documento en este pedido.');
            return;
        }

        $firstname = $order->get_billing_first_name();
        $lastname  = $order->get_billing_last_name();
        $email     = $order->get_billing_email();

        $todo_ok = true;
        $items_procesados = 0;

        foreach ($order->get_items() as $item) {
            $product = $item->get_product();
            if (!$product) {
                continue;
            }

            $variation_id = method_exists($item, 'get_variation_id') ? (int) $item->get_variation_id() : 0;

            $ok = Wpintegration_Enrollment_Engine::process(
                $documento,
                $firstname,
                $lastname,
                $email,
                $product,
                $variation_id,
                'order_listener'
            );

            $items_procesados++;
            if (!$ok) {
                $todo_ok = false;
            }
        }

        if ($items_procesados === 0) {
            // No habia nada que matricular (ej. pedido vacio o productos
            // sin info de Moodle) - no tiene sentido reintentar esto solo.
            $order->add_order_note('Integración Moodle: este pedido no tenía ítems para matricular en Moodle.');
            $order->update_meta_data('_wpintegration_processed', 'yes');
            $order->save();
            return;
        }

        if ($todo_ok) {
            $order->update_meta_data('_wpintegration_processed', 'yes');
            $order->add_order_note('Integración Moodle: matrícula completada correctamente.');
        } else {
            // A proposito NO se marca como procesado, para poder
            // reintentar (boton manual, o el siguiente cambio de estado).
            $order->add_order_note('Integración Moodle: hubo un error al matricular. Revisa el log en Integración Moodle → Panel general, y usa la acción "Reintentar matrícula Moodle" cuando esté resuelto.');
        }
        $order->save();
    }
}
