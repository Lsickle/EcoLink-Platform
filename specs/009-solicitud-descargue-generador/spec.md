# Feature Specification: Solicitud de descargue creada por el Generador (autotransporte)

**Feature Branch**: `009-solicitud-descargue-generador`

**Created**: 2026-11-06

**Status**: Draft

**Input**: User description: "En la solicitud de descargue el Generador transporta los residuos con sus propios vehículos. Al crearla debe escoger a cuál de sus Gestores o Subgestores le hace la solicitud, en qué sede va a descargar (con sus direcciones; si es un Subgestor, sus sedes), qué residuos lleva y en qué cantidades, como en una solicitud de servicio. Solo puede llevar residuos con tratamiento aprobado del Gestor o Subgestor al que se los lleva. Hoy el Generador ve la lista vacía y sin botón para crear."

## Contexto

Verificación hecha el 2026-11-06. Hoy:

- **Sidebar**: "Solicitudes de Descargue" ya está en el grupo Servicios, junto a "Solicitudes de Cargue" (antes "Solicitudes de Servicio"). Cambio del mismo día, todavía sin commit.
- **Diferencia entre las dos solicitudes**: en la de **cargue**, otra organización (Gestor o Subgestor) recoge los residuos. En la de **descargue**, el Generador los lleva con sus propios vehículos y conductores y le pide al destinatario que lo habilite para descargar en su planta (modalidad autotransporte, D-RCP-02).
- **Por qué el Generador ve la lista vacía**: casi todas las solicitudes de descargue nacen solas al confirmarse una programación de recolección (D-PRG-13). En esas el transportador es el Gestor, así que el Generador no tiene ninguna.
- **Creación manual**: el sistema ya permite crear una solicitud manual en Borrador y luego enviarla, pero no existe pantalla para hacerlo. Tampoco valida que la sede receptora sea de un destinatario vinculado ni que los residuos estén aprobados para ese destinatario.
- **Lo que ya funciona y se reutiliza**:
  - la decisión (Aprobar/Rechazar) de la organización dueña de la sede receptora;
  - la cita de recepción en planta, que se acuerda después de aprobar;
  - el manifiesto de descargue;
  - la regla de "residuos elegibles para un destinatario" de la solicitud de servicio (residuo Aprobado con evaluación técnica completa atribuible a ese destinatario, spec 008), y el filtro de residuos excluidos por sede (spec 005).

## Decisiones del usuario (2026-11-06)

1. **Destinatario**: el Generador escoge entre sus Gestores y sus Subgestores con vínculo activo.
2. **Sede de origen obligatoria**: la sede del Generador de donde salen los residuos. Filtra los residuos excluidos de esa sede (spec 005).
3. **Vehículo y conductor propios**: opcionales mientras la solicitud está en Borrador, obligatorios para enviarla.
4. **Fecha y hora estimadas de llegada**: opcionales. La franja real se acuerda en la cita de recepción en planta.
5. **Sedes de un Subgestor**: si el destinatario es un Subgestor, el Generador puede descargar en las sedes del Subgestor **y también** en las de los Gestores con los que ese Subgestor trabaja en cadena.
6. **Excepción a la spec 006 (US8) solo en esta pantalla**: para lo anterior, el Generador ve el nombre de esos Gestores y sus sedes. En el resto de pantallas sigue sin ver con qué Gestores trabaja su Subgestor.
7. **Aprobación en dos pasos**: si el Generador escogió un Subgestor y descarga en una sede de un Gestor, aprueba primero el Subgestor y después el Gestor confirma que recibe. En los demás casos decide solo la organización dueña de la sede receptora.
8. **Sede receptora libre**: puede ser cualquier sede del destinatario, no necesariamente la del tratamiento aprobado de cada residuo.
9. **Bloqueo de cartera**: si el par Generador↔destinatario tiene un bloqueo de cartera que impide nuevas solicitudes de cargue, también impide las de descargue.
10. **Rol Administrador**: puede enviar y decidir solicitudes de descargue en todos los pasos, también en las automáticas (antes solo Logística enviaba y Operaciones decidía).
11. **Creación manual solo en autotransporte**: la solicitud manual de recolección (COLLECTION) deja de existir; esas siguen naciendo de la programación.
12. **El Generador registra sus propios conductores** (2026-11-07, hallado en la prueba en navegador): un Generador puede registrar personal de transporte propio aunque no tenga la capacidad de transporte (`can_transport_waste`), que lo convertiría en Subgestor en otras pantallas. Ajusta el alcance de RN-090 / D-PRG-04 solo para el personal de transporte.
13. **Auxiliar opcional** (2026-11-07): la solicitud de descargue admite un auxiliar opcional, con el mismo patrón que la programación de recolección: personal de transporte propio, activo, con vínculo activo y distinto del conductor.
14. **El Subgestor también gestiona la cita de recepción** (2026-11-07, tras la revisión de seguridad T043, hallazgo A): en la US3 el Subgestor destinatario puede proponer, contraproponer, confirmar y reprogramar la cita de recepción, igual que el Generador. Sus acciones se registran con su propio rol, nunca como Generador. Actúa del mismo lado que el Generador (el lado que pide): lo que propone el Gestor lo puede confirmar el Generador o el Subgestor, y lo que proponen el Generador o el Subgestor lo confirma el Gestor.
15. **Datos del conductor y del auxiliar ante otras organizaciones** (2026-11-07, Ley 1581, hallazgo B): la organización receptora y el Subgestor solo ven el nombre, el tipo y número de documento, la licencia (número, categoría y vencimiento) y el permiso de mercancías peligrosas. Nunca ven la fecha de nacimiento, el género, el correo, el teléfono ni la dirección.

## User Scenarios & Testing *(mandatory)*

### User Story 1 - El Generador crea y envía una solicitud de descargue a un Gestor (Priority: P1)

Un usuario de un Generador entra a "Solicitudes de Descargue", pulsa "Nueva solicitud de descargue" y escoge:
1. un Gestor vinculado;
2. una sede de ese Gestor (con nombre y dirección);
3. la sede propia de donde salen los residuos;
4. los residuos aprobados para ese Gestor, con sus cantidades.

Guarda en Borrador. Luego asigna su vehículo y su conductor y la envía. El Gestor la ve en su lista y la aprueba o rechaza.

**Why this priority**: Es el caso base. Sin él el Generador no puede pedir que lo habiliten para descargar con sus propios vehículos.

**Independent Test**: Con un Generador vinculado a un Gestor y un residuo Aprobado para ese Gestor, crear la solicitud desde la pantalla, enviarla y comprobar que el Gestor puede aprobarla.

**Acceptance Scenarios**:

1. **Given** un usuario del Generador con permiso para crear solicitudes de descargue, **When** entra al listado, **Then** ve el botón "Nueva solicitud de descargue" y sus propias solicitudes.
2. **Given** el formulario de creación, **When** escoge el destinatario, **Then** solo aparecen los Gestores y Subgestores con vínculo activo con su organización.
3. **Given** un Gestor escogido, **When** abre la sede receptora, **Then** ve las sedes activas de ese Gestor con nombre y dirección.
4. **Given** el destinatario y la sede de origen escogidos, **When** agrega residuos, **Then** solo puede escoger residuos Aprobados con evaluación técnica completa atribuible a ese destinatario y no excluidos de la sede de origen.
5. **Given** una solicitud en Borrador sin vehículo o sin conductor, **When** intenta enviarla, **Then** el sistema no la envía e indica qué falta.
6. **Given** una solicitud en Borrador con vehículo y conductor propios, activos y con vínculo activo, **When** la envía, **Then** queda Enviada y el Gestor la ve para decidir.
7. **Given** la solicitud Enviada, **When** el Gestor la aprueba, **Then** queda Aprobada y se puede acordar la cita de recepción en planta, como hoy.

---

### User Story 2 - El Generador lleva residuos a un Subgestor, a una sede del propio Subgestor (Priority: P1)

El Generador escoge un Subgestor vinculado y una sede del Subgestor. Solo puede llevar los residuos aprobados para ese Subgestor. Decide el Subgestor.

**Why this priority**: Los Subgestores son destinatarios habituales del Generador. Es el mismo flujo de la US1 con otro tipo de destinatario.

**Independent Test**: Con un Generador vinculado a un Subgestor y un residuo Aprobado en la cadena con ese Subgestor, crear y enviar la solicitud a una sede del Subgestor y comprobar que la decide el Subgestor.

**Acceptance Scenarios**:

1. **Given** un Subgestor escogido como destinatario, **When** abre la sede receptora, **Then** ve las sedes del Subgestor, cada una con nombre y dirección.
2. **Given** una sede del Subgestor escogida, **When** el Generador envía la solicitud, **Then** la decide el Subgestor, en un solo paso.

---

### User Story 3 - Con un Subgestor, el Generador descarga en una sede del Gestor y aprueban los dos (Priority: P2)

El Generador escoge un Subgestor, pero escoge como sede receptora una sede de un Gestor con el que ese Subgestor trabaja en cadena. Al enviarla:
1. primero la aprueba o rechaza el Subgestor;
2. si el Subgestor la aprueba, el Gestor confirma que recibe o la rechaza.

**Why this priority**: Es la regla nueva más compleja: requiere un paso de aprobación intermedio y la excepción a la spec 006. Las US1 y US2 ya cubren el caso común.

**Independent Test**: Con una cadena Generador → Subgestor → Gestor, enviar una solicitud a una sede del Gestor y comprobar que el Gestor no puede decidir hasta que el Subgestor apruebe.

**Acceptance Scenarios**:

1. **Given** un Subgestor escogido, **When** abre la sede receptora, **Then** además de las sedes del Subgestor ve las sedes de los Gestores con los que ese Subgestor tiene vínculo activo, agrupadas por organización y con el nombre de cada Gestor.
2. **Given** una sede del Gestor escogida y la solicitud enviada, **When** el Gestor intenta decidir antes que el Subgestor, **Then** el sistema no lo permite.
3. **Given** la solicitud enviada, **When** el Subgestor la aprueba, **Then** queda pendiente de la confirmación del Gestor y el Gestor ya puede decidir.
4. **Given** la aprobación del Subgestor, **When** el Gestor confirma, **Then** queda Aprobada y se puede acordar la cita de recepción en la sede del Gestor.
5. **Given** la solicitud enviada, **When** el Subgestor o el Gestor la rechaza, **Then** queda Rechazada con el motivo, y el Generador lo ve.
6. **Given** cualquier otra pantalla del Generador (por ejemplo, Residuos Preaprobados o Evaluaciones de Residuos), **Then** sigue sin ver con qué Gestores trabaja su Subgestor (spec 006 US8 vigente).

---

### Edge Cases

- **El vínculo se desactiva después de enviar la solicitud** (Generador↔destinatario, o Subgestor↔Gestor en la US3): mientras no se haya decidido, no se puede aprobar. Se puede rechazar o dejar sin decidir.
- **El residuo deja de estar Aprobado** (por ejemplo, Suspendido) después de crear el Borrador: no se puede enviar la solicitud mientras lo incluya.
- **Se cambia el destinatario o la sede de origen en el Borrador**: se quitan los residuos que dejan de ser elegibles y se le avisa al usuario.
- **El vehículo o el conductor dejan de estar activos** antes de enviar: no se puede enviar hasta cambiarlos.
- **Un Subgestor sin Gestores vinculados**: solo aparecen sus propias sedes.
- **Un destinatario sin sedes activas**: el formulario lo indica y no deja continuar.
- **Las solicitudes que nacen solas** desde una programación de recolección siguen como hoy: no cambian ni su origen ni quién las decide.
- **Una organización que es Gestor y Subgestor a la vez** frente al mismo Generador: se trata según el vínculo que el Generador escogió como destinatario.

## Requirements *(mandatory)*

### Functional Requirements

**Listado y acceso**

- **FR-001**: El listado de solicitudes de descargue MUST mostrarle al Generador las solicitudes que creó su organización, con su destinatario, sede receptora, estado y fecha.
- **FR-002**: El listado MUST mostrar el botón "Nueva solicitud de descargue" solo a quien tiene el permiso para crear solicitudes de descargue.

**Creación**

- **FR-003**: El formulario MUST pedir el destinatario y solo ofrecer las organizaciones Gestor o Subgestor con vínculo activo con la organización del usuario.
- **FR-004**: El formulario MUST pedir la sede receptora y mostrar, para cada sede, su nombre y su dirección. Solo se ofrecen sedes activas.
- **FR-005**: Si el destinatario es un Gestor, las sedes receptoras ofrecidas MUST ser solo las de ese Gestor.
- **FR-006**: Si el destinatario es un Subgestor, las sedes receptoras ofrecidas MUST ser las del Subgestor más las de los Gestores con los que ese Subgestor tiene vínculo activo, agrupadas por organización y con su nombre.
- **FR-007**: La visibilidad de FR-006 MUST quedar limitada a esta pantalla. El resto de las pantallas del Generador mantienen la regla de la spec 006 (US8).
- **FR-008**: El formulario MUST pedir la sede de origen, que debe ser una sede activa de la organización del usuario.
- **FR-009**: Los residuos ofrecidos MUST ser solo los de la organización del usuario que estén Aprobados, con evaluación técnica completa atribuible al destinatario escogido y no excluidos de la sede de origen. Es la misma regla de elegibilidad de la solicitud de cargue.
- **FR-010**: Si la sede receptora es de un Gestor alcanzado a través del Subgestor (FR-006), los residuos ofrecidos MUST ser además solo los que ese Gestor evaluó en la cadena con ese Subgestor.
- **FR-011**: La sede receptora MAY ser cualquier sede activa del destinatario (o, en la US3, del Gestor escogido). No tiene que ser la sede donde está el tratamiento aprobado de cada residuo: basta con que el residuo esté aprobado para esa organización, y el destinatario lo mueve internamente si hace falta (decisión del usuario, 2026-11-06).
- **FR-012**: Cada residuo MUST llevar cantidad (mayor que cero) y unidad, y MAY llevar tipo de embalaje, igual que en la solicitud de cargue.
- **FR-013**: El formulario MAY pedir la fecha y hora estimadas de llegada. Si se indican, no pueden estar en el pasado.
- **FR-014**: El formulario MAY pedir el vehículo y el conductor. Si se indican, deben ser de la organización del usuario, estar activos y, en el caso del conductor, tener vínculo activo (reglas vigentes).
- **FR-014a**: El formulario MAY pedir un auxiliar, que debe ser personal de transporte de la organización del usuario, activo, con vínculo activo y distinto del conductor (decisión 13). No es obligatorio para enviar.
- **FR-015**: Al guardar, la solicitud MUST quedar en Borrador, marcada como autotransporte y con la organización del usuario como transportador.
- **FR-016**: El servidor MUST validar FR-003 a FR-014 al guardar y al editar el Borrador, sin depender de lo que filtre la pantalla.

**Cartera**

- **FR-016a**: Si el par Generador↔destinatario tiene un bloqueo de cartera activo que impide nuevas solicitudes, el sistema MUST NOT permitir crear ni enviar una solicitud de descargue a ese destinatario, y debe decirle al usuario por qué (decisión del usuario, 2026-11-06). En la US3 cuenta el par Generador↔Subgestor, que es el destinatario escogido.

**Envío**

- **FR-017**: Enviar la solicitud MUST exigir vehículo y conductor válidos (FR-014) y volver a validar el vínculo con el destinatario y la elegibilidad de cada residuo. Si algo dejó de cumplirse, el sistema no la envía y dice qué falla.
- **FR-018**: El Generador MUST poder editar y eliminar su solicitud solo mientras está en Borrador.

**Decisión**

- **FR-019**: Si la sede receptora es del destinatario escogido, MUST decidirla (Aprobar o Rechazar con motivo) solo la organización dueña de la sede, en un solo paso.
- **FR-020**: Si el destinatario es un Subgestor y la sede receptora es de un Gestor (FR-006), la decisión MUST tener dos pasos: primero decide el Subgestor y, solo si aprueba, decide el Gestor. La solicitud queda Aprobada solo cuando aprueban los dos.
- **FR-021**: Mientras la solicitud está pendiente del Gestor (FR-020), MUST verse en un estado distinto de Enviada y de Aprobada, para que el Generador, el Subgestor y el Gestor sepan de quién depende.
- **FR-022**: Un rechazo en cualquiera de los dos pasos MUST dejar la solicitud Rechazada con el motivo, visible para el Generador.
- **FR-023**: El sistema MUST NOT permitir aprobar (en ningún paso) si al momento de decidir no está activo el vínculo que la sustenta: Generador↔destinatario y, en la US3, también Subgestor↔Gestor.
- **FR-024**: El Subgestor y el Gestor de la US3 MUST ver la solicitud en su listado. El Gestor la ve desde que se envía, aunque no pueda decidir hasta que el Subgestor apruebe.
- **FR-025**: Cada creación, envío y decisión MUST quedar en el registro de auditoría, como hoy.

**Lo que no cambia**

- **FR-026**: Las solicitudes que nacen solas desde una programación de recolección MUST seguir funcionando igual: mismo origen, mismo estado inicial y misma organización que decide.
- **FR-027**: La cita de recepción en planta y el manifiesto de descargue MUST seguir funcionando igual sobre una solicitud Aprobada creada por esta vía.
- **FR-028**: Una organización Generadora (`can_generate_waste`) MUST poder registrar y gestionar su propio personal de transporte aunque no tenga `can_transport_waste` (decisión 12). Esto no le da ninguna otra capacidad de Subgestor ni de transportador.

### Key Entities *(include if feature involves data)*

- **Solicitud de descargue**: la pide el Generador para descargar con sus propios vehículos. Tiene número, modalidad (autotransporte), transportador (el Generador), destinatario escogido (Gestor o Subgestor), sede de origen, sede receptora, vehículo y conductor, fecha estimada de llegada, estado y motivo de rechazo. En la US3 guarda además quién aprobó cada paso y cuándo.
- **Ítem de la solicitud**: un residuo con su cantidad, unidad y embalaje.
- **Vínculos**: Generador↔Gestor, Generador↔Subgestor y Subgestor↔Gestor (ya existen). Definen qué destinatarios y qué sedes se ofrecen.
- **Evaluación de tratamiento del residuo**: ya existe. Define qué residuos puede llevar el Generador a cada destinatario.

## Success Criteria *(mandatory)*

### Measurable Outcomes

- **SC-001**: Un usuario del Generador crea y envía una solicitud de descargue con tres residuos en menos de 3 minutos, sin salir de la pantalla.
- **SC-002**: El 100 % de los intentos de incluir un residuo no elegible para el destinatario, o una sede de una organización no vinculada, se rechaza en el servidor, aunque se salten los filtros de la pantalla.
- **SC-003**: En la US3, el Gestor no puede aprobar ni una sola solicitud antes que el Subgestor.
- **SC-004**: El Generador no ve los Gestores de su Subgestor en ninguna pantalla distinta de la creación de solicitudes de descargue.
- **SC-005**: Las solicitudes que nacen desde una programación de recolección siguen funcionando igual: ninguna prueba existente de ese flujo se rompe.

## Assumptions

- **Por qué es Tier 2**: cambia la API, la UI y el flujo de estados, y toca el aislamiento entre organizaciones. Pide revisión de `especialista-seguridad`.
- **Permisos**: se reutilizan los permisos existentes de crear, editar y decidir solicitudes de descargue. El rol que crea es el que hoy los trae (Logística del lado transportador, o Administrador).
- **Decisión del Subgestor (US3)**: la ejerce con el mismo permiso de decidir que ya tiene su rol de planta receptora (Operaciones o Administrador).
- **Elegibilidad de los residuos**: se reutiliza la regla de elegibilidad de la solicitud de cargue en vez de definir una nueva.
- **Fuera de alcance**:
  - renombrar "Solicitudes de Servicio" a "Solicitudes de Cargue" fuera del sidebar;
  - la app móvil;
  - avisos o notificaciones nuevos al destinatario más allá de verla en su listado.
- **Dos ejes de evaluación**: se usa la evaluación técnica de la spec 008. El eje comercial no bloquea la solicitud.
