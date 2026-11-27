<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Agrega "Número de documento" como campo obligatorio del checkout.
 * Es el dato que, segun lo definido en la Fase 1, se usa como username
 * unico en Moodle.
 */
class Wpintegration_Checkout_Fields {

    const META_KEY = '_numero_documento';

    public static function init(): void {
        add_filter('woocommerce_checkout_fields', [__CLASS__, 'add_field']);
        add_action('woocommerce_checkout_process', [__CLASS__, 'validate_field']);
        add_action('woocommerce_checkout_update_order_meta', [__CLASS__, 'save_field']);
        add_action('woocommerce_admin_order_data_after_billing_address', [__CLASS__, 'show_in_admin']);

        // No dejar al azar si WooCommerce Subscriptions copia o no este
        // campo personalizado a la suscripcion y a cada renovacion:
        // lo copiamos explicitamente en ambos puntos.
        if (class_exists('WC_Subscriptions')) {
            add_action('woocommerce_checkout_subscription_created', [__CLASS__, 'copy_to_subscription'], 10, 1);
            add_action('wcs_renewal_order_created', [__CLASS__, 'copy_to_renewal'], 10, 2);
        }
    }

    /**
     * Al crearse la suscripcion (en el checkout inicial), copia el
     * documento desde el pedido a la suscripcion misma, para tener una
     * fuente confiable de la que copiar en cada renovacion futura.
     */
    public static function copy_to_subscription($subscription): void {
        $order = $subscription->get_parent();
        if (!$order) {
            return;
        }
        $doc = self::get_documento_from_order($order);
        if ($doc) {
            $subscription->update_meta_data(self::META_KEY, $doc);
            $subscription->save();
        }
    }

    /**
     * En cada renovacion, copia el documento desde la suscripcion (o, si
     * no estuviera ahi, desde el pedido original) hacia el nuevo pedido
     * de renovacion - sin esto, la matricula progresiva no sabria a quien
     * matricular en la renovacion automatica.
     */
    public static function copy_to_renewal($renewal_order, $subscription): void {
        $doc = $subscription->get_meta(self::META_KEY);
        if (!$doc) {
            $parent = $subscription->get_parent();
            if ($parent) {
                $doc = self::get_documento_from_order($parent);
            }
        }
        if ($doc) {
            $renewal_order->update_meta_data(self::META_KEY, $doc);
            $renewal_order->save();
        }
    }

    public static function add_field(array $fields): array {
        $fields['billing']['billing_numero_documento'] = [
            'label'       => 'Número de documento de identidad',
            'placeholder' => 'Ej: 1032456789',
            'required'    => true,
            'class'       => ['form-row-wide'],
            'clear'       => true,
            'priority'    => 25,
        ];
        return $fields;
    }

    public static function validate_field(): void {
        if (empty($_POST['billing_numero_documento'])) {
            wc_add_notice('Por favor ingresa tu número de documento de identidad.', 'error');
            return;
        }
        if (!preg_match('/^[A-Za-z0-9]+$/', wp_unslash($_POST['billing_numero_documento']))) {
            wc_add_notice('El número de documento solo puede contener letras y números, sin espacios.', 'error');
        }
    }

    public static function save_field(int $order_id): void {
        if (!empty($_POST['billing_numero_documento'])) {
            update_post_meta(
                $order_id,
                self::META_KEY,
                sanitize_text_field(wp_unslash($_POST['billing_numero_documento']))
            );
        }
    }

    public static function show_in_admin($order): void {
        $doc = get_post_meta($order->get_id(), self::META_KEY, true);
        if ($doc) {
            echo '<p><strong>Número de documento:</strong> ' . esc_html($doc) . '</p>';
        }
    }

    public static function get_documento_from_order($order): string {
        return (string) get_post_meta($order->get_id(), self::META_KEY, true);
    }
}
