# Feature Specification: Calendario de recepción en planta y notificación de agendamiento

**Feature Branch**: `010-calendario-recepcion-planta`

**Created**: 2026-11-07

**Status**: Draft

**Input**: User description: "Usemos la librería de calendario para programar la recepción de servicios de descargue, así es más fácil tomar el servicio, agregarlo en el calendario y ajustar la duración de inicio y fin estimado. Si el Generador no está de acuerdo con el día y la hora programados por el Gestor o Subgestor, gestiona el ajuste fuera de la plataforma. No se hace una propuesta adicional: el Generador solo indica la fecha y hora en que quiere llegar y la planta la considera para programar. Si la planta cambia la fecha u hora, debe haber una función de notificar agendamiento para que el Generador se entere por correo de la plataforma."

## Contexto

Verificación hecha el 2026-11-07, sobre la spec 009 (commit a2a0d19) y la corrección del panel de la cita del mismo día (zona horaria, bloqueo y usuarios ocultos).

Hoy:
- **La cita es bilateral**: una parte **propone** una franja y la otra la **confirma** o la **contrapropone**; una cita Confirmada se puede **reprogramar**.
- **Se escribe a mano**: la cita se programa en el detalle de la solicitud, escribiendo la fecha y las horas.
- **La agenda es una lista de consulta**: la "Agenda de Recepciones" no sirve para programar.
- **El Generador ya dice cuándo quiere llegar**: la solicitud de descargue tiene una fecha y hora estimadas de llegada, opcionales (spec 009).
- **El calendario ya existe**: la Programación de Recolección tiene un calendario al que se arrastran solicitudes desde un panel lateral, y la librería ya está instalada.
- **El manifiesto depende de la cita**: el manifiesto de descargue exige una cita Confirmada.
- **El correo funciona**: la plataforma ya envía correos (invitaciones, recuperación de contraseña) con una cola de envío.

## Decisiones del usuario (2026-11-07)

1. **La cita la programa solo la planta receptora**, que es el Gestor o Subgestor dueño de la sede receptora. Se **eliminan** la propuesta, la contrapropuesta y la confirmación del Generador.
2. **El Generador indica su fecha y hora deseadas** en la solicitud (fecha estimada de llegada) y la planta la tiene en cuenta. Si no está de acuerdo con lo programado, lo arregla **fuera de la plataforma**, comunicándose con la planta.
3. **Calendario con arrastrar y soltar**:
   - la planta arrastra la solicitud al calendario y nace una franja de **1 hora**;
   - la franja se mueve y se estira o encoge entre **15 minutos y 24 horas**, en saltos de 15 minutos;
   - no hay muelles por ahora;
   - se permiten citas a la misma hora, que se ven una al lado de la otra.
4. **El calendario reemplaza la "Agenda de Recepciones"**.
5. **El panel de pendientes muestra solo solicitudes de autotransporte**. Las que nacen de una programación de recolección se programan desde el detalle de la solicitud, aunque sus citas también se ven en el calendario.
6. **El lado que pide ve sus citas en solo lectura**: el Generador, y el Subgestor en la cadena, las ven en el calendario y en el detalle.
7. **Estados de la cita**:
   - la cita nace en **Borrador** y solo la ve la planta;
   - con **"Notificar agendamiento"** pasa a **Programada** y se envía el correo;
   - si la planta mueve una cita Programada, el cambio se ve de inmediato en la plataforma y la cita queda marcada **"Cambios sin notificar"** hasta que la planta vuelva a notificar.
8. **"Notificar agendamiento" es un botón de la planta**. Se registran la fecha de la última notificación y si hay cambios pendientes de notificar.
9. **El correo les llega a**:
   - quien creó la solicitud;
   - los usuarios activos del Generador con rol Logística;
   - los usuarios activos del Generador con rol Administrador;
   - el conductor asignado, si tiene correo.
10. **En la cadena** (Generador → Subgestor → sede del Gestor) programa el Gestor dueño de la sede. El Subgestor **ve la cita y también recibe el correo**. Esto reemplaza la decisión 14 de la spec 009, que permitía al Subgestor gestionar la cita.
11. **El manifiesto de descargue exige una cita Programada**, es decir, ya notificada.
12. **Citas existentes**: las Confirmadas pasan a Programadas, como ya notificadas. Las Propuestas y Contrapropuestas pasan a Borrador.
13. **Cancelar y notificar en un paso** (respuesta del usuario en el plan, R11): quitar una cita Programada la cancela y envía el correo de cancelación en el mismo paso. Si no hay destinatarios, no se cancela y el sistema avisa.
14. **Destinatarios del Subgestor en la cadena** (R4): sus usuarios activos con rol Logística, Administrador u Operaciones.
15. **El manifiesto exige que no haya cambios sin notificar** (2026-11-07): si la planta movió una cita Programada y no volvió a notificar, no se puede iniciar el manifiesto hasta notificar.
16. **El Generador de una solicitud de recolección** (el dueño de la sede de origen, 2026-11-07, revisión de seguridad B4) ve en solo lectura la solicitud de descargue y su cita Programada, igual que el lado que pide en autotransporte. El enlace del correo le funciona.
17. **Historial de las citas migradas** (2026-11-07, B3): cada cita Confirmada que se migra a Programada lleva una entrada "Migrada desde el flujo anterior (confirmada el …)", sin destinatarios ni autor. FR-022 se ajusta a esto.

## User Scenarios & Testing *(mandatory)*

### User Story 1 - La planta programa una solicitud arrastrándola al calendario (Priority: P1)

El coordinador de recepción abre el calendario de su sede. En un panel lateral ve las solicitudes de descargue de autotransporte Aprobadas que todavía no tienen cita, cada una con la fecha y hora en que el Generador quiere llegar. Arrastra una al calendario: nace una cita de 1 hora en Borrador, y la ajusta hasta la hora de fin estimada.

**Why this priority**: Es el objetivo de la funcionalidad: programar sin escribir fechas ni horas a mano.

**Independent Test**: Con una solicitud Aprobada sin cita, arrastrarla al calendario, ajustar su duración y comprobar que queda en Borrador con esas horas.

**Acceptance Scenarios**:

1. **Given** un usuario de la planta con permiso para gestionar citas, **When** abre el calendario, **Then** ve en el panel lateral las solicitudes de autotransporte Aprobadas de la sede seleccionada que no tienen cita. Cada una muestra su número, el Generador, la cantidad total, el vehículo y la **fecha y hora deseadas** del Generador, si las indicó.
2. **Given** una solicitud con fecha deseada, **When** la planta pasa el cursor por encima o la selecciona, **Then** el calendario resalta ese momento como referencia.
3. **Given** el panel, **When** arrastra una solicitud y la suelta en un día y una hora, **Then** se crea una cita en **Borrador** de 1 hora que empieza ahí, y la solicitud sale del panel.
4. **Given** la cita en Borrador, **When** la mueve o estira su borde, **Then** se guardan la nueva hora de inicio y la de fin, sin pedir confirmación.
5. **Given** una cita en Borrador, **When** el Generador abre el detalle de su solicitud, **Then** todavía no ve ninguna cita.

---

### User Story 2 - La planta notifica el agendamiento y el Generador recibe el correo (Priority: P1)

Cuando la planta tiene lista la cita, pulsa "Notificar agendamiento". La cita pasa a Programada y llega un correo de la plataforma a los destinatarios definidos. El correo dice el número de la solicitud, la sede receptora con su dirección, el día y las horas en hora local, y que cualquier desacuerdo se gestiona directamente con la planta.

**Why this priority**: Sin la notificación el Generador no se entera de la cita. Es el reemplazo de la confirmación.

**Independent Test**: Notificar una cita en Borrador y comprobar que pasa a Programada, que se envía un correo a cada destinatario con los datos correctos y que el Generador la ve en el detalle y en el calendario.

**Acceptance Scenarios**:

1. **Given** una cita en Borrador, **When** la planta pulsa "Notificar agendamiento", **Then** la cita pasa a **Programada**, se registran la fecha de notificación y quién notificó, y se encola un correo para cada destinatario (decisión 9), sin repetir direcciones.
2. **Given** la cita Programada, **When** el Generador abre el detalle o el calendario, **Then** ve el día y las horas en su hora local, la fecha de la última notificación y que, si no está de acuerdo, debe comunicarse con la planta. No ve ningún botón de proponer, contraproponer ni confirmar.
3. **Given** la cadena Generador → Subgestor → sede del Gestor, **When** el Gestor notifica, **Then** el Subgestor también recibe el correo y ve la cita en solo lectura.
4. **Given** una cita Programada, **When** la planta la mueve o la redimensiona, **Then** el Generador ve de inmediato la nueva hora y la planta ve la marca **"Cambios sin notificar"** en el evento y en el detalle.
5. **Given** una cita con cambios sin notificar, **When** la planta vuelve a notificar, **Then** se envía un correo nuevo indicando que la cita **cambió**, con la hora anterior y la nueva, y la marca desaparece.
6. **Given** una cita Programada sin cambios, **When** la planta vuelve a notificar, **Then** se reenvía el mismo agendamiento, porque reenviar está permitido.

---

### User Story 3 - El calendario reemplaza la agenda para todas las citas (Priority: P2)

El calendario muestra todas las citas de la sede seleccionada, de autotransporte y de recolección, diferenciadas por estado: Borrador, Programada y Programada con cambios sin notificar. Desde un evento se abre el detalle de la solicitud. Las citas de solicitudes de recolección se programan desde su detalle, con las mismas reglas.

**Why this priority**: Completa el reemplazo de la agenda en lista y unifica el modelo para las dos modalidades.

**Independent Test**: Con citas en los tres estados y de las dos modalidades, comprobar que aparecen en su día y hora local, con un estado distinguible, y que el detalle permite programar y notificar una solicitud de recolección.

**Acceptance Scenarios**:

1. **Given** citas en la sede, **When** la planta abre la vista de semana, mes, día o lista, **Then** las ve en hora local con color o etiqueta por estado.
2. **Given** varias sedes, **When** cambia la sede en el selector, **Then** el calendario y el panel muestran solo los de esa sede.
3. **Given** un evento, **When** lo selecciona, **Then** ve el número de la solicitud, el Generador, el estado, la fecha deseada del Generador y la última notificación, y tiene acceso al detalle y a "Notificar agendamiento".
4. **Given** una solicitud de recolección Aprobada sin cita, **When** la planta entra a su detalle, **Then** puede crear la cita con día y horas, moverla y notificarla, con las mismas reglas que en el calendario.
5. **Given** un usuario del lado que pide, **When** abre el calendario, **Then** solo ve las citas **Programadas** de sus solicitudes, sin panel y sin poder moverlas.

---

### Edge Cases

- **La planta quita una cita en Borrador**: se elimina y la solicitud vuelve al panel.
- **La planta quita una cita Programada**: pide confirmar "Cancelar y notificar". La cita queda **cancelada**, se envía el correo de cancelación en el mismo paso y la solicitud vuelve al panel (decisión 13).
- **Un movimiento falla** (validación, permiso o cambio concurrente): el evento vuelve a su lugar y se muestra el motivo. Si otra persona cambió la cita mientras tanto, el calendario se recarga.
- **Horarios no válidos**: no se puede crear ni mover una cita a una hora que ya pasó. Una franja dura entre 15 minutos y 24 horas.
- **Franja que cruza la medianoche**: el día de la cita es el día local en que empieza.
- **Destinatarios vacíos**: si no hay ningún destinatario con correo, "Notificar agendamiento" avisa que no hay a quién enviarlo y no cambia el estado.
- **Fallo del envío de correo**: no revierte la cita, que igual queda Programada. El fallo queda en el registro y la planta puede volver a notificar.
- **La solicitud deja de estar Aprobada o la eliminan**: su cita deja de mostrarse como vigente.
- **Personal de EcoLink**: escoge la organización y la sede, y puede operar como la planta.
- **Citas del flujo viejo**: se migran según la decisión 12, y nadie vuelve a ver botones de propuesta, contrapropuesta ni confirmación.

## Requirements *(mandatory)*

### Functional Requirements

**Modelo de la cita**

- **FR-001**: La cita de recepción MUST tener solo estos estados: **Borrador**, **Programada** y **Cancelada**. Además lleva una marca de "cambios sin notificar". Se eliminan la propuesta, la contrapropuesta y la confirmación (decisión 1).
- **FR-002**: Solo la organización dueña de la sede receptora MUST poder crear, mover, redimensionar, quitar y notificar la cita (decisiones 1 y 10).
- **FR-003**: El Generador y, en la cadena, el Subgestor MUST ver solo las citas Programadas o Canceladas de sus solicitudes, en solo lectura. Nunca ven las que están en Borrador.
- **FR-004**: Cada cambio de horario MUST guardar el horario anterior en el historial de la cita.
- **FR-005**: Al mover una cita Programada, el cambio MUST verse de inmediato y la cita MUST quedar marcada con "cambios sin notificar" (decisión 7).

**Calendario**

- **FR-006**: La pantalla "Agenda de Recepciones" MUST pasar a ser un calendario con vistas de día, semana, mes y lista, con la semana como vista inicial.
- **FR-007**: El calendario MUST tener un selector de sede. El personal de EcoLink escoge antes la organización.
- **FR-008**: Para la planta, un panel lateral MUST listar las solicitudes **de autotransporte** Aprobadas de la sede seleccionada que no tienen cita vigente. Cada una muestra su número, el Generador, la cantidad, el vehículo y la fecha y hora deseadas.
- **FR-009**: Soltar una solicitud del panel MUST crear una cita en Borrador de 1 hora. Mover o redimensionar la MUST actualizar, en saltos de 15 minutos, con una duración de 15 minutos a 24 horas.
- **FR-010**: El calendario MUST mostrar las citas de la sede seleccionada en el rango visible, de las dos modalidades, en hora local, diferenciando Borrador, Programada y Programada con cambios sin notificar. Las canceladas no se muestran.
- **FR-011**: Cada evento MUST permitir abrir el detalle de la solicitud y, para la planta, notificar el agendamiento y quitar la cita.

**Detalle de la solicitud**

- **FR-012**: Para la planta, el detalle MUST permitir crear, editar, quitar y notificar la cita con las mismas reglas que el calendario. Es la vía para las solicitudes de recolección (decisión 5).
- **FR-013**: Para el lado que pide, el detalle MUST mostrar la cita Programada (día, horas en hora local y última notificación) y un aviso de que cualquier desacuerdo se gestiona directamente con la planta. No tiene ninguna acción sobre la cita.

**Notificar agendamiento**

- **FR-014**: "Notificar agendamiento" MUST:
  - pasar la cita de Borrador a Programada, o limpiar la marca de cambios sin notificar;
  - registrar quién notificó y cuándo;
  - enviar el correo a los destinatarios de la decisión 9, más el Subgestor de la cadena (decisión 10), sin repetir direcciones.
- **FR-015**: El correo MUST incluir:
  - el número de la solicitud, el Generador y la sede receptora con su dirección;
  - el día y las horas en la zona horaria de la planta;
  - si es un cambio, el horario anterior;
  - si es una cancelación, que la cita se canceló;
  - el texto de que cualquier desacuerdo se gestiona con la planta.

  No debe incluir datos personales del conductor más allá de lo que la spec 009 ya muestra a otras organizaciones.
- **FR-016**: Si no hay ningún destinatario con correo, el sistema MUST avisarlo y no cambiar el estado.
- **FR-017**: Un fallo en el envío de un correo MUST NOT revertir la cita. El fallo MUST quedar registrado y la planta MUST poder reenviar.
- **FR-018**: Quitar una cita Programada MUST cancelarla y enviar la notificación de cancelación en el mismo paso. Si no hay destinatarios, MUST NOT cancelarla. La solicitud vuelve a estar sin cita vigente (decisión 13).

**Reglas generales y migración**

- **FR-019**: Las horas MUST mostrarse en la hora local y guardarse como el instante correcto. El día de la cita es el día local de inicio.
- **FR-020**: Si la cita cambió mientras tanto, el sistema MUST rechazar la acción, avisar y recargar.
- **FR-021**: El manifiesto de descargue MUST exigir una cita **Programada** (decisión 11).
- **FR-022**: Las citas existentes MUST migrarse según la decisión 12. Las vigentes Confirmadas quedan Programadas, con una notificación registrada en la fecha de su confirmación.
- **FR-023**: Cada acción sobre la cita (crear, mover, quitar, notificar) MUST quedar en la auditoría.
- **FR-024**: El Subgestor deja de tener acciones sobre la cita. La decisión 14 de la spec 009 queda reemplazada por la decisión 10.

### Key Entities *(include if feature involves data)*

- **Cita de recepción en planta** (ya existe, cambia):
  - estado: Borrador, Programada o Cancelada;
  - inicio y fin;
  - marca de cambios sin notificar;
  - última notificación (fecha y quién);
  - historial de horarios.
- **Notificación de agendamiento** (nueva): cada envío, con la fecha, quién lo hizo, el tipo (programada, cambio o cancelación), el horario notificado y los destinatarios, con el resultado de cada envío.
- **Solicitud de descargue** (ya existe): aporta la fecha y hora deseadas del Generador y los datos del correo.

## Success Criteria *(mandatory)*

### Measurable Outcomes

- **SC-001**: La planta programa y notifica una solicitud pendiente en menos de 45 segundos, sin escribir fechas ni horas.
- **SC-002**: El 100 % de los destinatarios definidos con correo recibe la notificación de cada envío, sin direcciones duplicadas.
- **SC-003**: El Generador ve en la plataforma la misma hora local que dice el correo.
- **SC-004**: Ninguna acción rechazada deja el calendario mostrando un horario distinto del guardado.
- **SC-005**: Después de la migración no queda ninguna cita en estado Propuesta o Contrapropuesta, y ningún usuario ve acciones de propuesta, contrapropuesta ni confirmación.

## Assumptions

- **Tier 2**: cambia el modelo de la cita (estados, migración de datos y operaciones de la API), agrega correo y toca autorización. Requiere revisión de `especialista-seguridad`.
- **Correo**: se reutilizan el mecanismo de correo y la cola existentes.
- **Idioma y hora del correo**: el correo va en español y en la zona horaria de la organización receptora.
- **Permisos**: se reutilizan los permisos existentes de citas de recepción (leer y gestionar).
- **Fuera de alcance**:
  - muelles;
  - control de capacidad o solapamiento;
  - notificaciones dentro de la plataforma, push o SMS;
  - la app móvil;
  - una respuesta del Generador dentro de la plataforma.
- **Trabajo previo que se aprovecha**: lo de la cita bilateral que ya se construyó y está en uso (zona horaria, bloqueo de fila y usuarios ocultos) se mantiene. La lógica de lados, propuesta, contrapropuesta y confirmación se retira.
