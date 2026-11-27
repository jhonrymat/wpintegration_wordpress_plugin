<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Cada VARIACION (no el producto padre) se vincula a un Programa y a un
 * tipo de plan (completo / semestral / mensual). Esto reemplaza el uso
 * del SKU para productos con variaciones - el SKU simple solo se sigue
 * usando para productos SIN variaciones (ver enrollment-engine).
 */
class Wpintegration_Variation_Meta {

    const META_PROGRAMA = '_wpintegration_programa_id';
    const META_TIPO = '_wpintegration_tipo_plan';

    public static function init(): void {
        add_action('woocommerce_product_after_variable_attributes', [__CLASS__, 'render_fields'], 10, 3);
        add_action('woocommerce_save_product_variation', [__CLASS__, 'save_fields'], 10, 2);
    }

    public static function render_fields(int $loop, array $variation_data, WP_Post $variation): void {
        $programa_actual = get_post_meta($variation->ID, self::META_PROGRAMA, true);
        $tipo_actual = get_post_meta($variation->ID, self::META_TIPO, true);
        $programas = Wpintegration_Programs::get_all();
        ?>
        <div class="options_group wpintegration-variation-fields" style="border-top:1px dashed #ccc; padding-top:10px; margin-top:10px;">
            <p><strong>Integración Moodle</strong></p>
            <p class="form-row form-row-first">
                <label for="wpintegration_programa_<?php echo (int) $loop; ?>">Programa</label>
                <select id="wpintegration_programa_<?php echo (int) $loop; ?>" name="wpintegration_programa[<?php echo (int) $loop; ?>]" style="width:100%;">
                    <option value="">— Sin vincular —</option>
                    <?php foreach ($programas as $p) : ?>
                        <option value="<?php echo (int) $p->id; ?>" <?php selected((int) $programa_actual, (int) $p->id); ?>>
                            <?php echo esc_html($p->nombre); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </p>
            <p class="form-row form-row-last">
                <label for="wpintegration_tipo_<?php echo (int) $loop; ?>">Tipo de plan</label>
                <select id="wpintegration_tipo_<?php echo (int) $loop; ?>" name="wpintegration_tipo[<?php echo (int) $loop; ?>]" style="width:100%;">
                    <option value="completo" <?php selected($tipo_actual, 'completo'); ?>>Pago Total (programa completo)</option>
                    <option value="semestral" <?php selected($tipo_actual, 'semestral'); ?>>Pago Semestral (avanza por semestre)</option>
                    <option value="mensual" <?php selected($tipo_actual, 'mensual'); ?>>Pago Mensual (avanza por curso)</option>
                </select>
            </p>
            <?php if (empty($programas)) : ?>
                <p class="description" style="color:#a00;">Aún no hay programas creados. Ve a <strong>Ajustes → Programas Moodle</strong> para crear uno primero.</p>
            <?php endif; ?>
        </div>
        <?php
    }

    public static function save_fields(int $variation_id, int $loop): void {
        if (isset($_POST['wpintegration_programa'][$loop])) {
            update_post_meta($variation_id, self::META_PROGRAMA, (int) $_POST['wpintegration_programa'][$loop]);
        }
        if (isset($_POST['wpintegration_tipo'][$loop])) {
            update_post_meta($variation_id, self::META_TIPO, sanitize_text_field($_POST['wpintegration_tipo'][$loop]));
        }
    }

    public static function get_programa_id(int $variation_id): int {
        return (int) get_post_meta($variation_id, self::META_PROGRAMA, true);
    }

    public static function get_tipo_plan(int $variation_id): string {
        $tipo = get_post_meta($variation_id, self::META_TIPO, true);
        return $tipo ?: 'completo';
    }
}
