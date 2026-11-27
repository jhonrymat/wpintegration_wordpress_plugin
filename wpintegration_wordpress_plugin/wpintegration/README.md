# Integración Moodle - WordPress (plugin WooCommerce)

## Novedades en esta versión: Programas y matrícula progresiva

Ahora el plugin soporta productos **con variaciones** (ej. Pago Total /
Pago Semestral / Pago Mensual), cada una vinculada a un **Programa** y a un
**tipo de plan**, con matrícula progresiva automática.

### Paso 1 — Crea el Programa

Ve a **Ajustes → Programas Moodle** y crea uno por cada carrera/técnico:

- **Nombre**: ej. "Técnico Laboral en Electromecánica".
- **ID del metacurso completo**: el metacurso padre con los 15 cursos (ej. 241).
- **IDs de metacursos por semestre, en orden**: los metacursos de cada
  semestre que tú ya creaste en Moodle (ej. `250, 251, 252`). El plugin no
  crea nada en Moodle — solo los referencia.
- **IDs de cursos individuales, en orden**: los 15 cursos en el orden real
  en que se deben cursar (mes 1, mes 2, ...). Usa la tabla de referencia de
  esa misma pantalla para saber qué ID corresponde a cada nombre.

### Paso 2 — Vincula cada variación del producto

En WooCommerce, edita el producto → pestaña **Variaciones** → abre cada
variación (Pago Total, Pago Semestral, Pago Mensual). Vas a ver una nueva
sección **"Integración Moodle"** con dos campos:

- **Programa**: elige el programa que creaste en el paso 1.
- **Tipo de plan**: Pago Total (completo) / Pago Semestral / Pago Mensual.

Guarda los cambios de la variación.

> Los productos SIN variaciones siguen funcionando exactamente igual que
> antes (SKU = course_id directo) — esto es solo para productos variables.

### Paso 3 — Cómo se comporta cada tipo de plan

- **Completo**: matricula una sola vez en el metacurso completo. Igual que
  antes.
- **Semestral**: en cada compra o renovación, el sistema revisa cuántos
  semestres ya se le asignaron a ese documento en ese programa, y
  matricula en el siguiente metacurso de semestre de la lista. Si ya
  completó todos, no matricula de nuevo — registra un aviso en el log y
  envía un correo al administrador para revisión manual.
- **Mensual**: igual, pero avanzando de a un curso individual.

### Sobre las suscripciones (WooCommerce Subscriptions)

El plugin escucha tanto el estado **"Completado"** como **"Procesando"**
del pedido, para cubrir tanto compras manuales como renovaciones
automáticas de suscripción (los cursos virtuales normalmente auto-completan
el pedido, pero por seguridad se cubren ambos estados). No importa si el
estudiante paga manualmente cada vez o tiene una suscripción activa — la
misma lógica de progreso aplica en ambos casos.

---

## Resto de la instalación (sin cambios respecto a la versión anterior)

### 1. Instalación

1. Sube la carpeta `wpintegration/` a `wp-content/plugins/`, o el zip
   completo desde **Plugins → Añadir nuevo → Subir plugin**.
2. Actívalo. Se crean automáticamente las tablas necesarias (logs,
   catálogo de cursos, programas, progreso).

### 2. Configuración de conexión con Moodle

Ve a **Ajustes → Integración Moodle** y completa URL de Moodle, token del
servicio web, y los dos secretos compartidos (webhook y SSO) — deben
coincidir exactamente con los configurados en el plugin de Moodle.

### 3. Campo de número de documento

Se agrega automáticamente al checkout como campo obligatorio.

### 4. Sincronización de cursos

Automática vía webhook, o manual con "Sincronizar ahora" / "Sincronizar
TODO" en la misma pantalla de ajustes.

### 5. Panel "Cursos Moodle"

Ve a **Ajustes → Cursos Moodle** para ver el estado de vinculación de cada
curso con productos (para productos simples, sin variaciones), vincular
con un clic, crear un producto mínimo nuevo, y ver alertas de cursos u
SKU huérfanos.

### 6. Botón de acceso (SSO)

Shortcode `[wpintegration_ir_a_moodle curso="137" texto="Ir a mi curso"]`
en cualquier página — loguea al usuario en Moodle sin pedir contraseña.

### 7. Probar sin ePayco

Usa el método de pago "Cheque" o "Transferencia bancaria directa" en
WooCommerce, o crea el pedido manualmente y cambia su estado a
"Completado" — el plugin reacciona igual sin importar la pasarela.

## Novedad: Reconciliación diaria con Moodle (estudiantes fuera de WordPress)

Resuelve el caso de estudiantes que **no pasaron por una compra en WordPress**
— pago en ventanilla, o matrícula previa a este proyecto. Todos los días a
medianoche (y también con el botón "Reconciliar ahora" en **Progreso de
estudiantes**), el plugin le pregunta a Moodle quién está realmente
matriculado en cada curso de cada Programa, y actualiza la tabla de
Progreso — sin importar cómo llegó esa persona.

### Requisito en Moodle

Agrega esta función NATIVA (no requiere código nuevo en el plugin de
Moodle) al servicio web `Integracion_WordPress`:

- `core_enrol_get_enrolled_users`

### Cómo funciona

- Identifica a cada estudiante por su **username = número de documento**
  (la misma convención de siempre). Si encuentra usuarios matriculados con
  un username que no parece un documento, los lista en un reporte de
  **"no identificados"** en vez de perderlos silenciosamente — corrígelos
  en Moodle (Usuarios → editar → Nombre de usuario, es una operación
  segura que no afecta notas ni matrículas).
- Calcula el avance según cuántos cursos **consecutivos desde el
  principio** tiene matriculados (para plan mensual), y su equivalente en
  semestres (para plan semestral, incluso si los metacursos de semestre
  todavía no existen — es solo informativo hasta que existan).
- El índice de progreso **solo avanza, nunca retrocede automáticamente**.

### Para que el cron corra puntual (recomendado)

WP-Cron por defecto solo se dispara con visitas al sitio, lo cual puede
no ser puntual. Configura un cron real en Hostinger (hPanel → Avanzado →
Cron Jobs) que llame cada 15 minutos a:

```
wget -q -O /dev/null "https://tu-sitio.com/wp-cron.php?doing_wp_cron"
```

Esto no ejecuta la reconciliación directamente — solo asegura que
WordPress revise puntualmente si ya es hora de su evento programado
(medianoche), en vez de depender de que alguien visite el sitio justo en
ese momento.

- **Reintentos**: si falla la matrícula (ej. Moodle no responde), el pedido
  ya NO se marca como procesado — queda disponible para reintentar con el
  botón **"Reintentar matrícula Moodle"** en el desplegable de Acciones de
  cada pedido de WooCommerce.
- **Notas en el pedido**: cada intento de matrícula (éxito o fallo) deja
  una nota visible directamente en el pedido, además del log general.
- **Renovaciones de suscripción**: el número de documento ahora se copia
  explícitamente a la suscripción y a cada pedido de renovación, para que
  la matrícula progresiva funcione también en cobros automáticos.
- **Panel de Progreso**: ya no muestra "Completo" para un programa que en
  realidad está mal configurado (sin bloques definidos) — ahora avisa con
  una alerta clara.

## Límites conocidos (pendientes, a propósito por ahora)

- Si un estudiante compra un plan, se le enrola, y luego se reembolsa o
  cancela el pedido, **no se desmatricula automáticamente** de Moodle.
- Si un estudiante cambia de tipo de plan a mitad del programa (ej. de
  mensual a semestral), el progreso de cada plan se lleva por separado —
  no hay reconciliación automática entre ambos.
- No hay reintento automático programado (cron) para pedidos fallidos —
  hoy el reintento es manual con el botón, o si el pedido cambia de estado
  de nuevo por otra razón.

## Pendiente para la Fase 5

- Flujo inverso completo del SSO (Moodle → WordPress).
- Logout cruzado entre plataformas.
- Casos borde de sesión (expiración en un sitio, no en el otro).
