# Feature Specification: Bandeja de notificaciones en la web

**Feature Branch**: `main` (sin rama propia)

**Created**: 2026-11-25

**Status**: Draft

**Input**: User description: "Spec 022 — Bandeja de notificaciones en la web (núcleo de eventos + registro por usuario + campana y página), primera de tres specs del módulo de Notificaciones, con las decisiones del usuario del 2026-11-25."

## Contexto

Hoy EcoLink avisa por **correo** cuando pasa algo que requiere atención: una solicitud enviada, una evaluación asignada, una conciliación que espera respuesta, un certificado disponible, etc. El Inicio (spec 017) muestra además tarjetas con **pendientes calculados**. No existe un lugar dentro de la aplicación donde cada usuario vea **lo que pasó** y le toca atender.

Esta spec agrega una **bandeja de notificaciones** en la web: una campana en el encabezado con el número de no leídas, un panel con las últimas y una página con todas. Cada evento de negocio que hoy genera correo también deja una notificación en la bandeja de cada usuario que tiene permiso para verla.

Es la primera de tres specs del módulo de Notificaciones:
- **022 (esta)**: registro de notificaciones por usuario y bandeja.
- **023**: plantillas y eventos administrables (CU-055, CU-056), migrando los correos actuales.
- **024**: preferencias de cada usuario (CU-057) e historial del administrador con evidencia de entrega (CU-058).

El canon (RN-NOT-004/029) deja el canal "notificación interna" fuera del MVP. Esta spec lo agrega como extensión declarada (ver Trazabilidad).

## Clarifications

### Session 2026-11-25

1. Q: ¿Qué abarca el módulo y cómo se divide? → A: **Módulo completo, en 3 specs seguidas**: 022 bandeja; 023 plantillas y eventos; 024 preferencias e historial.
2. Q: ¿Qué eventos generan notificación en la bandeja? → A: **Todos los de negocio**: los que hoy generan correo y los avisos ya preparados de distribución de pesos y certificados. Quedan fuera los de cuenta y seguridad (invitaciones, códigos y confirmaciones de contraseña).
3. Q: ¿Quién la recibe y cómo se respeta el permiso? → A: **Por usuario**: al ocurrir el evento se crea una notificación para cada usuario activo que debe recibirla; al mostrarla se **vuelve a revisar** que siga teniendo el permiso. Cada usuario lleva su propio leído.
4. Q: ¿Se mantiene el correo? → A: **Sí, correo y bandeja.**
5. Q: ¿Qué podrá apagar cada usuario? → A: Solo el **correo**, por tipo de aviso, salvo los críticos. Se construye en la spec 024; en esta, la bandeja siempre recibe.
6. Q: ¿Qué estados tiene una notificación para el usuario? → A: **No leída, leída y archivada**, con "marcar todas como leídas". No se resuelven solas.
7. Q: ¿Cómo se entera la web de una nueva? → A: **Consulta cada 60 segundos** con la pestaña visible, y al volver a ella. Sin servicios de tiempo real.
8. Q: ¿Cómo se ve? → A: **Campana con contador** ("9+" si hay más de 9), **panel** con las últimas y **"Ver todas"** a una página con filtros y paginación. Cada notificación enlaza al elemento.
9. Q: ¿Cuánto se conservan? → A: Las **leídas y archivadas se borran a los 30 días**; las no leídas se quedan.
10. Q: ¿La organización matriz recibe los avisos de sus hijas? → A: **No.**
11. Q: ¿Se agrupan las parecidas? → A: **No.**
12. Q: ¿Cómo conviven con el Inicio? → A: **Separados**: el Inicio muestra pendientes calculados; la bandeja, lo que pasó.
13. Q: ¿El staff de EcoLink tiene bandeja? → A: **Sí, solo con lo que le llega a él**; no ve las notificaciones de otras organizaciones.
14. Q: ¿Cómo llegan a la bandeja los avisos que hoy se envían a direcciones de correo (programación de recepción en planta, manifiesto de cargue firmado)? → A: **A los usuarios activos con esa dirección**; las direcciones externas solo reciben el correo.
15. Q: ¿La página de notificaciones va en el menú lateral? → A: **No, solo se abre desde la campana.**
16. Q: ¿El texto puede nombrar el residuo? → A: **Sí, el nombre del residuo y del tratamiento** además de códigos y organizaciones; siguen prohibidos nombres de personas, notas, motivos, sedes y placas (usuario, 2026-11-26).
17. Q: ¿Un tipo de aviso por variante? → A: **Sí**, uno por variante (p. ej. solicitud aprobada y rechazada por separado; 36 tipos).
18. Q: ¿Nombres de los módulos? → A: Solicitudes de servicio, Logística, Residuos, Vínculos, Conciliación, Distribución de pesos, Certificados y Recepción.
19. Q: (Revisión de seguridad H1) ¿A quién llegan los avisos enviados a direcciones de correo? → A: Si el destinatario ya es usuario, a su cuenta; si solo hay dirección, **solo a usuarios de las organizaciones que participan en el servicio** (generador, transportador, Subgestor, planta). Afina la Clarification 14 (usuario, 2026-11-26).
20. Q: (H4) ¿Se borran las no leídas? → A: **Sí, a los 180 días**; y las de usuarios desactivados o borrados, en la depuración diaria. Afina la Clarification 9.

## User Scenarios & Testing *(mandatory)*

### User Story 1 - Ver y atender mis notificaciones (Priority: P1)

Un usuario entra a la plataforma y ve en la campana del encabezado cuántas notificaciones no leídas tiene. Al abrir la campana ve las últimas, cada una con el tipo de aviso, un texto breve, el módulo y hace cuánto llegó. Al hacer clic en una, se marca como leída y lo lleva a la pantalla del elemento (la solicitud, la conciliación, el certificado…).

**Why this priority**: es el valor central: no perder avisos y llegar al elemento en un clic.

**Independent Test**: con una notificación generada para el usuario, la campana muestra "1"; al abrirla aparece la notificación; al hacer clic, la campana pasa a "0" y se abre la pantalla del elemento.

**Acceptance Scenarios**:

1. **Given** un usuario con 3 notificaciones no leídas, **When** carga cualquier pantalla, **Then** la campana muestra "3"; con más de 9, muestra "9+".
2. **Given** la campana abierta, **When** el usuario la mira, **Then** ve hasta las 10 más recientes (no archivadas), las no leídas destacadas, cada una con tipo, texto breve, módulo y tiempo transcurrido, y un enlace "Ver todas".
3. **Given** una notificación no leída, **When** el usuario hace clic en ella, **Then** queda leída y se abre la pantalla del elemento.
4. **Given** varias no leídas, **When** el usuario elige "Marcar todas como leídas", **Then** todas sus notificaciones pasan a leídas y el contador queda en 0.
5. **Given** un usuario sin notificaciones, **When** abre la campana, **Then** ve un mensaje de que no tiene notificaciones.
6. **Given** una notificación cuyo elemento el usuario ya no puede ver, **When** hace clic, **Then** se le indica que el elemento ya no está disponible para él, sin mostrar datos del elemento.

---

### User Story 2 - Recibir en la bandeja los avisos de negocio (Priority: P1)

Cada vez que ocurre un evento de negocio que hoy envía correo (o uno de los avisos ya preparados de distribución de pesos y certificados), los usuarios que deben enterarse reciben además una notificación en su bandeja. Reciben exactamente los mismos usuarios que hoy reciben el correo, y solo si tienen el permiso correspondiente.

**Why this priority**: sin esto la bandeja estaría vacía.

**Independent Test**: enviar una solicitud de servicio: los usuarios del gestor con el permiso de evaluar solicitudes reciben el correo de siempre y una notificación en la bandeja; un usuario de esa organización sin ese permiso no recibe nada; un usuario de otra organización tampoco.

**Acceptance Scenarios**:

1. **Given** un evento de negocio de la lista (ver FR-005), **When** ocurre, **Then** cada destinatario recibe una notificación en su bandeja además del correo de siempre.
2. **Given** un aviso dirigido a una organización y un permiso, **When** ocurre, **Then** lo reciben los usuarios activos de esa organización que tienen ese permiso; no lo reciben los de otras organizaciones ni los que no tienen el permiso.
3. **Given** un aviso dirigido a un usuario concreto (por ejemplo, el conductor asignado o quien hizo una propuesta de conciliación), **When** ocurre, **Then** lo recibe ese usuario.
4. **Given** un aviso que hoy se dirige por rol (por ejemplo, Logística y Operaciones de la planta), **When** ocurre, **Then** lo reciben los mismos usuarios que hoy reciben el correo.
5. **Given** un aviso dirigido a una organización sin ningún usuario con el permiso, **When** ocurre, **Then** no se crea notificación (el correo sigue su comportamiento actual).
6. **Given** el mismo evento procesado dos veces, **When** se genera, **Then** cada usuario tiene una sola notificación de ese evento.
7. **Given** un evento de cuenta o seguridad (invitación, código o confirmación de contraseña), **When** ocurre, **Then** no genera notificación en la bandeja.
8. **Given** una organización con hijas, **When** ocurre un evento de una hija, **Then** la matriz no lo recibe en su bandeja.
9. **Given** un fallo al crear las notificaciones, **When** ocurre, **Then** el correo y la acción de negocio que lo disparó no se ven afectados.

---

### User Story 3 - Ver todas, filtrar y archivar (Priority: P2)

El usuario entra a la página de notificaciones, filtra por no leídas, archivadas, módulo o fechas, y archiva las que ya no necesita para limpiar su bandeja. Puede marcarlas como leídas o no leídas.

**Why this priority**: con muchos avisos, el panel no basta. Va después de recibir y ver.

**Independent Test**: con 25 notificaciones, la página muestra la primera página y permite pasar a la siguiente; filtrar por "No leídas" deja solo esas; archivar una la saca de la vista principal y aparece en "Archivadas".

**Acceptance Scenarios**:

1. **Given** la página de notificaciones, **When** el usuario la abre, **Then** ve sus notificaciones no archivadas de la más reciente a la más antigua, paginadas.
2. **Given** los filtros, **When** elige "No leídas", "Archivadas", un módulo o un rango de fechas, **Then** la lista se restringe a eso.
3. **Given** una notificación, **When** la archiva, **Then** queda leída y archivada, sale de la vista principal y del panel de la campana, y aparece en "Archivadas"; puede desarchivarla.
4. **Given** una notificación leída, **When** la marca como no leída, **Then** vuelve a contar en la campana.
5. **Given** una notificación leída o archivada hace más de 30 días, **When** pasa la depuración, **Then** se borra; una no leída nunca se borra por antigüedad.

---

### User Story 4 - Aviso de nuevas sin recargar (Priority: P2)

Mientras el usuario trabaja, la campana se actualiza sola: si llega una notificación nueva, el contador sube sin recargar la página.

**Why this priority**: mejora la oportunidad del aviso; la bandeja funciona sin esto al recargar.

**Independent Test**: con la pestaña visible, generar una notificación para el usuario: en menos de 60 segundos el contador sube sin recargar. Con la pestaña oculta no se consulta; al volver, se actualiza de inmediato.

**Acceptance Scenarios**:

1. **Given** la pestaña visible, **When** llega una notificación nueva, **Then** el contador se actualiza en 60 segundos o menos.
2. **Given** la pestaña oculta, **When** pasa el tiempo, **Then** la web no consulta; **When** el usuario vuelve a la pestaña, **Then** consulta enseguida.
3. **Given** que la sesión expiró, **When** la web consulta, **Then** deja de consultar y sigue el flujo normal de sesión expirada.

---

### Edge Cases

- **Permiso retirado después del evento**: la notificación deja de mostrarse y de contar mientras el usuario no tenga el permiso; si se lo devuelven, vuelve a aparecer (si no se borró por antigüedad).
- **Usuario desactivado o de otra organización después**: sus notificaciones no se muestran a nadie más; cada notificación es de un solo usuario.
- **Elemento borrado o ya no visible**: el enlace indica "ya no disponible" sin datos del elemento.
- **Muchos destinatarios** (organización grande): se crean todas las notificaciones sin demorar la acción del usuario que generó el evento.
- **Evento con datos que pueden ser sensibles** (nombres de personas, notas): el texto de la notificación usa solo identificadores, tipos y organizaciones, nunca notas, motivos ni datos personales (RN-NOT-047).
- **Staff de EcoLink**: solo ve lo que le llega a él; no ve bandejas ajenas.
- **Varias pestañas abiertas**: cada una consulta por su cuenta cuando está visible; el estado de lectura es el mismo en todas.

## Requirements *(mandatory)*

### Functional Requirements

**Registro de notificaciones**

- **FR-001**: Cada notificación pertenece a **un solo usuario** y a la organización en la que la recibió, y guarda: tipo de aviso, módulo, texto breve, referencia al elemento (para el enlace), fecha de creación, y estado de lectura y archivo.
- **FR-002**: El texto de una notificación no debe contener datos personales, notas ni motivos escritos por usuarios; solo tipo de aviso, códigos o números del elemento, nombres de organizaciones y nombres de residuos y tratamientos (Clarification 16; RN-NOT-047, RTX-006).
- **FR-003**: Debe haber **a lo sumo una notificación por evento y usuario**, aunque el evento se procese más de una vez.
- **FR-004**: Crear las notificaciones no debe bloquear ni revertir la acción de negocio ni el correo que la acompaña.

**Eventos que generan notificación**

- **FR-005**: Generan notificación en la bandeja, para los mismos destinatarios que hoy reciben el correo:
  - distribución de pesos por distribuir (spec 020);
  - certificado disponible, certificado por habilitar, corrección de certificado pedida y respondida (spec 021);
  - solicitud de servicio enviada, aprobada por el intermediario y decidida;
  - recolección retirada por el generador; programación de recolección; cambio de tripulación;
  - cambio de recursos de una solicitud de descargue; residuos adicionales en una parada;
  - evaluación de residuo solicitada, asignada y rechazada; aprobación técnica del intermediario pendiente; residuo rechazado;
  - vínculo generador–gestor y generador–subgestor creado;
  - conciliación esperando respuesta y conciliación acordada;
  - programación de recepción en planta; manifiesto de cargue firmado.
- **FR-006**: No generan notificación: invitaciones, revocación de invitación, códigos y confirmaciones de recuperación de contraseña.
- **FR-007**: Destinatarios:
  - aviso por organización y permiso: los usuarios **activos** de esa organización con ese permiso (RN-NOT-037, RN-179);
  - aviso a un usuario concreto: ese usuario, si está activo;
  - aviso por rol: los mismos usuarios que hoy reciben el correo;
  - aviso enviado a direcciones de correo: el usuario del destinatario si ya es usuario; si solo hay dirección, los usuarios activos con esa dirección **de las organizaciones que participan en el servicio** (Clarifications 14 y 19);
  - nunca usuarios de otras organizaciones ni la organización matriz por sus hijas;
  - sin usuarios elegibles, no se crea notificación (no hay equivalente al correo de respaldo de la organización).

**Bandeja**

- **FR-008**: Al consultar su bandeja, el usuario solo ve sus notificaciones **cuyo permiso sigue teniendo** y de la organización en la que está; las demás no se muestran ni cuentan.
- **FR-009**: La campana muestra el número de no leídas visibles ("9+" a partir de 10) y un panel con hasta las 10 más recientes no archivadas, con "Marcar todas como leídas" y "Ver todas".
- **FR-010**: La página de notificaciones lista las del usuario, de la más reciente a la más antigua, paginadas, con filtros: no leídas, archivadas, módulo y rango de fechas.
- **FR-011**: El usuario puede marcar una notificación como leída o no leída, archivarla (queda también leída) o desarchivarla, y marcar todas como leídas. Solo puede actuar sobre las suyas.
- **FR-012**: Al abrir una notificación se marca como leída y se navega a la pantalla del elemento; si el usuario ya no puede ver el elemento, se le indica que ya no está disponible.
- **FR-013**: Cualquier usuario autenticado y activo tiene bandeja propia, incluido el staff de EcoLink (solo con lo que le llega a él). No hace falta un permiso adicional para ver la bandeja propia.

**Actualización y retención**

- **FR-014**: La web consulta el número de no leídas cada **60 segundos** solo mientras la pestaña está visible, y de inmediato al volver a ella; deja de consultar si la sesión expiró.
- **FR-015**: Las notificaciones **leídas o archivadas** se borran a los **30 días** de haberse leído o archivado; las **no leídas, a los 180 días**; las de usuarios desactivados o borrados, en la depuración diaria (Clarification 20).

**Aislamiento y seguridad**

- **FR-016**: Un usuario nunca puede ver, contar ni modificar notificaciones de otro usuario; un intento sobre una ajena responde igual que una inexistente (RN-182, RN-NOT-041).
- **FR-017**: Las consultas de la bandeja tienen un límite de frecuencia acorde con la consulta periódica, sin afectar el resto de la aplicación.

### Key Entities *(include if feature involves data)*

- **Notificación**: destinatario (usuario y organización), tipo de aviso, módulo, permiso que la habilita (si aplica), texto breve, referencia al elemento (tipo e identificador, más la ruta de la pantalla), clave del evento de origen (para no duplicar), fechas de creación, lectura y archivo.
- **Tipo de aviso**: catálogo de los avisos de FR-005 con su módulo, su texto base y su criticidad, que en la spec 023 pasará a ser administrable.

## Trazabilidad con el canon

| Canon | Qué dice | Qué hace esta spec |
|---|---|---|
| RN-NOT-004/029, CU-055.5 ("Notificación Interna (próximamente)") | En el MVP solo el correo | **Extensión declarada** (decisión del usuario): se agrega la bandeja como canal interno |
| Esquema `notifications` (registro de envíos con plantilla obligatoria y estados de entrega QUEUED/SENT/OPENED/FAILED/ERROR) | Historial de correos | La bandeja necesita leído/archivado por usuario, sin plantilla todavía; el registro de envíos y su evidencia son de la spec 024. El plan decide cómo convivir con ese diseño |
| CU-058 (`GET /api/v1/notifications` = historial del administrador) | Ruta del historial | La bandeja usa una ruta propia del usuario para no chocar |
| RN-NOT-036 (destinatarios por rol) frente a RN-NOT-037 (solo con permiso) | Rol o permiso | Por permiso; los avisos que hoy van por rol conservan sus destinatarios (FR-007) |
| RN-176, RN-179, RN-182, RN-188 | Notificar cambios relevantes; según permisos; aislamiento; matriz en solo lectura | FR-005, FR-007/008, FR-016; la matriz no recibe avisos de sus hijas (Clarification 10) |
| Notion "Catálogos y Estados", entidad Notificación (estados de entrega) | Sin leído/archivado | Leído/no leído/archivado son estados del usuario en la bandeja, no estados del envío |

## Success Criteria *(mandatory)*

### Measurable Outcomes

- **SC-001**: El 100 % de los eventos de FR-005 que generan correo dejan también una notificación a cada destinatario elegible.
- **SC-002**: Ningún usuario ve ni cuenta notificaciones de otro usuario u organización, ni avisos cuyo permiso ya no tiene (0 casos en pruebas).
- **SC-003**: Una notificación nueva aparece en la campana en 60 segundos o menos con la pestaña visible.
- **SC-004**: Desde la campana, el usuario llega a la pantalla del elemento en un solo clic.
- **SC-005**: Ninguna acción de negocio se demora ni falla por crear notificaciones, aun con decenas de destinatarios.
- **SC-006**: Ningún texto de notificación contiene datos personales, notas ni motivos.

## Assumptions

- **Texto de cada aviso**: lo define el catálogo de tipos de aviso de esta spec, en español, con el código o número del elemento y la organización relacionada; en la spec 023 se vuelve editable.
- **Criticidad**: cada tipo de aviso queda marcado como crítico o no, para que la spec 024 sepa qué correos no se pueden apagar; en esta spec no cambia nada visible.
- **Depuración**: corre una vez al día.
- **Navegación**: la campana está en el encabezado de todas las pantallas autenticadas (Clarification 15).
- **Fuera de alcance**: plantillas y eventos administrables (023), preferencias y historial del administrador con evidencia de entrega (024), SMS, push móvil y tiempo real, agrupación de avisos.
