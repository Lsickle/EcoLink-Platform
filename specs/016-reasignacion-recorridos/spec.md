# Feature Specification: Reasignación rápida de recorridos y servicios

**Feature Branch**: `016-reasignacion-recorridos` (se trabaja sobre `main`, como en las specs 004–015)

**Created**: 2026-11-14

**Status**: Draft

**Input**: User description: "Spec 016 — Reasignación rápida de recorridos y servicios por ausencia del conductor/auxiliar o daño del vehículo", con las decisiones del usuario del 2026-11-14.

## Contexto

Estado verificado en el código el 2026-11-14:

- **Recorrido en Borrador o Confirmado** (spec 012): el editor completo permite cambiar conductor, auxiliar y vehículo, y mover recolecciones entre recorridos. Hay que abrir el editor y guardar el recorrido entero; no hay una acción rápida.
- **Recorrido En ruta**: no se puede editar nada. Si el conductor falta o el vehículo se daña, no hay forma de registrarlo en EcoLink.
- **Manifiestos de cargue** (specs 013 y 014): guardan el vehículo y el conductor en su contenido firmado e inmutable.
- **Solicitudes de Descargue** (specs 012 y 015): guardan el vehículo, el conductor y el auxiliar con que llegará el recorrido.
- **Tripulación** (spec 014): confirmar y poner en ruta exigen que el conductor y el auxiliar tengan una cuenta activa ligada a su ficha. Cada uno ve y ejecuta solo los recorridos donde está asignado, y firma a su propio nombre.

## Decisiones del usuario (2026-11-14, no reabrir)

1. **Alcance**: se puede reasignar antes de salir (acción rápida en Confirmado para cambiar tripulación o vehículo, o pasar servicios a otro recorrido) y también en plena ruta, para lo que falta por hacer.
2. **Vehículo dañado en plena ruta con carga a bordo**: se registra un **transbordo** al vehículo de reemplazo, con hora, placa nueva, conductor nuevo y motivo. Los manifiestos de cargue ya firmados **no se anulan**: el transbordo queda como un anexo trazable, y el descargue lo hace el vehículo nuevo.
3. **Cambio de conductor o auxiliar en plena ruta**: se permite con motivo y hora. Las marcas y firmas ya hechas quedan a nombre de quien las hizo; desde ese momento ejecuta y firma el nuevo, que debe tener una cuenta activa.
4. **Avisos**:
   - por correo a los Generadores afectados (cambio de vehículo, conductor, recorrido o fecha);
   - a las plantas, actualizando su Solicitud de Descargue;
   - a la tripulación que entra y a la que sale.

### Aclaraciones (2026-11-14)

5. **Manifiesto pendiente de firma al reasignar**: si al momento de un transbordo o de un cambio de conductor hay un manifiesto de cargue generado pero sin firmar, por el transportador lo firma Logística de forma remota, a su nombre (amplía la aclaración 32 de la spec 014, que solo lo permitía en reemplazos). El encargado del Generador puede firmar remoto desde su cuenta. El manifiesto conserva el vehículo con el que se recogió.
6. **Destino En ruta**: las recolecciones pendientes se pueden pasar a un recorrido en Borrador, Confirmado o En ruta de la organización; en uno En ruta se agregan como puntos pendientes al final.
7. **Acceso del que sale**: el conductor o auxiliar que sale conserva acceso de solo lectura a los puntos que ejecutó y a los manifiestos que firmó, con la ventana de 30 días de la spec 014; no puede ejecutar nada.
8. **Solicitud de Descargue al reasignar** (modifica D5 de la spec 012): un cambio de vehículo o tripulación, antes de salir o en plena ruta, mantiene la aprobación y la cita de la Solicitud de Descargue; solo actualiza sus datos y avisa a la planta. En un traspaso, las líneas se agregan o retiran sin anular la aprobación.

### Aclaraciones (2026-11-15, durante la implementación)

9. **Cuentas al reasignar**: se exige cuenta activa a toda la tripulación resultante, también a quien no cambia. Si alguien perdió su cuenta, Logística lo cambia o lo quita en la misma reasignación.
10. **Motivo del transbordo ante terceros**: el anexo de transbordo que ven el Generador (manifiesto de cargue) y la planta (MDE) muestra hora, placas y conductor nuevo, **sin el motivo**. El motivo solo lo ve el transportador (historia de tramos) y queda en la auditoría.
11. **Estado de la programación traspasada**: la programación sigue el estado del recorrido destino, incluso hacia atrás (CONF→BOR, EJEC→CONF, EJEC→BOR), con transiciones automáticas del workflow exclusivas del traspaso.
12. **Posición en destino Borrador o Confirmado**: la parada queda después de la última recolección y antes de los descargues finales. En Confirmado, sin descargue compatible → 422 `NO_PENDING_COMPATIBLE_UNLOAD`; en Borrador se acepta sin descargue. (Precisa la aclaración 6: "al final" significa al final de las recolecciones.)
13. **Solicitud de Descargue vacía en el origen**: si tras el traspaso queda sin líneas activas, se cancela, se libera su cita y se avisa a la planta.
14. **Fecha con franja propia**: una recolección con franja propia pactada solo se traspasa a un recorrido del mismo día; si el destino es de otro día → 422.
15. **Casos del traspaso**: lo usual es entre dos recorridos En ruta, pero se mantienen todos los casos de la aclaración 6 (origen CONF/EJEC; destino BOR/CONF/EJEC).
16. **Aviso al Generador con destino Borrador**: no se avisa al traspasar; recibe el aviso normal cuando el recorrido destino se confirme.
17. **Autor del cambio**: los avisos van a todos los destinatarios, incluido quien hizo el cambio.
18. **Firma remota tras un tramo**: cualquier tramo posterior a la generación (transbordo o cambio de tripulación, aunque sea solo del auxiliar) habilita la firma remota de Logística (se mantiene la aclaración 5; riesgo M2 de la revisión de seguridad aceptado). La firma registra en auditoría el tramo que la habilitó.
19. **Motivo y tripulación** (Ley 1581): el motivo de la reasignación solo lo ven Logística/Administrador del transportador y la auditoría. La tripulación (vigente o que salió) ve los tramos sin motivo y sus correos no lo llevan. El formulario advierte no escribir datos de salud.
20. **Alcance de la solo lectura de quien sale** (precisa la aclaración 7): sus paradas, los manifiestos de cargue que firmó y los MDE que firmó; nada más (ni comprobantes de recepciones ajenas, ni km/trazado del recorrido completo).
21. **Auxiliar en el aviso al Generador**: el aviso de reasignación incluye placa, conductor y auxiliar.
22. **Solicitud de Descargue cerrada en el destino**: si la UR de esa planta en el recorrido destino está Rechazada, Recibida o Cerrada (externa), el traspaso abre una Solicitud de Descargue nueva para la planta en ese recorrido (como un remanente); la cerrada no se toca.
23. **Recepciones visibles para quien sale**: ve en solo lectura toda recepción en la que participó (la que declaró o la que cerró), aunque la haya terminado la tripulación nueva.
24. **Líneas rechazadas al resincronizar**: si en un recorrido conviven una UR Rechazada y una abierta de la misma planta, la resincronización deja en la Rechazada sus líneas; la abierta solo lleva las recolecciones que no estaban en la Rechazada.
25. **Editor con Solicitud de Descargue cerrada** (extiende la 22 al editor): si al guardar o sincronizar un recorrido la única Solicitud de Descargue de una planta está Rechazada, Recibida o Cerrada, se abre una nueva para las recolecciones que no estén en la cerrada (aclaración 24).
26. **Datos de contexto para quien sale**: en su solo lectura conserva los nombres de la tripulación vigente y de los tramos (sin documento), el motivo de cancelación del recorrido y si es exclusivo.
27. **Quien sale sin nada propio**: si quien salió no ejecutó ninguna parada (marca o `executed_by`), ni firmó un manifiesto de cargue o un MDE, ni participó en una recepción, el recorrido deja de aparecerle (ni en "Mis recorridos" ni en el detalle).
28. **Un correo por Generador**: cada reasignación o traspaso envía un solo correo por Generador con la lista de sus servicios afectados; si además se canceló una cita por quedar vacía la solicitud, va mencionado en ese mismo correo.
29. **Aviso a la tripulación que sigue**: en un transbordo o cambio de tripulación, quien sigue asignado recibe un aviso del cambio de vehículo o de compañero.

## User Scenarios & Testing *(mandatory)*

### User Story 1 - Cambiar tripulación o vehículo antes de salir (Priority: P1)

El conductor asignado avisa que no puede trabajar hoy. Desde el recorrido Confirmado, Logística usa "Reasignar" y elige otro conductor, otro auxiliar u otro vehículo, sin abrir el editor completo. El recorrido sigue Confirmado, con la nueva tripulación lista para salir.

**Why this priority**: es el caso más frecuente (ausencia antes de salir) y hoy obliga a pasar por el editor completo.

**Independent Test**: en un recorrido Confirmado, cambiar el conductor por otro con cuenta activa y comprobar que el recorrido sigue Confirmado, que el conductor anterior deja de verlo, que el nuevo lo ve y que las Solicitudes de Descargue muestran al conductor nuevo.

**Acceptance Scenarios**:

1. **Given** un recorrido Confirmado, **When** Logística cambia el conductor por otro de su organización con cuenta activa, **Then** el recorrido sigue Confirmado con el conductor nuevo, y queda registrado quién lo cambió, cuándo y por qué.
2. **Given** un conductor o auxiliar sin cuenta activa ligada a su ficha, **When** se elige, **Then** el sistema lo rechaza indicando a quién le falta la cuenta (regla de la spec 014).
3. **Given** un vehículo de reemplazo, **When** se elige, **Then** se valida como al planificar (de la organización, activo, disponible), y si la carga programada supera su capacidad se avisa sin bloquear.
4. **Given** el cambio, **When** se guarda, **Then** las Solicitudes de Descargue del recorrido muestran el vehículo y la tripulación nuevos, y se envían los avisos de la decisión 4.
5. **Given** el conductor que sale, **When** entra a "Mis recorridos", **Then** ya no ve el recorrido; el que entra sí.

---

### User Story 2 - Pasar servicios a otro recorrido (Priority: P1)

El vehículo no alcanza o el conductor se ausenta y no hay reemplazo. Logística toma una o varias recolecciones pendientes de un recorrido y las pasa a otro recorrido de su organización, sin rehacerlos a mano.

**Why this priority**: permite repartir el trabajo cuando no hay reemplazo directo; es la otra mitad del pedido.

**Independent Test**: pasar una recolección pendiente de un recorrido Confirmado a otro recorrido en Borrador y comprobar que sale del primero, entra en el segundo con su descargue asignado, que los km y la capacidad se recalculan y que el Generador recibe el aviso.

**Acceptance Scenarios**:

1. **Given** un recorrido Confirmado o En ruta con recolecciones pendientes (sin llegada registrada), **When** Logística elige algunas y un recorrido destino (Borrador, Confirmado o En ruta), **Then** salen del origen y entran al destino, con su descargue reasignado según las reglas de planificación (planta del gestor del tratamiento, aclaración 16 de la spec 015).
2. **Given** una recolección con llegada registrada, resultado o manifiesto, **When** se intenta pasar, **Then** el sistema lo rechaza: ya se está ejecutando.
3. **Given** un recorrido destino de otra organización, cancelado o finalizado, **When** se elige, **Then** se rechaza.
4. **Given** el destino en otra fecha, **When** se pasa la recolección, **Then** se permite, y el aviso al Generador indica la nueva fecha.
5. **Given** el origen queda sin recolecciones pendientes, **When** se completa el traspaso, **Then** su estado sigue las reglas actuales (un Confirmado vacío no se cancela solo; uno En ruta sigue con sus descargues pendientes).

---

### User Story 3 - Transbordo por vehículo dañado en plena ruta (Priority: P1)

En plena ruta el vehículo se daña con residuos ya cargados. Llega un vehículo de reemplazo, con su conductor. Logística registra el transbordo: vehículo y conductor nuevos, hora y motivo. Lo cargado pasa al vehículo nuevo, que sigue con los puntos que faltan y hace los descargues.

**Why this priority**: sin esto, un daño en plena ruta deja el recorrido trabado en EcoLink y la carga sin trazabilidad.

**Independent Test**: en un recorrido En ruta con una recolección recogida y firmada y otra pendiente, registrar un transbordo. Comprobar que el manifiesto firmado no cambia y lleva el anexo del transbordo; que el conductor nuevo ejecuta la recolección pendiente y el descargue; que el manifiesto de la segunda recolección y el de descargue llevan el vehículo nuevo, y que el recorrido muestra el transbordo en su historia.

**Acceptance Scenarios**:

1. **Given** un recorrido En ruta, **When** Logística registra un transbordo con vehículo nuevo, conductor nuevo (con cuenta activa), auxiliar opcional, motivo y hora (la del servidor al registrar), **Then** el recorrido sigue En ruta con los recursos nuevos, y el transbordo queda registrado y no se puede borrar.
2. **Given** manifiestos de cargue ya firmados, **When** se registra el transbordo, **Then** no se anulan ni se modifican; el detalle de cada uno muestra el anexo "Transbordo: de placa A a placa B, el {fecha y hora}, motivo…".
3. **Given** puntos pendientes después del transbordo, **When** se ejecutan, **Then** los ejecuta la tripulación nueva y sus manifiestos llevan el vehículo y el conductor nuevos.
4. **Given** los descargues después del transbordo, **When** se registran, **Then** los hace el vehículo nuevo: la Solicitud de Descargue y el manifiesto de descargue muestran el vehículo y la tripulación nuevos, y mencionan el transbordo.
5. **Given** el transbordo, **When** se consulta el recorrido, **Then** su historia muestra cada tramo con su vehículo y tripulación (antes y después del transbordo).

---

### User Story 4 - Cambiar conductor o auxiliar en plena ruta (Priority: P2)

El conductor se enferma en plena ruta, pero el vehículo sigue bien. Logística cambia el conductor (o el auxiliar) con motivo. Lo hecho antes queda a nombre del anterior; desde ese momento ejecuta y firma el nuevo.

**Why this priority**: menos frecuente que la ausencia antes de salir, y el vehículo sigue igual.

**Independent Test**: en un recorrido En ruta con una llegada registrada por el conductor A, cambiar a B. Comprobar que la marca sigue a nombre de A, que B registra las siguientes marcas y firma los manifiestos siguientes, y que A deja de ver el recorrido.

**Acceptance Scenarios**:

1. **Given** un recorrido En ruta, **When** Logística cambia el conductor o el auxiliar con motivo, **Then** queda registrado con la hora del servidor; las marcas, firmas y manifiestos anteriores no cambian.
2. **Given** el cambio, **When** el nuevo registra llegadas, salidas o firmas, **Then** quedan a su nombre.
3. **Given** el nuevo sin cuenta activa, **When** se elige, **Then** se rechaza.

---

### User Story 5 - Avisos de la reasignación (Priority: P2)

Cada reasignación avisa a quien le afecta: al Generador cuyo servicio cambia, a la planta que recibirá y a la tripulación que entra y sale.

**Why this priority**: evita que el Generador espere otro vehículo o que la planta no reconozca la placa; no bloquea la operación.

**Independent Test**: hacer un cambio de vehículo y un traspaso de servicio a otra fecha y comprobar los correos en Mailpit y la Solicitud de Descargue actualizada.

**Acceptance Scenarios**:

1. **Given** un cambio de vehículo, conductor, recorrido o fecha que afecta un servicio, **When** se guarda, **Then** el Generador de ese servicio recibe un correo con lo que cambió (sin datos que no deba ver: planta en cadena o delegada, D9/D10).
2. **Given** un cambio de vehículo o tripulación, **When** se guarda, **Then** la Solicitud de Descargue de cada planta del recorrido queda con los datos nuevos y la planta recibe un aviso.
3. **Given** un cambio de tripulación, **When** se guarda, **Then** el que entra recibe aviso de su asignación y el que sale, aviso de que ya no está asignado.

---

### Edge Cases

- **Manifiesto generado pero sin firmar al momento del transbordo o del cambio de conductor**: lo firma Logística de forma remota por el transportador (aclaración 5).
- **Pasar recolecciones a un recorrido que ya está En ruta**: se permite; se agregan como puntos pendientes al final (aclaración 6).
- **Conductor que sale y lo que ya hizo**: conserva solo lectura de lo suyo (aclaración 7).
- **Recepción de descargue abierta o declarada al momento del transbordo** (spec 015): la recepción ya declarada sigue; el peso y las firmas siguientes los hace la tripulación nueva.
- **Vehículo de reemplazo ya asignado a otro recorrido ese día**: se avisa del conflicto como al planificar; no se bloquea si el planificador ya lo permite hoy.
- **Capacidad del vehículo de reemplazo menor que lo cargado**: se avisa, sin bloquear.
- **Varios transbordos en el mismo recorrido**: se permiten; cada uno abre un tramo nuevo.
- **Recorrido Borrador**: no necesita acción rápida; el editor completo ya lo resuelve.
- **Flujos en cadena y delegada**: lo hace la organización que programa el recorrido (el Subgestor), con sus recursos; los avisos respetan D9/D10.

## Requirements *(mandatory)*

### Functional Requirements

**Antes de salir**

- **FR-001**: Logística (ADMINISTRADOR o LOGÍSTICA del transportador) DEBE poder cambiar conductor, auxiliar o vehículo de un recorrido Confirmado con una acción rápida, con motivo opcional, sin abrir el editor completo.
- **FR-002**: El cambio DEBE aplicar las mismas validaciones que la planificación: recursos de la organización y activos, cuenta activa de la tripulación (spec 014) y advertencia de capacidad.

**Pasar servicios**

- **FR-003**: Logística DEBE poder pasar una o varias recolecciones pendientes (sin llegada, resultado ni manifiesto) de un recorrido Confirmado o En ruta a otro recorrido de su organización, con motivo.
- **FR-004**: El traspaso DEBE reasignar el descargue de cada recolección en el recorrido destino con las reglas de planificación vigentes, y recalcular km y capacidad de los dos recorridos.
- **FR-005**: Las Solicitudes de Descargue de los dos recorridos DEBEN actualizarse (líneas que salen y entran), conservando su estado cuando corresponda.

**En plena ruta**

- **FR-006**: Logística DEBE poder registrar un transbordo en un recorrido En ruta: vehículo nuevo, conductor nuevo, auxiliar opcional y motivo obligatorio. La hora es la del servidor.
- **FR-007**: El transbordo NO DEBE anular ni modificar manifiestos de cargue firmados. Cada manifiesto firmado antes del transbordo DEBE mostrar el anexo del transbordo en su detalle.
- **FR-008**: Después del transbordo, los puntos pendientes, los manifiestos nuevos, las recepciones de descargue y el manifiesto de descargue DEBEN usar el vehículo y la tripulación nuevos.
- **FR-009**: Logística DEBE poder cambiar conductor o auxiliar de un recorrido En ruta, con motivo obligatorio, sin cambiar el vehículo.
- **FR-010**: Las marcas, firmas y manifiestos anteriores a un cambio DEBEN quedar a nombre de quien los hizo.
- **FR-011**: Cada transbordo y cada cambio de tripulación DEBE quedar como un registro inmutable del recorrido (tramo), con quién lo registró, cuándo, el antes y el después, y el motivo.

**Acceso de la tripulación**

- **FR-012**: El conductor o auxiliar que entra DEBE ver y ejecutar el recorrido desde ese momento. El que sale DEBE dejar de ejecutarlo y conservar solo lectura de los puntos que ejecutó y de los manifiestos que firmó, dentro de la ventana de 30 días (aclaración 7).
- **FR-012a**: Un manifiesto de cargue generado y sin firmar al momento de un transbordo o de un cambio de conductor DEBE poder firmarse por el transportador de forma remota por Logística (aclaración 5).
- **FR-012b**: El recorrido destino de un traspaso PUEDE estar en Borrador, Confirmado o En ruta; en uno En ruta las recolecciones entran como puntos pendientes al final (aclaración 6).

**Avisos**

- **FR-013**: Cada reasignación DEBE enviar correo a los Generadores de los servicios afectados (cambio de vehículo, conductor, recorrido o fecha), respetando D9/D10.
- **FR-014**: Cada cambio de vehículo o tripulación DEBE actualizar la Solicitud de Descargue de cada planta del recorrido y avisar a la planta.
- **FR-015**: Cada cambio de tripulación DEBE avisar al que entra y al que sale.

**Trazabilidad**

- **FR-016**: Toda reasignación DEBE quedar en la auditoría del recorrido (RN-100).

### Key Entities

- **Tramo del recorrido**: período del recorrido con un vehículo y una tripulación. El primer tramo empieza al salir; un transbordo o un cambio de tripulación abre uno nuevo. Guarda vehículo, conductor, auxiliar, desde cuándo, quién lo registró y el motivo.
- **Transbordo**: tramo nuevo que cambia el vehículo en plena ruta, con la carga a bordo pasando al vehículo nuevo.
- **Traspaso de servicio**: el paso de una recolección pendiente de un recorrido a otro, con motivo.

## Success Criteria *(mandatory)*

### Measurable Outcomes

- **SC-001**: Cambiar el conductor de un recorrido Confirmado toma menos de 1 minuto, sin abrir el editor completo.
- **SC-002**: Un recorrido con el vehículo dañado en plena ruta se puede continuar en EcoLink y terminar con todos sus puntos y descargues registrados.
- **SC-003**: El 100 % de los manifiestos firmados antes de un transbordo quedan iguales (misma huella) y muestran el anexo del transbordo.
- **SC-004**: El 100 % de las reasignaciones generan los avisos de la decisión 4 y quedan en la historia del recorrido.

## Assumptions

- Solo reasigna Logística (ADMINISTRADOR o LOGÍSTICA del transportador). El personal de EcoLink puede actuar, como en la 014 (aclaración 26), y queda trazado.
- El conductor o el auxiliar no reasignan; avisan a Logística por fuera de la plataforma.
- No se registra la ubicación del transbordo ni fotos en esta spec.
- Los manifiestos de cargue anteriores al transbordo conservan el vehículo y el conductor originales en su contenido y su PDF firmado no cambia. El anexo del transbordo se muestra en el detalle del manifiesto y en el del recorrido, no dentro del PDF.
