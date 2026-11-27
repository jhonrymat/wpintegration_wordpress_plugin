<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Responde la pregunta "¿a este estudiante qué le hace falta?" — la tabla
 * de progreso ya existia (Wpintegration_Progress), pero no habia pantalla
 * para consultarla. Este es ese panel.
 */
class Wpintegration_Progress_Admin {

    public static function init(): void {
        add_action('admin_menu', [__CLASS__, 'add_menu']);
        add_action('admin_post_wpintegration_reconcile_now', [__CLASS__, 'handle_reconcile_now']);
    }

    public static function handle_reconcile_now(): void {
        if (!current_user_can('manage_woocommerce')) {
            wp_die('No autorizado.');
        }
        check_admin_referer('wpintegration_reconcile_now');

        $resumen = Wpintegration_Reconciliation::run();

        wp_safe_redirect(admin_url('admin.php?page=wpintegration-progress&reconciled=1&count=' . (int) $resumen['actualizados']));
        exit;
    }

    public static function add_menu(): void {
        add_submenu_page(
            'wpintegration',
            'Progreso de estudiantes',
            'Progreso de estudiantes',
            'manage_woocommerce',
            'wpintegration-progress',
            [__CLASS__, 'render_page']
        );
    }

    private static function nombre_curso(int $course_id): string {
        global $wpdb;
        $table = Wpintegration_Course_Catalog::table_name();
        $nombre = $wpdb->get_var($wpdb->prepare("SELECT fullname FROM {$table} WHERE course_id = %d", $course_id));
        return $nombre ? $nombre : "course_id $course_id (no sincronizado)";
    }

    public static function render_page(): void {
        if (!current_user_can('manage_woocommerce')) {
            return;
        }

        $search = sanitize_text_field($_GET['s'] ?? '');
        $rows = Wpintegration_Progress::get_all($search);
        $last_run = get_option('wpintegration_last_reconciliation', '');
        $pendientes = Wpintegration_Unidentified::count();
        ?>
        <div class="wrap">
            <h1>Progreso de estudiantes</h1>
            <p class="description">Por cada documento y programa, cuántos bloques ya se asignaron y cuál es el siguiente pendiente. Incluye los 3 tipos de plan (completo, semestral, mensual).</p>

            <?php if (isset($_GET['reconciled'])) : ?>
                <div class="notice notice-success"><p>Reconciliación ejecutada — <?php echo (int) ($_GET['count'] ?? 0); ?> estudiante(s) actualizados.</p></div>
            <?php endif; ?>

            <div style="background:#fff; border:1px solid #ccd0d4; padding:14px 18px; margin:16px 0; max-width:900px;">
                <h2 style="margin-top:0;">Reconciliación con Moodle</h2>
                <p class="description">
                    Trae de Moodle quién está realmente matriculado en cada curso de cada programa —
                    incluye estudiantes que pagaron en ventanilla o que ya estaban matriculados antes
                    de este proyecto, no solo los que compraron por WordPress.
                    Corre automáticamente todos los días a medianoche.
                </p>
                <p>
                    <strong>Última ejecución:</strong>
                    <?php echo $last_run ? esc_html($last_run) : 'Nunca (se ejecutará en la próxima medianoche, o usa el botón para probarla ahora)'; ?>
                </p>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <?php wp_nonce_field('wpintegration_reconcile_now'); ?>
                    <input type="hidden" name="action" value="wpintegration_reconcile_now" />
                    <?php submit_button('Reconciliar ahora', 'secondary', 'submit', false); ?>
                </form>
                <p class="description" style="margin-top:8px;">⚠ Puede tardar varios minutos si hay muchos cursos y estudiantes — no cierres la pestaña.</p>

                <?php if ($pendientes > 0) : ?>
                    <hr />
                    <p>
                        <strong>⚠ <?php echo (int) $pendientes; ?> estudiante(s) con username que no parece número de documento</strong>
                        — no se pudieron rastrear en el progreso.
                        <a href="<?php echo esc_url(admin_url('admin.php?page=wpintegration-unidentified')); ?>" class="button button-small">Buscar y corregir</a>
                    </p>
                <?php endif; ?>
            </div>

            <form method="get" style="margin: 14px 0;">
                <input type="hidden" name="page" value="wpintegration-progress" />
                <input type="text" name="s" value="<?php echo esc_attr($search); ?>" placeholder="Buscar por número de documento…" class="regular-text" />
                <button type="submit" class="button">Buscar</button>
                <?php if ($search) : ?>
                    <a href="<?php echo esc_url(admin_url('admin.php?page=wpintegration-progress')); ?>" class="button">Limpiar</a>
                <?php endif; ?>
            </form>

            <table class="widefat striped">
                <thead>
                    <tr>
                        <th>Documento</th>
                        <th>Programa</th>
                        <th>Plan</th>
                        <th>Avance</th>
                        <th>Siguiente pendiente</th>
                        <th>Última actualización</th>
                        <th>Historial</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (empty($rows)) : ?>
                    <tr><td colspan="7">No hay registros de progreso todavía. Aparecerán aquí en cuanto se procese la primera compra de un plan vinculado a un Programa.</td></tr>
                <?php else : foreach ($rows as $idx => $row) :
                    $programa = Wpintegration_Programs::get((int) $row->programa_id);
                    if (!$programa) {
                        continue;
                    }

                    $bloques = $row->tipo_plan === 'semestral' ? $programa->semestres
                        : ($row->tipo_plan === 'mensual' ? $programa->cursos_orden : [(int) $programa->metacurso_id]);
                    $total = count($bloques);
                    $indice = (int) $row->indice_actual;
                    $sin_configurar = $total === 0;
                    $completo = !$sin_configurar && $indice >= $total;

                    $tipo_label = ['completo' => 'Total', 'semestral' => 'Semestral', 'mensual' => 'Mensual'][$row->tipo_plan] ?? $row->tipo_plan;
                    $historial = Wpintegration_Progress::get_historial($row->documento, (int) $row->programa_id, $row->tipo_plan);
                    ?>
                    <tr>
                        <td><strong><?php echo esc_html($row->documento); ?></strong></td>
                        <td><?php echo esc_html($programa->nombre); ?></td>
                        <td><?php echo esc_html($tipo_label); ?></td>
                        <td>
                            <?php if ($sin_configurar) : ?>
                                <span style="color:#a00;">⚠ Programa sin bloques configurados</span>
                            <?php else : ?>
                                <?php echo (int) $indice; ?> / <?php echo (int) $total; ?>
                                <?php if ($completo && ($programa->estado ?? 'construccion') === 'completo') : ?>
                                    <span style="color:#0a7d34;"> — ✅ Completo</span>
                                <?php elseif ($completo) : ?>
                                    <span style="color:#a0730a;"> — 🚧 Esperando más cursos</span>
                                <?php endif; ?>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if ($sin_configurar) : ?>
                                <span style="color:#888;">—</span>
                            <?php elseif ($completo && ($programa->estado ?? 'construccion') === 'completo') : ?>
                                <span style="color:#888;">Nada pendiente</span>
                            <?php elseif ($completo) : ?>
                                <span style="color:#a0730a;">Programa en construcción — sin nada nuevo por ahora</span>
                            <?php else : ?>
                                <?php echo esc_html(self::nombre_curso((int) $bloques[$indice])); ?>
                                <span style="color:#888;"> (course_id <?php echo (int) $bloques[$indice]; ?>)</span>
                            <?php endif; ?>
                        </td>
                        <td><?php echo esc_html($row->updated_at); ?></td>
                        <td>
                            <?php if (empty($historial)) : ?>
                                <span style="color:#888;">—</span>
                            <?php else : ?>
                                <button type="button" class="button button-small wpintegration-ver-mas" data-target="hist-<?php echo (int) $idx; ?>">Ver más (<?php echo count($historial); ?>)</button>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php if (!empty($historial)) : ?>
                        <tr id="hist-<?php echo (int) $idx; ?>" class="wpintegration-historial-row" style="display:none;">
                            <td colspan="7" style="background:#f6f7f7;">
                                <strong>Cursos ya cursados/asignados de <?php echo esc_html($row->documento); ?> en <?php echo esc_html($programa->nombre); ?> (<?php echo esc_html($tipo_label); ?>):</strong>
                                <ol style="margin:8px 0 4px 20px;">
                                    <?php foreach ($historial as $paso) : ?>
                                        <li><?php echo esc_html(self::nombre_curso((int) $paso['course_id'])); ?> <span style="color:#888;">— <?php echo esc_html($paso['fecha']); ?></span></li>
                                    <?php endforeach; ?>
                                </ol>
                            </td>
                        </tr>
                    <?php endif; ?>
                <?php endforeach; endif; ?>
                </tbody>
            </table>

            <script>
            document.querySelectorAll('.wpintegration-ver-mas').forEach(function(btn) {
                btn.addEventListener('click', function() {
                    var row = document.getElementById(this.dataset.target);
                    if (!row) return;
                    var visible = row.style.display !== 'none';
                    row.style.display = visible ? 'none' : 'table-row';
                    this.textContent = this.textContent.replace(visible ? 'Ocultar' : 'Ver más', visible ? 'Ver más' : 'Ocultar');
                });
            });
            </script>
        </div>
        <?php
    }
}
