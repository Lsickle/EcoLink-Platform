# Feature Specification: Carga masiva de Residuos en segundo plano

**Feature Branch**: `main` (sin rama propia, como las specs 004–017 y 001)

**Created**: 2026-11-21

**Status**: Draft

**Input**: User description: "Carga masiva de Residuos en segundo plano, igual que la carga de Generadores de la spec 001 (commit 4ac7f49). Decisiones del usuario (2026-11-21, no reabrir): (1) pasa a la cola, con respuesta inmediata al subir, avance en pantalla, historial de cargas recientes de 30 días, reanudación sin duplicados y limpieza del archivo a los 30 días; (2) tablas propias de Residuos, sin generalizar las de Generadores, reutilizando el almacenamiento privado, la cola, la limpieza, la auditoría y el patrón de proceso por bloques. Se mantiene todo lo existente: autorización, validaciones, plantilla por organización, residuos en Borrador, auditoría por residuo y del lote, tope de 1000 filas y límites de frecuencia. Aplicar desde el diseño las lecciones de la spec 001."

## Contexto

Hoy la Carga Masiva de Residuos (spec 003, plantilla Excel con las sedes de la organización) procesa el archivo mientras el usuario espera la respuesta. Cada fila crea un residuo en su propia transacción.

Medición local del 2026-11-21: 1000 filas completas tardan unos 18,6 s, con unas 16 consultas por fila. En producción, con la base de datos en la nube, serían unos 35 s, y más en organizaciones con muchas sedes, porque cada residuo se excluye de las demás sedes activas. Eso supera los 30 s de un entorno serverless y queda cerca de los 60 s de un balanceador de carga típico. Si la petición se corta, el usuario ve un error y no sabe qué filas se crearon.

La carga de Generadores ya pasó a segundo plano (spec 001). Esta funcionalidad aplica lo mismo a Residuos. A diferencia de Generadores, aquí no hay cuentas de usuario ni invitaciones.

## Clarifications

### Session 2026-11-21

1. Q: En una carga a nombre de un Generador intervienen la organización de quien sube (Subgestor o Gestor) y la dueña de los residuos (Generador). Además de quien la subió y del staff, ¿quién la ve? → A: También la ven los usuarios con permiso de declarar residuos de la organización de quien la subió **y** de la organización dueña de los residuos, aunque la carga la haya subido otra organización (FR-010).
2. Q: La organización de quien sube puede estar inactiva con sus usuarios activos. → A: Se rechaza al subir y la carga en cola se detiene, en las dos cargas masivas (FR-001, FR-009).

## User Scenarios & Testing *(mandatory)*

### User Story 1 - Subir el archivo y ver el resultado sin esperar con la página abierta (Priority: P1)

Un usuario que declara residuos sube la plantilla diligenciada. Puede ser para su propia organización, a nombre de un Generador con el que tiene una relación comercial activa, o como platform staff a nombre de cualquier organización. El sistema acepta el archivo de inmediato, indica que la carga quedó en proceso y muestra el avance. Al terminar ve el mismo resumen que hoy: cuántos residuos se crearon, los errores por fila y el detalle de cada residuo creado. Puede salir de la pantalla y volver más tarde a ver el resultado.

**Why this priority**: Es lo que hace confiable el tope de 1000 filas en producción, sin depender de los tiempos de espera de la infraestructura.

**Independent Test**: Subir un archivo válido y comprobar que la respuesta llega de inmediato con un identificador de carga "en cola", y que al consultarlo después de procesarse se obtiene el resumen completo.

**Acceptance Scenarios**:

1. **Given** un usuario autorizado y una plantilla válida, **When** sube el archivo, **Then** recibe de inmediato la confirmación de que la carga quedó en cola, con un identificador, sin esperar a que se procesen las filas.
2. **Given** una carga en cola o en proceso, **When** el usuario la consulta, **Then** ve "en cola" o "procesando N de M filas", y la pantalla se actualiza sola.
3. **Given** una carga terminada, **When** el usuario la consulta, **Then** ve los residuos creados, los errores por fila y el detalle de cada residuo (nombre, código, sede o "todas las sedes" y peligrosidad), igual que hoy.
4. **Given** un usuario que salió de la pantalla durante el proceso, **When** vuelve a la carga masiva de Residuos, **Then** ve sus cargas recientes con su estado y puede abrir el resultado de cualquiera.
5. **Given** un archivo inválido de forma global (no es Excel, falta la hoja de captura, supera el tamaño permitido), **When** el usuario lo sube, **Then** el rechazo es inmediato, con el mismo mensaje que hoy, y no se crea ninguna carga.
6. **Given** un archivo sin filas de datos, **When** se procesa, **Then** el resultado informa que no hay filas para procesar, igual que hoy.

---

### User Story 2 - Una falla a mitad de la carga no duplica residuos (Priority: P1)

Si el proceso se interrumpe a mitad de la carga, se reanuda solo desde la primera fila sin confirmar. Ningún residuo se crea dos veces, y lo ya creado conserva su auditoría.

**Why this priority**: A diferencia de Generadores, un residuo repetido no se detecta como "ya existente": se crearía dos veces. La reanudación segura es la condición para procesar en segundo plano.

**Independent Test**: Interrumpir el proceso de una carga de 300 filas a mitad, dejar que se reanude y comprobar que hay exactamente un residuo por fila válida y un evento de creación por residuo.

**Acceptance Scenarios**:

1. **Given** una carga en proceso, **When** el proceso se interrumpe y se reanuda, **Then** continúa desde la primera fila sin confirmar, y las filas ya confirmadas no vuelven a crear residuos.
2. **Given** una carga cuyos reintentos automáticos se agotaron, **When** el usuario la consulta, **Then** la ve "fallida", con la fila donde se detuvo y lo ya creado conservado.
3. **Given** una carga que no se pudo poner en cola por una falla de la infraestructura, **When** el usuario sube el archivo, **Then** recibe un mensaje claro para volver a intentarlo, y la carga queda "fallida", no "en cola" para siempre.

---

### User Story 3 - Los cambios de autorización detienen una carga pendiente (Priority: P2)

Mientras la carga espera o se procesa, el sistema vuelve a comprobar en cada tramo que quien la subió todavía puede declarar residuos para esa organización. Si algo cambió, la carga se detiene.

**Why this priority**: La carga puede crear cientos de residuos a nombre de otra organización varios minutos después de la subida. Revocar una relación comercial o desactivar a un usuario debe surtir efecto también sobre lo que ya estaba en cola.

**Independent Test**: Con una carga en cola a nombre de un Generador, revocar la relación comercial, dejar que el proceso arranque y comprobar que la carga queda "fallida" por autorización, sin residuos creados después del cambio.

**Acceptance Scenarios**:

1. **Given** una carga en cola o en proceso, **When** quien la subió es desactivado o pierde el permiso de declarar residuos antes de un tramo, **Then** la carga queda "fallida" con un motivo de autorización y no crea más residuos.
2. **Given** una carga a nombre de un Generador, **When** la relación comercial con ese Generador se revoca antes de un tramo, **Then** la carga queda "fallida" con el mismo motivo.
3. **Given** una carga, **When** quien la subió pasa a otra organización o la organización destino se inactiva, **Then** la carga queda "fallida" con el mismo motivo.
4. **Given** una carga detenida por autorización, **When** el usuario la consulta, **Then** ve el motivo y lo creado hasta ese momento.

---

### User Story 4 - Limpieza automática de los archivos subidos (Priority: P3)

Los archivos subidos se conservan 30 días y luego se borran automáticamente. El resultado y la auditoría de la carga se conservan.

**Why this priority**: Minimización de datos (Ley 1581 de 2012). No bloquea el uso.

**Independent Test**: Con una carga de más de 30 días, ejecutar la limpieza y comprobar que el archivo ya no existe y que el resultado sigue consultable.

**Acceptance Scenarios**:

1. **Given** una carga de Residuos con más de 30 días, **When** corre la limpieza programada, **Then** su archivo se borra y la carga queda marcada como "archivo eliminado".
2. **Given** una carga con menos de 30 días, o todavía en cola o en proceso, **When** corre la limpieza, **Then** su archivo se conserva.

---

### Edge Cases

- **Error en una fila** (catálogo inexistente o ambiguo, campos obligatorios faltantes, clasificación peligrosa sin corrientes ni códigos UN, sede inexistente): se reporta con el mismo mensaje de hoy y la carga sigue con las demás.
- **Subir dos veces el mismo archivo**: se crean los residuos dos veces, igual que hoy. La carga no deduplica residuos entre cargas distintas (ver Assumptions).
- **Una sede indicada en el archivo se desactiva mientras la carga espera**: las filas que la usan dan error de fila, igual que si la sede no existiera al subir.
- **Varias cargas a la vez de la misma organización**: cada una se procesa por separado. El límite de frecuencia actual sigue aplicando al subir.
- **El usuario pierde el permiso después de terminar la carga**: puede seguir consultando el resultado de sus cargas, como en la spec 001.
- **La carga ya no existe o no es visible para quien consulta**: responde como inexistente, y la pantalla deja de actualizarla.

## Requirements *(mandatory)*

### Functional Requirements

**Recepción y procesamiento**

- **FR-001**: Al recibir la carga, el sistema MUST validar lo que hoy rechaza el archivo completo (autorización, tipo y tamaño, hoja de captura, archivo comprimido sobredimensionado, organización destino inactiva). Si algo falla, MUST rechazarla de inmediato con el mismo mensaje que hoy y sin dejar una carga en cola.
- **FR-002**: Al aceptar un archivo válido, el sistema MUST registrar una carga "en cola" y devolver su identificador de inmediato, sin procesar las filas dentro de la misma petición.
- **FR-003**: El sistema MUST procesar las filas en segundo plano con las mismas reglas de hoy:
  - mismas columnas, catálogos, validaciones y tope de 1000 filas;
  - el residuo nace en Borrador;
  - la sede indicada, o todas las sedes si no se indica;
  - una transacción por residuo, con su evento de creación dentro.
- **FR-004**: La carga MUST pasar por los estados "en cola", "procesando", "terminada" o "fallida", y registrar el total de filas y las procesadas para mostrar el avance.
- **FR-005**: El procesamiento MUST poder reanudarse tras una falla desde la primera fila sin confirmar, sin crear dos veces un residuo. Solo al agotar los reintentos automáticos la carga queda "fallida", y MUST conservar lo ya procesado.
- **FR-006**: El resultado de una carga terminada MUST incluir lo mismo que hoy: residuos creados, errores por fila y, por cada residuo creado, nombre, código, sede (o "todas las sedes") y peligrosidad.
- **FR-007**: El evento de auditoría del lote MUST seguir registrando totales, la huella sha256 y el nombre original del archivo, además del identificador de la carga. MUST registrarse también un evento al encolar y otro si la carga falla.
- **FR-008**: Si la carga no se puede poner en cola por una falla de la infraestructura, el usuario MUST recibir un mensaje claro para volver a intentarlo, y la carga MUST quedar "fallida".

**Autorización durante el proceso**

- **FR-009**: Antes de cada tramo, el proceso MUST volver a comprobar las condiciones de autorización. Si alguna cambió, la carga MUST quedar "fallida" con el motivo "La autorización de quien ejecutó la carga cambió", conservando lo creado hasta entonces. Las condiciones son:
  - quien subió el archivo sigue activo, con el permiso de declarar residuos y en la misma organización;
  - la organización destino sigue activa;
  - si la carga es a nombre de otra organización, la relación comercial activa con ella se mantiene, salvo que quien la subió sea platform staff.

**Acceso al estado y al resultado**

- **FR-010**: Pueden consultar el estado y el resultado de una carga (aclaración 1):
  - quien la subió;
  - los usuarios con permiso de declarar residuos de la organización de quien la subió;
  - los usuarios con permiso de declarar residuos de la organización dueña de los residuos, aunque la carga la haya subido otra organización;
  - platform staff.

  Para cualquier otro usuario la carga MUST responder como inexistente, con el mismo mensaje que una carga que no existe.
- **FR-011**: El usuario MUST poder ver las cargas recientes que puede consultar (últimos 30 días), con fecha, nombre del archivo, organización destino, estado y totales, y abrir el resultado de cada una.

**Retención**

- **FR-012**: El archivo subido MUST conservarse 30 días desde la carga y luego borrarse con la limpieza diaria existente. La carga y su resultado MUST conservarse.
- **FR-013**: El archivo MUST guardarse en el almacenamiento privado de las cargas masivas, nunca accesible por una URL pública, y solo el proceso de la carga lo lee.

**Pantalla**

- **FR-014**: La pantalla de carga masiva de Residuos MUST mostrar "en cola" y luego "procesando N de M filas", actualizarse sola hasta terminar y entonces mostrar el resultado. MUST dejar de actualizarse cuando la carga termina, falla, deja de existir o deja de ser visible.
- **FR-015**: La pantalla MUST mostrar una sección de cargas recientes que no repita filas al pedir más páginas, aunque se haya subido una carga nueva entretanto.
- **FR-016**: La descarga de la plantilla y su autorización MUST funcionar igual que hoy.

### Key Entities

- **Carga masiva de Residuos**: un archivo aceptado para procesar. Registra quién la subió, en nombre de qué organización, el estado, el avance (filas totales y procesadas), los totales, los errores previos al proceso por fila, el motivo y la fila de una falla, y el archivo (disponible o eliminado) con su huella.
- **Resultado por fila**: lo que pasó con cada fila procesada: residuo creado (con nombre, código, sede y peligrosidad) o error con su mensaje. Una fila nunca se registra dos veces en la misma carga.

## Success Criteria *(mandatory)*

### Measurable Outcomes

- **SC-001**: Un archivo de 1000 filas recibe confirmación en menos de 5 segundos, independientemente de cuánto tarde el proceso.
- **SC-002**: Un usuario que sale de la pantalla durante una carga puede volver y ver su resultado completo dentro de los 30 días siguientes.
- **SC-003**: Tras una interrupción del proceso a mitad de una carga, el 100 % de las filas válidas queda creado exactamente una vez, con su evento de auditoría.
- **SC-004**: Ninguna carga queda indefinidamente "en cola" por una falla al encolarla: o se procesa, o queda "fallida" con un mensaje.
- **SC-005**: A los 31 días de una carga su archivo ya no existe, y el resultado y la auditoría siguen disponibles.
- **SC-006**: Un usuario sin acceso a una carga no puede distinguir si existe o no.

## Assumptions

- **Solo Residuos.** La carga de Generadores ya está en segundo plano (spec 001) y no cambia. Las tablas de Residuos son propias (decisión del usuario).
- **Infraestructura reutilizada:** almacenamiento privado, cola de cargas masivas, limpieza diaria, registro de auditoría desde el proceso y patrón por bloques con avance guardado en la transacción de cada fila. El proceso de la cola de producción ya debe escuchar esa cola por la spec 001.
- **Sin deduplicación entre cargas.** Subir dos veces el mismo archivo crea los residuos dos veces, como hoy. La reanudación evita duplicados solo dentro de la misma carga.
- **Sin aviso por correo** al terminar. El seguimiento es en pantalla, como en Generadores.
- **Límites de frecuencia actuales** de la carga de Residuos sin cambio.
- **No se agrega** a la carga de Residuos un tope de cargas sin terminar ni un tope diario. Quedan en ECO-423 junto con los de Generadores.
- **Datos personales:** la plantilla de Residuos no lleva datos personales de terceros como la de Generadores, pero el archivo puede incluir nombres y referencias internas de la organización. Se aplica la misma retención de 30 días.
- **Rendimiento del proceso:** no se optimizan las consultas por fila. El proceso en segundo plano elimina el límite de tiempo de la petición.
