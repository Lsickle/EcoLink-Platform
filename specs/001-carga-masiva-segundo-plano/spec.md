# Feature Specification: Carga masiva de Generadores en segundo plano con invitación por correo

**Feature Branch**: `001-carga-masiva-segundo-plano`

**Created**: 2026-11-03

**Status**: Draft

**Input**: User description: "Carga masiva de Generadores en segundo plano (job en cola) con invitación por correo en vez de contraseña temporal. Decisiones del usuario (2026-11-03): procesamiento en segundo plano con consulta de estado; administradores de Generadores nuevos invitados por correo (PENDING_ACTIVATION, correo de la organización); invitaciones de la carga vencen a los 30 días; correo ya usado o repetido en el archivo = error de fila; archivo conservado 30 días; huella indexada del token de invitación para aceptar sin recorrer todas las pendientes; se conservan las protecciones del commit 0ddcb8a; solo quien ejecutó la carga o platform staff consultan su estado y resultado."

## Contexto

Hoy la Carga Masiva de Generadores (autoservicio de Subgestor/Gestor, confirmado por el usuario 2026-08-11; plantilla Excel desde 2026-11-02) procesa el archivo mientras el usuario espera la respuesta. Con el tope de 1000 filas fijado por el usuario (2026-11-03), una carga de 1000 Generadores nuevos tarda unos 4–5 minutos (medido en local el 2026-11-03). Eso excede los tiempos de espera habituales de un entorno de producción: si la petición se corta, el usuario ve un error y pierde las contraseñas temporales de los administradores ya creados, que hoy solo se muestran una vez en la respuesta.

Esta funcionalidad cambia dos cosas: la carga se procesa en segundo plano, y los administradores de los Generadores nuevos reciben una invitación por correo en lugar de una contraseña temporal.

## Clarifications

### Session 2026-11-19

Retomada solo para Generadores; la carga de Residuos sigue síncrona y queda como pendiente aparte (decisión del usuario).

1. Q: El proceso de la cola se corta a los 60–90 s y 1000 Generadores tardan 4–5 min; la FR-005 original pedía no reintentar. → A: Procesar por bloques con reanudación segura: el avance se guarda en la transacción de cada Generador, así que un reintento sigue donde quedó sin duplicar nada. "Fallida" solo al agotar los reintentos. Reemplaza el "no se reintenta automáticamente" de la FR-005 y del caso borde.

### Session 2026-11-20 (revisión de seguridad del diseño)

2. Q: El mensaje "El correo ya está en uso" deja averiguar qué correos existen en EcoLink (NIT no vinculable + correo candidato, sin crear nada). → A: Mensaje único para correo en uso y NIT no vinculable: "No fue posible crear o vincular esta fila. Revisa el NIT y el correo de la organización." (FR-013, FR-014).
3. Q: El correo de invitación no dice a qué empresa da acceso ni quién la registró. → A: La invitación de la carga masiva dice razón social y NIT del Generador, la organización que lo registró y "si no reconoces esta empresa, no aceptes y avisa a soporte" (FR-022).
4. Q: Un correo equivocado en el Excel deja un administrador pendiente que no se puede desactivar (es el único del Generador). → A: Staff de EcoLink y la organización que hizo la carga pueden corregir el correo de un administrador pendiente; la invitación vieja se anula y se envía una nueva (FR-023).
6. Q: La corrección de correo (aclaración 4) vive en el resultado de la carga, que solo veía quien la subió. → A: El historial y el resultado los ven quien subió la carga, los usuarios de la organización que la ejecutó con permiso de gestión de usuarios y el staff (amplía FR-008).
5. Q: ¿Hay administradores creados por la carga síncrona (contraseña temporal, correo ficticio) con datos reales? → A: No, solo datos de prueba. No se migran; se elimina el código viejo.
7. Q: La corrección de correo podía redirigir la invitación sin que el destinatario anterior se enterara. → A: Al corregir, el correo anterior recibe un aviso de anulación sin el correo nuevo (FR-023).
8. Q (prueba en navegador, 2026-11-21): un administrador pendiente no se podía desactivar: el menú solo ofrecía "Activar" y la guarda de "último administrador" lo contaba como administrador activo. → A: Un usuario pendiente de activación no es un administrador activo: se puede desactivar aunque sea el único de su organización, no cuenta como cobertura para desactivar al último administrador activo, y el menú le ofrece "Desactivar" y nunca "Activar" (se activa solo aceptando su invitación). Aplica a todos los usuarios pendientes.
9. Q: La organización de quien sube puede estar inactiva con sus usuarios activos. → A: Se rechaza al subir y la carga en cola se detiene, en las dos cargas masivas (FR-001, FR-027).

## User Scenarios & Testing *(mandatory)*

### User Story 1 - Subir el archivo y ver el resultado sin esperar con la página abierta (Priority: P1)

Un usuario de un Subgestor o Gestor (o platform staff en nombre de una organización) sube la plantilla Excel diligenciada. El sistema la acepta de inmediato, le indica que la carga quedó en proceso y le muestra el avance. Cuando termina, ve el mismo resumen que hoy: cuántos Generadores se crearon, cuántos se vincularon porque ya existían y los errores por fila. Puede salir de la pantalla y volver más tarde a ver el resultado.

**Why this priority**: Es lo que hace viable el tope de 1000 filas en producción. Sin esto, cualquier carga grande falla por tiempo de espera.

**Independent Test**: Subir un archivo válido y comprobar que la respuesta llega de inmediato con un identificador de carga en estado "en proceso", y que al consultar ese identificador después de procesarse se obtiene el resumen completo.

**Acceptance Scenarios**:

1. **Given** un usuario autorizado y una plantilla válida, **When** sube el archivo, **Then** recibe de inmediato la confirmación de que la carga quedó en cola, con un identificador, sin esperar a que se procesen las filas.
2. **Given** una carga en cola o en proceso, **When** el usuario consulta su estado, **Then** ve "en cola" o "procesando" y el número de filas procesadas sobre el total.
3. **Given** una carga terminada, **When** el usuario consulta su estado, **Then** ve el resumen: creados, vinculados a existentes, errores por fila y el detalle por Generador.
4. **Given** un usuario que salió de la pantalla durante el proceso, **When** vuelve a la carga masiva, **Then** ve sus cargas recientes con su estado y puede abrir el resultado de cualquiera.
5. **Given** un archivo inválido de forma global (no es Excel, falta la hoja "Generadores", supera el tamaño permitido), **When** el usuario lo sube, **Then** el rechazo es inmediato, con el mismo mensaje que hoy, y no se crea ninguna carga en cola.

---

### User Story 2 - Los administradores de los Generadores nuevos se activan por invitación (Priority: P1)

Cuando la carga crea un Generador nuevo, crea también su usuario administrador con el correo de la organización indicado en el archivo. Ese usuario queda pendiente de activación y recibe un correo con un enlace para crear su propia contraseña. Quien hizo la carga ya no ve ni conoce ninguna contraseña.

**Why this priority**: Es la condición para procesar en segundo plano sin guardar contraseñas en ningún lado, y elimina que quien hace la carga conozca las credenciales de una organización ajena.

**Independent Test**: Cargar un Generador nuevo y comprobar que su administrador queda pendiente de activación con el correo de la organización, que se envía una invitación con vigencia de 30 días, que el resultado no contiene contraseñas y que el enlace permite activar la cuenta.

**Acceptance Scenarios**:

1. **Given** una fila de un Generador nuevo con correo de organización válido, **When** se procesa, **Then** se crea su administrador pendiente de activación con ese correo y se le envía una invitación que vence a los 30 días.
2. **Given** una carga terminada, **When** el usuario ve el resultado, **Then** cada Generador nuevo muestra que su administrador fue invitado (y a qué correo), sin ninguna contraseña.
3. **Given** el correo de la organización ya pertenece a otro usuario de EcoLink, **When** se procesa esa fila, **Then** ese Generador no se crea y la fila se reporta como error.
4. **Given** dos Generadores nuevos del mismo archivo con el mismo correo de organización, **When** se procesan, **Then** el primero se crea y el segundo se reporta como error de fila.
5. **Given** un administrador invitado, **When** abre el enlace dentro de los 30 días y define su contraseña, **Then** su cuenta queda activa y puede iniciar sesión.
6. **Given** un Generador que ya existía, **When** se procesa su fila, **Then** solo se crea o reactiva el vínculo, igual que hoy, y no se envía ninguna invitación.

---

### User Story 3 - Aceptar una invitación sigue siendo rápido con miles pendientes (Priority: P2)

Cualquier usuario invitado (por la carga masiva o por el alta normal de usuarios) abre su enlace y la validación responde en el mismo tiempo, haya pocas o miles de invitaciones pendientes en la plataforma.

**Why this priority**: Una sola carga puede dejar 1000 invitaciones pendientes. Hoy la validación compara el enlace contra todas las pendientes, así que aceptar una invitación se degradaría hasta minutos y abriría una vía para saturar el servidor.

**Independent Test**: Con muchas invitaciones pendientes, aceptar una invitación válida y rechazar un enlace falso, comprobando que el trabajo hecho no depende del número de invitaciones pendientes.

**Acceptance Scenarios**:

1. **Given** miles de invitaciones pendientes, **When** un usuario abre un enlace válido, **Then** la invitación se valida comparando solo con la invitación que corresponde a ese enlace.
2. **Given** un enlace inexistente o falso, **When** se intenta aceptar, **Then** se rechaza sin comparar contra las invitaciones pendientes.
3. **Given** una invitación emitida antes de este cambio y aún vigente, **When** su destinatario abre el enlace, **Then** sigue funcionando hasta que venza.

---

### User Story 4 - Limpieza automática de los archivos subidos (Priority: P3)

Los archivos que suben los usuarios se conservan 30 días para revisión o soporte y luego se borran automáticamente. La huella del archivo sigue en la auditoría.

**Why this priority**: Minimización de datos (Ley 1581 de 2012). No bloquea el uso de la funcionalidad.

**Independent Test**: Con una carga de más de 30 días, ejecutar la limpieza programada y comprobar que el archivo ya no existe y que el resultado y la auditoría de la carga se conservan.

**Acceptance Scenarios**:

1. **Given** una carga con más de 30 días, **When** corre la limpieza programada, **Then** su archivo se borra y la carga queda marcada como "archivo eliminado".
2. **Given** una carga con menos de 30 días, **When** corre la limpieza, **Then** su archivo se conserva.

---

### Edge Cases

- **Falla inesperada a mitad del proceso** (se cae el proceso de la cola, error interno): los Generadores ya confirmados quedan creados con su auditoría, cada uno en su propia transacción, y el avance se guarda en esa misma transacción. El proceso se reintenta automáticamente y sigue desde el primer Generador sin confirmar, sin duplicar Generadores ni reenviar invitaciones (aclaración 1). Si se agotan los reintentos, la carga queda "fallida", indica hasta qué fila llegó y conserva lo procesado. El usuario puede subir de nuevo el archivo: las filas ya creadas se vincularán como existentes, sin duplicarse.
- **Error en una fila**: se reporta y la carga sigue con las demás, igual que hoy.
- **Usuario sin permiso consulta una carga ajena**: se responde como si la carga no existiera, sin confirmar que existe.
- **Varias cargas simultáneas de la misma organización**: se permiten dentro de los límites de frecuencia vigentes (5 por hora por usuario, 10 por hora por organización) y se procesan de forma independiente.
- **Dos cargas simultáneas con el mismo NIT nuevo**: la que llegue después lo encuentra ya creado y lo vincula, o reporta un error de fila. Nunca hay organizaciones duplicadas (RN-002).
- **Correo de organización con formato válido pero inexistente**: la invitación rebota. El Generador queda creado y su administrador pendiente. La reactivación la resuelve platform staff con el reenvío de invitación existente.
- **Invitación de carga masiva reenviada después de vencer**: el reenvío normal emite una invitación con la vigencia normal (7 días).
- **Archivo de una carga ya limpiado**: el resultado sigue consultable. Solo se pierde el archivo original.

## Requirements *(mandatory)*

### Functional Requirements

**Recepción y procesamiento**

- **FR-001**: El sistema MUST validar al recibir la carga lo que hoy rechaza el archivo completo (autorización, tipo y tamaño, hoja "Generadores", archivo comprimido sobredimensionado) y rechazarla de inmediato con el mismo mensaje que hoy, sin dejar una carga en cola.
- **FR-002**: Al aceptar un archivo válido, el sistema MUST registrar una carga con estado "en cola" y devolver su identificador de inmediato, sin procesar las filas dentro de la misma petición.
- **FR-003**: El sistema MUST procesar las filas en segundo plano con exactamente las mismas reglas que hoy: columnas A–M, tope de 1000 filas, agrupación por identificación, deduplicación de Generadores existentes, ubicación obligatoria por sede, sin auto-vínculo, una transacción por Generador con su auditoría dentro y un evento por cada vínculo creado o reactivado.
- **FR-004**: La carga MUST pasar por los estados "en cola", "procesando", "terminada" o "fallida", y registrar el total de filas y las procesadas para mostrar el avance.
- **FR-005**: El procesamiento MUST poder reanudarse tras una falla desde el primer Generador sin confirmar, sin crear dos veces un Generador ni enviar dos veces una invitación (aclaración 1). Solo cuando se agoten los reintentos automáticos la carga queda "fallida", y MUST conservar lo ya procesado (creados, vinculados y errores hasta ese punto).
- **FR-006**: El resultado de una carga terminada MUST incluir lo mismo que hoy (creados, vinculados a existentes, errores por fila y detalle por Generador), sin ninguna contraseña. Para un Generador que ya existía, MUST seguir sin exponer datos de la base (id ni razón social registrada), solo lo que vino en el archivo.
- **FR-027**: Antes de cada bloque, el proceso MUST volver a comprobar que quien subió el archivo sigue activo y con el permiso del vínculo, y que la organización en cuyo nombre se carga sigue activa y con la capacidad. Si algo cambió, la carga MUST quedar "fallida" con un motivo claro, conservando lo procesado (revisión de seguridad A4).
- **FR-007**: El evento de auditoría del lote MUST seguir registrando totales, la huella sha256 y el nombre original del archivo, y además el identificador de la carga.

**Acceso al estado y al resultado**

- **FR-008**: Solo quien ejecutó la carga, los usuarios de la organización en cuyo nombre se ejecutó que tengan permiso de gestión de usuarios (aclaración 6), o platform staff, MUST poder consultar su estado y resultado. Para cualquier otro usuario la carga MUST responder como inexistente.
- **FR-009**: El usuario MUST poder ver sus cargas recientes (de los últimos 30 días) con fecha, nombre del archivo, estado y totales, y abrir el resultado de cada una.

**Administradores invitados**

- **FR-010**: Para cada Generador nuevo, el sistema MUST crear su usuario administrador **pendiente de activación**, con el correo de la organización de la fila como correo de acceso, y MUST enviarle una invitación por correo con el mecanismo de invitación existente.
- **FR-011**: Las invitaciones emitidas por la carga masiva MUST vencer a los 30 días. Las demás invitaciones del sistema conservan su vigencia actual (7 días), incluido el reenvío.
- **FR-012**: El sistema MUST dejar de generar contraseñas temporales y correos ficticios para los administradores creados por la carga masiva. Tampoco hará falta el cambio de contraseña obligatorio en el primer ingreso, porque la contraseña la define el propio administrador al activar su cuenta.
- **FR-013**: Si el correo de la organización ya pertenece a cualquier usuario o persona de EcoLink, o ya fue usado por otro Generador nuevo del mismo archivo, la fila MUST reportarse como error y ese Generador MUST NOT crearse (ni la organización, ni sus sedes, ni el vínculo). El correo se compara y se guarda normalizado (minúsculas, sin espacios).
- **FR-014**: La protección contra enumeración (hallazgo #2, 2026-11-03) MUST extenderse a la nueva validación (aclaración 2): el correo en uso y el NIT no vinculable MUST recibir el mismo mensaje, "No fue posible crear o vincular esta fila. Revisa el NIT y el correo de la organización.", para que ninguna fila revele si un correo o un NIT existen.
- **FR-022**: La invitación de un administrador creado por la carga masiva MUST indicar la razón social y el NIT del Generador, la organización que lo registró y que, si no reconoce la empresa, no acepte y avise a soporte (aclaración 3).
- **FR-023**: Staff de EcoLink y los usuarios de la organización que ejecutó la carga con permiso de gestión de usuarios MUST poder corregir el correo de un administrador **todavía pendiente** creado por esa carga. La invitación anterior MUST anularse y MUST enviarse una nueva de 30 días al correo corregido, con las mismas validaciones de FR-013 (aclaración 4). Si el correo cambió, el correo anterior MUST recibir un aviso de que su invitación fue anulada, sin enlace de activación y sin revelar el correo nuevo (aclaración 7).
- **FR-024**: El administrador invitado MUST pertenecer al Generador recién creado (su organización y su tenant), nunca a la organización de quien sube el archivo (revisión de seguridad C1).
- **FR-015**: El nombre de usuario opcional del archivo MUST seguir funcionando como hoy: si viene, se usa y un nombre ocupado es error de fila; si no viene, se genera automáticamente.

**Aceptación de invitaciones**

- **FR-016**: La validación de un enlace de invitación MUST localizar directamente la invitación que corresponde a ese enlace, sin compararlo contra todas las invitaciones pendientes. El token MUST seguir sin guardarse en texto plano.
- **FR-017**: Las invitaciones emitidas antes de este cambio que sigan vigentes MUST poder aceptarse hasta que venzan.
- **FR-025**: Una invitación MUST aceptarse solo si el usuario sigue pendiente de activación, y una sola vez. Desactivar a un usuario o cambiarle el correo MUST anular su invitación pendiente. Aplica a todas las invitaciones del sistema (revisión de seguridad A1).
- **FR-026**: El enlace de invitación MUST NOT quedar legible en la base de datos mientras el correo espera envío o si el envío falla (revisión de seguridad A3).

**Retención**

- **FR-018**: El archivo subido MUST conservarse 30 días desde la carga y luego borrarse automáticamente con una tarea programada diaria. El registro de la carga y su resultado MUST conservarse.
- **FR-019**: El archivo MUST guardarse en almacenamiento privado, nunca accesible por una URL pública, y solo el proceso de la carga lo lee.

**Pantalla**

- **FR-020**: La pantalla de carga masiva MUST mostrar el estado "procesando" con el avance mientras la carga no termine, actualizarse sola hasta que termine y luego mostrar el resultado.
- **FR-021**: La pantalla MUST dejar de mostrar el aviso de "copia las credenciales ahora" y las contraseñas temporales. En su lugar indica que cada administrador nuevo recibió una invitación por correo.

### Key Entities

- **Carga masiva de Generadores**: un archivo subido por un usuario en nombre de una organización. Atributos: quién la ejecutó, organización en cuyo nombre actúa, rol del vínculo (Gestor o Subgestor), nombre original y huella del archivo, referencia al archivo guardado (vacía tras la limpieza), estado, filas totales y procesadas, totales de creados, vinculados y errores, resultado detallado, fechas de creación, inicio y fin, y motivo de falla si falló.
- **Invitación de usuario** (existente): se le agrega una huella de búsqueda del token, que permite localizarla directamente, y la vigencia pasa a depender de quién la emite (30 días si la emite la carga masiva).
- **Usuario administrador del Generador** (existente): nace pendiente de activación, con el correo de la organización, en lugar de activo con correo ficticio y contraseña temporal.

## Success Criteria *(mandatory)*

### Measurable Outcomes

- **SC-001**: El usuario recibe la confirmación de que su carga quedó en proceso en menos de 5 segundos, sea de 1 o de 1000 filas.
- **SC-002**: Una carga de 1000 filas termina con su resultado completo aunque la conexión del usuario se cierre o el usuario salga de la pantalla.
- **SC-003**: Ninguna contraseña de un administrador creado por la carga masiva aparece en respuestas, pantallas, registros ni almacenamiento: el 100% de los administradores nuevos se activan por invitación.
- **SC-004**: Aceptar una invitación tarda lo mismo (con diferencias menores a un segundo) con 10 o con 10.000 invitaciones pendientes en la plataforma.
- **SC-005**: Ningún archivo subido permanece almacenado más de 31 días.
- **SC-006**: Todas las protecciones vigentes de la carga (tope de filas, columnas, auditoría por Generador, mensajes que no permiten enumerar, límites de frecuencia) siguen cubiertas por pruebas automáticas que pasan.

## Assumptions

- Se reutiliza el mecanismo de invitación existente (correo con enlace de activación y pantalla de aceptación). Solo cambia la vigencia para estas invitaciones y la forma de localizar la invitación.
- El proceso en segundo plano corre en la cola que ya usa el proyecto (worker `laravel.queue`). Cómo será la cola en producción (Redis, Vapor u otra) es una decisión de infraestructura aparte, anotada el 2026-11-03.
- El archivo se guarda en el almacenamiento privado del proyecto: disco local en desarrollo, S3 en producción, según el stack decidido.
- No se notifica por correo a quien hizo la carga cuando termina: el resultado se consulta en la pantalla.
- Los límites de frecuencia vigentes (5 cargas por hora por usuario, 10 por hora por organización) se aplican al subir el archivo, no al procesarlo.
- La regla de que el correo de la organización es obligatorio solo para Generadores nuevos (decisión del usuario, 2026-08-13) se mantiene. Para los existentes no se exige ni se valida.
- Si la invitación de un administrador vence sin usarse, la reactivación la hace platform staff con el reenvío existente. Quien hizo la carga no puede reenviarla, porque el usuario pertenece a otra organización.
- El aviso de vínculo comercial al Generador (`GeneratorRelationshipCreatedNotification`) se mantiene. Como su administrador queda pendiente de activación, sigue llegando al correo de la organización por el respaldo existente.
- Fuera de alcance: la decisión de negocio pendiente del hallazgo #1 (consentimiento o revocación del vínculo por parte del Generador) y la normalización del NIT (hallazgo #11). Ambas siguen abiertas y no cambian con esta funcionalidad.
