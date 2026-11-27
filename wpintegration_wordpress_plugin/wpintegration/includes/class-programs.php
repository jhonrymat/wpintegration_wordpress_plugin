<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Un "Programa" (ej. Tecnico Laboral en Electromecanica) define, en un solo
 * lugar, todo lo que el motor de matricula progresiva necesita saber:
 *
 * - metacurso_id:  el metacurso "padre" completo (para el plan Pago Total).
 * - semestres:     lista ORDENADA de course_id de metacursos de semestre
 *                   (para el plan Pago Semestral). El admin los crea en
 *                   Moodle; aqui solo se referencian por ID.
 * - cursos_orden:  lista ORDENADA de course_id de los cursos individuales
 *                   (para el plan Pago Mensual, uno a la vez).
 *
 * Estos datos los define el administrador UNA sola vez por programa.
 */
class Wpintegration_Programs {

    public static function table_name(): string {
        global $wpdb;
        return $wpdb->prefix . 'wpintegration_programs';
    }

    public static function create_table(): void {
        global $wpdb;
        $table = self::table_name();
        $charset = $wpdb->get_charset_collate();

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $sql = "CREATE TABLE {$table} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            nombre VARCHAR(255) NOT NULL,
            metacurso_id BIGINT UNSIGNED NULL,
            semestres LONGTEXT NULL,
            cursos_orden LONGTEXT NULL,
            estado VARCHAR(20) NOT NULL DEFAULT 'construccion',
            created_at DATETIME NOT NULL,
            PRIMARY KEY (id)
        ) {$charset};";

        dbDelta($sql);
    }

    public static function init(): void {
        add_action('admin_menu', [__CLASS__, 'add_menu']);
        add_action('admin_post_wpintegration_save_program', [__CLASS__, 'handle_save']);
        add_action('admin_post_wpintegration_delete_program', [__CLASS__, 'handle_delete']);
        add_action('admin_post_wpintegration_sync_children', [__CLASS__, 'handle_sync_children']);
    }

    public static function add_menu(): void {
        add_submenu_page(
            'wpintegration',
            'Programas Moodle',
            'Programas Moodle',
            'manage_woocommerce',
            'wpintegration-programs',
            [__CLASS__, 'render_page']
        );
    }

    public static function get_all(): array {
        global $wpdb;
        $rows = $wpdb->get_results("SELECT * FROM " . self::table_name() . " ORDER BY nombre ASC");
        foreach ($rows as $row) {
            $row->semestres = self::decode_ids($row->semestres);
            $row->cursos_orden = self::decode_ids($row->cursos_orden);
        }
        return $rows;
    }

    public static function get(int $id) {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM " . self::table_name() . " WHERE id = %d", $id));
        if ($row) {
            $row->semestres = self::decode_ids($row->semestres);
            $row->cursos_orden = self::decode_ids($row->cursos_orden);
        }
        return $row;
    }

    private static function decode_ids(?string $json): array {
        $ids = json_decode((string) $json, true);
        return is_array($ids) ? array_map('intval', $ids) : [];
    }

    /**
     * Convierte "242, 243,244" (texto pegado por el admin) en [242,243,244].
     */
    private static function parse_id_list(string $text): array {
        $parts = preg_split('/[\s,]+/', trim($text));
        $ids = array_filter(array_map('intval', $parts));
        return array_values($ids);
    }

    public static function handle_save(): void {
        if (!current_user_can('manage_woocommerce')) {
            wp_die('No autorizado.');
        }
        check_admin_referer('wpintegration_save_program');

        global $wpdb;
        $id = (int) ($_POST['id'] ?? 0);

        $data = [
            'nombre'       => sanitize_text_field($_POST['nombre'] ?? ''),
            'metacurso_id' => (int) ($_POST['metacurso_id'] ?? 0),
            'semestres'    => wp_json_encode(self::parse_id_list($_POST['semestres'] ?? '')),
            'cursos_orden' => wp_json_encode(self::parse_id_list($_POST['cursos_orden'] ?? '')),
            'estado'       => in_array($_POST['estado'] ?? '', ['construccion', 'completo'], true) ? $_POST['estado'] : 'construccion',
        ];

        if ($id) {
            $wpdb->update(self::table_name(), $data, ['id' => $id]);
        } else {
            $data['created_at'] = current_time('mysql');
            $wpdb->insert(self::table_name(), $data);
        }

        Wpintegration_Logger::log('info', 'programs', 'Programa guardado: ' . $data['nombre']);
        wp_safe_redirect(admin_url('admin.php?page=wpintegration-programs&saved=1'));
        exit;
    }

    public static function handle_delete(): void {
        if (!current_user_can('manage_woocommerce')) {
            wp_die('No autorizado.');
        }
        check_admin_referer('wpintegration_delete_program');
        global $wpdb;
        $id = (int) ($_POST['id'] ?? 0);
        $wpdb->delete(self::table_name(), ['id' => $id]);
        wp_safe_redirect(admin_url('admin.php?page=wpintegration-programs&deleted=1'));
        exit;
    }

    /**
     * Consulta a Moodle los hijos del metacurso completo y de cada
     * metacurso de semestre, y agrega al final de "cursos_orden" los que
     * todavia no estuvieran ahi. NO GUARDA en la base de datos - solo
     * arma una vista previa (via transient) para que el admin revise el
     * orden antes de decidir guardar de verdad con "Actualizar programa".
     */
    public static function handle_sync_children(): void {
        if (!current_user_can('manage_woocommerce')) {
            wp_die('No autorizado.');
        }
        check_admin_referer('wpintegration_sync_children', '_wpnonce_sync');

        $id = (int) ($_POST['id'] ?? 0);
        $metacurso_id = (int) ($_POST['metacurso_id'] ?? 0);
        $semestres_texto = (string) ($_POST['semestres'] ?? '');
        $cursos_actuales = self::parse_id_list($_POST['cursos_orden'] ?? '');
        $ya_presentes = array_flip($cursos_actuales);

        $resumen = [];

        if ($metacurso_id) {
            $resultado = Wpintegration_Moodle_Client::get_metacourse_children($metacurso_id);
            if ($resultado['ok']) {
                $hijos = $resultado['data']['hijos'] ?? [];
                $nuevos = 0;
                foreach ($hijos as $hijo) {
                    $cid = (int) $hijo['course_id'];
                    if (!isset($ya_presentes[$cid])) {
                        $cursos_actuales[] = $cid;
                        $ya_presentes[$cid] = true;
                        $nuevos++;
                    }
                }
                $resumen[] = 'Metacurso completo (ID ' . $metacurso_id . '): ' . count($hijos) . ' hijo(s) encontrados en Moodle, ' . $nuevos . ' nuevo(s) agregado(s) al final de la lista.';
            } else {
                $resumen[] = '⚠ No se pudo consultar el metacurso completo (ID ' . $metacurso_id . '): ' . $resultado['error'];
            }
        }

        $semestre_ids = self::parse_id_list($semestres_texto);
        foreach ($semestre_ids as $i => $sem_id) {
            $resultado = Wpintegration_Moodle_Client::get_metacourse_children($sem_id);
            $numero = $i + 1;
            if ($resultado['ok']) {
                $hijos = $resultado['data']['hijos'] ?? [];
                $nuevos = 0;
                foreach ($hijos as $hijo) {
                    $cid = (int) $hijo['course_id'];
                    if (!isset($ya_presentes[$cid])) {
                        $cursos_actuales[] = $cid;
                        $ya_presentes[$cid] = true;
                        $nuevos++;
                    }
                }
                $resumen[] = "Semestre $numero (ID $sem_id): " . count($hijos) . ' hijo(s) encontrados en Moodle, ' . $nuevos . ' nuevo(s) agregado(s) al final de la lista.';
            } else {
                $resumen[] = "⚠ No se pudo consultar el semestre $numero (ID $sem_id): " . $resultado['error'];
            }
        }

        if (empty($semestre_ids) && !$metacurso_id) {
            $resumen[] = 'No hay ni metacurso completo ni semestres para consultar todavía — escribe al menos un ID antes de sincronizar.';
        }

        $draft = [
            'nombre'       => sanitize_text_field($_POST['nombre'] ?? ''),
            'estado'       => in_array($_POST['estado'] ?? '', ['construccion', 'completo'], true) ? $_POST['estado'] : 'construccion',
            'metacurso_id' => $metacurso_id,
            'semestres'    => $semestres_texto,
            'cursos_orden' => implode(', ', $cursos_actuales),
            'resumen'      => $resumen,
        ];

        $token = wp_generate_password(16, false, false);
        set_transient('wpintegration_draft_' . $token, $draft, 5 * MINUTE_IN_SECONDS);

        wp_safe_redirect(admin_url('admin.php?page=wpintegration-programs&edit=' . $id . '&draft=' . $token));
        exit;
    }

    public static function render_page(): void {
        if (!current_user_can('manage_woocommerce')) {
            return;
        }
        $programs = self::get_all();
        $courses = Wpintegration_Course_Catalog::get_all(); // Para mostrar de referencia nombre <-> ID.
        $edit_id = (int) ($_GET['edit'] ?? 0);
        $editing = $edit_id ? self::get($edit_id) : null;

        // Si venimos de un "Sincronizar cursos hijo", hay un borrador
        // temporal con los valores actualizados (todavia sin guardar).
        $draft = null;
        $draft_token = sanitize_text_field($_GET['draft'] ?? '');
        if ($draft_token) {
            $draft = get_transient('wpintegration_draft_' . $draft_token);
            delete_transient('wpintegration_draft_' . $draft_token);
        }

        $v_nombre       = $draft['nombre']       ?? ($editing->nombre ?? '');
        $v_estado       = $draft['estado']       ?? ($editing->estado ?? 'construccion');
        $v_metacurso    = $draft['metacurso_id'] ?? ($editing->metacurso_id ?? '');
        $v_semestres    = $draft['semestres']    ?? ($editing ? implode(', ', $editing->semestres) : '');
        $v_cursos_orden = $draft['cursos_orden'] ?? ($editing ? implode(', ', $editing->cursos_orden) : '');
        ?>
        <div class="wrap">
            <h1>Programas Moodle</h1>
            <p class="description">Un "Programa" agrupa el metacurso completo, los bloques por semestre y el orden de cursos para el plan mensual — todo en un solo lugar, para que el motor de matrícula sepa qué asignar en cada compra o renovación.</p>

            <?php if (isset($_GET['saved'])) : ?>
                <div class="notice notice-success"><p>Programa guardado.</p></div>
            <?php endif; ?>

            <?php if ($draft) : ?>
                <div class="notice notice-info">
                    <p><strong>Resultado de la sincronización</strong> (todavía no se ha guardado — revisa el orden de los cursos abajo y haz clic en "Guardar" cuando esté listo):</p>
                    <ul style="list-style:disc; margin-left:20px;">
                        <?php foreach ($draft['resumen'] as $linea) : ?>
                            <li><?php echo esc_html($linea); ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>

            <h2><?php echo $editing ? 'Editar programa' : 'Nuevo programa'; ?></h2>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <?php wp_nonce_field('wpintegration_save_program'); ?>
                <?php wp_nonce_field('wpintegration_sync_children', '_wpnonce_sync', false); ?>
                <input type="hidden" name="id" value="<?php echo $editing ? (int) $editing->id : 0; ?>" />
                <table class="form-table">
                    <tr>
                        <th><label for="nombre">Nombre del programa</label></th>
                        <td><input type="text" name="nombre" id="nombre" class="regular-text" required
                                   value="<?php echo esc_attr($v_nombre); ?>"
                                   placeholder="Ej: Técnico Laboral en Electromecánica" /></td>
                    </tr>
                    <tr>
                        <th><label for="estado">Estado del programa</label></th>
                        <td>
                            <select name="estado" id="estado">
                                <option value="construccion" <?php selected($v_estado, 'construccion'); ?>>En construcción (aún faltan cursos por crear)</option>
                                <option value="completo" <?php selected($v_estado, 'completo'); ?>>Completo (ya están todos los cursos definidos)</option>
                            </select>
                            <p class="description">
                                Mientras esté <strong>en construcción</strong>, si un estudiante llega al final de lo que hay cargado,
                                el sistema espera en vez de avisar "programa completado" — evita falsos avisos mientras siguen creando cursos.
                                Agrega los IDs nuevos aquí abajo cuando los tengan listos en Moodle; no hace falta tocar nada más.
                            </p>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="metacurso_id">ID del metacurso completo (Pago Total)</label></th>
                        <td>
                            <input type="number" name="metacurso_id" id="metacurso_id" class="regular-text"
                                   value="<?php echo esc_attr($v_metacurso); ?>" placeholder="Ej: 241" />
                            <p id="preview_metacurso_id" class="description"></p>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="semestres">IDs de metacursos por semestre, en orden (Pago Semestral)</label></th>
                        <td>
                            <input type="text" name="semestres" id="semestres" class="large-text"
                                   value="<?php echo esc_attr($v_semestres); ?>"
                                   placeholder="Ej: 250, 251, 252" />
                            <p class="description">Sepáralos por coma, en el orden en que se deben cursar (primer semestre primero).</p>
                            <p id="preview_semestres" class="description"></p>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="cursos_orden">IDs de cursos individuales, en orden (Pago Mensual)</label></th>
                        <td>
                            <input type="text" name="cursos_orden" id="cursos_orden" class="large-text"
                                   value="<?php echo esc_attr($v_cursos_orden); ?>"
                                   placeholder="Ej: 137, 122, 120, 243, ..." />
                            <p class="description">Los 15 cursos del programa, en el orden en que se deben tomar (mes 1, mes 2, mes 3...).</p>
                            <p id="preview_cursos_orden" class="description"></p>
                        </td>
                    </tr>
                </table>
                <button type="submit" name="action" value="wpintegration_save_program" class="button button-primary">
                    <?php echo $editing ? 'Actualizar programa' : 'Crear programa'; ?>
                </button>
                <button type="submit" name="action" value="wpintegration_sync_children" formnovalidate class="button">
                    🔄 Sincronizar cursos hijo desde Moodle
                </button>
                <p class="description" style="margin-top:6px;">
                    Consulta en Moodle los cursos hijo vinculados al metacurso completo y a cada semestre (los que ya hayas escrito arriba),
                    y agrega al final de "Cursos individuales" los que todavía no estén en la lista. No borra ni reordena lo que ya tienes.
                </p>
                <?php if ($editing) : ?>
                    <a href="<?php echo esc_url(admin_url('admin.php?page=wpintegration-programs')); ?>" class="button">Cancelar edición</a>
                <?php endif; ?>
            </form>

            <script>
            (function() {
                var CURSOS = <?php echo wp_json_encode(array_reduce($courses, function($carry, $c) {
                    $carry[(int) $c->course_id] = $c->fullname;
                    return $carry;
                }, [])); ?>;

                function nombreDe(id) {
                    id = parseInt(id, 10);
                    if (!id) return null;
                    return CURSOS.hasOwnProperty(id) ? CURSOS[id] : false; // false = id no encontrado
                }

                function renderUno(valor, previewEl) {
                    if (!valor) { previewEl.textContent = ''; return; }
                    var nombre = nombreDe(valor);
                    if (nombre === null) { previewEl.textContent = ''; return; }
                    if (nombre === false) {
                        previewEl.innerHTML = '⚠ ID ' + valor + ' no encontrado en el catálogo sincronizado.';
                        previewEl.style.color = '#a00';
                    } else {
                        previewEl.innerHTML = '✓ ' + valor + ' → <strong>' + nombre + '</strong>';
                        previewEl.style.color = '#0a7d34';
                    }
                }

                function renderLista(valor, previewEl) {
                    var ids = valor.split(/[\s,]+/).filter(Boolean);
                    if (!ids.length) { previewEl.innerHTML = ''; return; }
                    var lineas = ids.map(function(id, i) {
                        var nombre = nombreDe(id);
                        if (nombre === null) return null;
                        if (nombre === false) {
                            return '<span style="color:#a00;">#' + (i + 1) + ': ID ' + id + ' ⚠ no encontrado</span>';
                        }
                        return '<span style="color:#0a7d34;">#' + (i + 1) + ': ' + id + ' → <strong>' + nombre + '</strong></span>';
                    }).filter(function(x) { return x !== null; });
                    previewEl.innerHTML = lineas.join('<br>');
                }

                var metacursoInput = document.getElementById('metacurso_id');
                var metacursoPreview = document.getElementById('preview_metacurso_id');
                metacursoInput.addEventListener('input', function() { renderUno(this.value, metacursoPreview); });
                renderUno(metacursoInput.value, metacursoPreview);

                var semestresInput = document.getElementById('semestres');
                var semestresPreview = document.getElementById('preview_semestres');
                semestresInput.addEventListener('input', function() { renderLista(this.value, semestresPreview); });
                renderLista(semestresInput.value, semestresPreview);

                var cursosInput = document.getElementById('cursos_orden');
                var cursosPreview = document.getElementById('preview_cursos_orden');
                cursosInput.addEventListener('input', function() { renderLista(this.value, cursosPreview); });
                renderLista(cursosInput.value, cursosPreview);
            })();
            </script>

            <hr />

            <h2>Cursos disponibles (referencia rápida de nombre → ID)</h2>
            <p class="description">Usa esta lista para saber qué ID corresponde a cada curso al armar el orden de arriba.</p>
            <table class="widefat striped" style="max-width:700px;">
                <thead><tr><th>Nombre</th><th>ID Moodle</th></tr></thead>
                <tbody>
                <?php if (empty($courses)) : ?>
                    <tr><td colspan="2">Aún no hay cursos sincronizados.</td></tr>
                <?php else : foreach ($courses as $c) : ?>
                    <tr><td><?php echo esc_html($c->fullname); ?></td><td><?php echo (int) $c->course_id; ?></td></tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>

            <hr />

            <h2>Programas existentes</h2>
            <table class="widefat striped">
                <thead><tr><th>Nombre</th><th>Estado</th><th>Metacurso</th><th>Semestres</th><th>Cursos (orden)</th><th>Acciones</th></tr></thead>
                <tbody>
                <?php if (empty($programs)) : ?>
                    <tr><td colspan="6">Aún no hay programas creados.</td></tr>
                <?php else : foreach ($programs as $p) : ?>
                    <tr>
                        <td><?php echo esc_html($p->nombre); ?></td>
                        <td>
                            <?php if (($p->estado ?? 'construccion') === 'completo') : ?>
                                <span style="color:#0a7d34;">✅ Completo</span>
                            <?php else : ?>
                                <span style="color:#a0730a;">🚧 En construcción (<?php echo count($p->cursos_orden); ?> curso<?php echo count($p->cursos_orden) === 1 ? '' : 's'; ?> cargado<?php echo count($p->cursos_orden) === 1 ? '' : 's'; ?>)</span>
                            <?php endif; ?>
                        </td>
                        <td><?php echo (int) $p->metacurso_id; ?></td>
                        <td><?php echo esc_html(implode(', ', $p->semestres)); ?></td>
                        <td><?php echo esc_html(implode(', ', $p->cursos_orden)); ?></td>
                        <td>
                            <a href="<?php echo esc_url(admin_url('admin.php?page=wpintegration-programs&edit=' . (int) $p->id)); ?>">Editar</a>
                            &nbsp;|&nbsp;
                            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:inline;" onsubmit="return confirm('¿Eliminar este programa?');">
                                <?php wp_nonce_field('wpintegration_delete_program'); ?>
                                <input type="hidden" name="action" value="wpintegration_delete_program" />
                                <input type="hidden" name="id" value="<?php echo (int) $p->id; ?>" />
                                <button type="submit" class="button-link" style="color:#a00;">Eliminar</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
        <?php
    }
}
