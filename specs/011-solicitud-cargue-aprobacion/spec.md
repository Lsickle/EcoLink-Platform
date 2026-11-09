# Feature Specification: Condiciones y aprobación de la Solicitud de Cargue (directa y por Subgestor)

**Feature Branch**: `011-solicitud-cargue-aprobacion`

**Created**: 2026-11-08

**Status**: Draft

**Input**: User description: "Solicitudes de Cargue (antes 'Solicitudes de Servicio'): condiciones y aprobación para los dos flujos, Generador→Gestor directo y Generador→Subgestor→Gestor, alineado con la solicitud de descargue (spec 009)."

## Contexto

Verificación hecha el 2026-11-08 sobre el código. Hoy:

- **Qué es**: en la Solicitud de Cargue el Generador le pide a un Gestor, directamente o a través de un Subgestor, que recoja sus residuos. Después de aprobada, el Gestor la agenda en Programación de Recolección.
- **Destinatario**: el Generador escoge entre sus Gestores y Subgestores con vínculo activo. Solo puede incluir residuos Aprobados con evaluación técnica completa atribuible a ese destinatario (spec 008), no excluidos de la sede de origen (spec 005).
- **Decisión por residuo**: cada residuo se acepta o rechaza por separado. Un residuo rechazado deja toda la solicitud Rechazada; todos aceptados la dejan Aprobada.
- **Cadena con Subgestor**: no hay orden. El Subgestor **o** el Gestor pueden decidir cada residuo por su cuenta, y el Gestor ve la solicitud desde el envío.
- **Cartera**: el bloqueo se revisa contra el Gestor que evaluó cada residuo, no contra el destinatario escogido.
- **Huecos encontrados**:
  - Al enviar no se vuelve a validar el vínculo, la cartera, el tratamiento ni el residuo; solo las exclusiones por sede.
  - Al decidir no se revisa si los vínculos siguen activos ni el estado de la solicitud: se puede aprobar un residuo de una solicitud en Borrador y volver a rechazar uno ya aceptado.
  - La cantidad acepta 0 y la fecha deseada acepta fechas pasadas.
  - No hay protección contra dos personas decidiendo a la vez.
- **Referencia**: la solicitud de descargue (spec 009) ya resuelve la mayoría de esto: aprobación en dos pasos en la cadena, cartera contra el destinatario, revalidación completa al enviar y al decidir, y aviso de conflicto si otra persona decidió primero.

## Decisiones del usuario (2026-11-08)

1. **Dos pasos en la cadena**: si el destinatario es un Subgestor, decide primero el Subgestor; si aprueba, pasa al Gestor, que da la aprobación final. Si el destinatario es un Gestor, decide solo él en un paso.
2. **Decisión sobre la solicitud completa**: se aprueba o se rechaza toda la solicitud con un solo motivo de rechazo. Desaparece la decisión por residuo.
3. **Cartera solo contra el destinatario escogido** (Subgestor o Gestor), como en descargue. El destinatario bloqueado aparece marcado en la lista de destinatarios.
4. **El Gestor no ve la solicitud de la cadena hasta que el Subgestor la aprueba**: ni en su lista, ni en el detalle, ni por correo.
5. **Endurecer los dos flujos igual que descargue** (propuesto y no objetado): revalidar al enviar y al decidir, impedir decidir lo que no está pendiente de esa organización, avisar del conflicto si otra persona decidió primero, cantidad mayor que cero y fecha deseada futura.

Ampliación del usuario (2026-11-08, mismo día):

6. **Quién decide**: en cada organización (el Gestor en el flujo directo; el Subgestor y después el Gestor en la cadena) deciden los roles **Administrador** y **Operaciones**. El rol **Técnico Ambiental** conserva también la decisión, como hoy.
7. **Servicio exclusivo**: al crear la solicitud, el Generador puede pedir que el servicio sea exclusivo: el vehículo no lleva residuos de ningún otro generador ni organización y, tras el cargue, va directo a la planta donde se descarga.
8. **Alcance dividido en tres specs**: esta (011) cubre la aprobación y la opción de servicio exclusivo. La programación de la recolección va en la **spec 012** y el manifiesto de cargue en PDF en la **spec 013** (ver "Decisiones para las specs 012 y 013").

Decisiones del usuario (2026-11-09), sobre los puntos abiertos de la implementación:

9. **Evaluación delegada, un solo paso**: si TODOS los residuos de la solicitud se evaluaron por delegación del Subgestor destinatario (el Subgestor registró la evaluación a nombre de un Gestor de referencia), basta la aprobación del Subgestor: la solicitud pasa directo a Aprobada. No se avisa al Gestor ni se exige el vínculo Subgestor↔Gestor para enviar o aprobar, y el Gestor de referencia no ve la solicitud. Si al menos un residuo no es delegado (reenviado), siguen los dos pasos y el Gestor decide la solicitud completa.
10. **El Generador no percibe el paso intermedio**: no recibe correo cuando aprueba el Subgestor; recibe un único correo, el de la decisión final, a nombre del Subgestor (su contraparte). En pantallas y API, una solicitud "Aprobada por el Subgestor" se le muestra como "En revisión" (y así se filtra), sin quién aprobó el primer paso ni la marca de dos pasos; un rechazo se le muestra como de un solo paso. Puede seguir cancelándola. El Subgestor, el Gestor y el personal de EcoLink ven el estado real. Se mantiene la máscara de la spec 006 (no recibe el usuario ni el id del Gestor).

## Decisiones para las specs 012 y 013 (fuera del alcance de esta)

Registradas aquí para no perderlas; se detallan en su propia spec.

- **Quién programa la recolección** (spec 012): después de la aprobación final, la programa en el calendario el personal con rol **Logística** o **Administrador**:
  - en el flujo directo, del **Gestor**, con sus vehículos, conductores y auxiliares;
  - en la cadena, del **Subgestor**, con sus propios vehículos, conductores y auxiliares. El Gestor no programa, pero **ve la programación en solo lectura** para preparar la recepción.
- **Recorrido** (spec 012): el conductor puede hacer varias recolecciones el mismo día antes de descargar, o ir directo a la planta del Gestor o del Subgestor, según dónde se descargue.
- **Servicio exclusivo** (spec 012): el vehículo se programa solo para ese Generador, sin otras recolecciones, y va directo de la recolección a la planta de descargue.
- **Manifiesto de cargue** (spec 013): al recoger, se genera un PDF con los residuos cargados y sus cantidades, la fecha y los demás datos. El encargado del Generador lo firma en señal de aceptación y recibe una copia del PDF firmado, entregada o por correo.
- **Después**: el descargue genera el manifiesto de descargue (ya existe); la conciliación y los procesos siguientes se verán más adelante.

Diseño de la programación acordado el 2026-11-08 (para la spec 012; prototipo navegable publicado como artifact "Planificador de Recorridos"):

- **Recorrido**: un vehículo, con conductor y auxiliar, sale de un **punto de partida** (base) y hace recolecciones en orden y descargues en una o varias plantas. Un vehículo puede tener **varios recorridos el mismo día**. Debe escalar a decenas de recolecciones por recorrido.
- **Pantalla en dos niveles**: tablero del día (un carril por vehículo, recorridos como bloques con paradas, km y barras de capacidad) y editor del recorrido (punto de partida, paradas en orden con km del tramo y acumulados, carga a bordo por parada, mapa, agregar solicitudes en lote por zona).
- **Capacidad en peso y volumen**: el vehículo tiene capacidad en kg y en m³ (hoy solo kg) y cada residuo de la solicitud, peso y volumen estimados. La carga sube en cada recolección y baja en cada descargue.
- **Kilómetros reales**: coordenadas de sedes y bases (confirmadas con un pin) y un servicio de rutas por carretera; en el plan se comparan opciones (costo y datos enviados) antes de elegir.
- **Sugerir orden**: el sistema propone la secuencia más corta desde la base; Logística la acepta o la cambia.
- **Descargue**: un manifiesto de descargue **por planta** visitada, con todo lo que se baja allí.
- **Sin mezclar organizaciones**: cada Gestor o Subgestor arma recorridos solo con las solicitudes que le toca programar, con sus propios vehículos.

## User Scenarios & Testing *(mandatory)*

### User Story 1 - El Gestor aprueba o rechaza completa una solicitud directa (Priority: P1)

Un Generador envía una Solicitud de Cargue a un Gestor vinculado. El Gestor la abre y, en vez de decidir residuo por residuo, pulsa "Aprobar solicitud" o "Rechazar solicitud" (con motivo obligatorio). Si aprueba, la solicitud y todos sus residuos quedan Aprobados y disponibles para Programación de Recolección. Si rechaza, el Generador ve el motivo, puede reabrirla, corregirla y volver a enviarla.

**Why this priority**: Es el flujo más común y el que cambia de forma (de por residuo a solicitud completa).

**Independent Test**: Con un Generador vinculado a un Gestor y un residuo aprobado para él, enviar una solicitud, aprobarla como Gestor y comprobar que queda Aprobada y que sus residuos se pueden agendar en Programación de Recolección.

**Acceptance Scenarios**:

1. **Given** una solicitud Enviada a un Gestor, **When** el Gestor la aprueba, **Then** la solicitud queda Aprobada, todos sus residuos quedan aceptados y el Generador recibe un correo de aprobación.
2. **Given** una solicitud Enviada a un Gestor, **When** el Gestor la rechaza sin motivo, **Then** el sistema no lo permite y pide el motivo.
3. **Given** una solicitud Enviada a un Gestor, **When** el Gestor la rechaza con motivo, **Then** la solicitud queda Rechazada, el Generador ve el motivo en el detalle y recibe un correo con él.
4. **Given** una solicitud Rechazada, **When** el Generador la reabre, la corrige y la vuelve a enviar, **Then** queda otra vez pendiente del Gestor, sin decisión previa y con el historial conservado.
5. **Given** una solicitud Aprobada, **When** alguien intenta aprobarla o rechazarla otra vez, **Then** el sistema no lo permite.
6. **Given** una solicitud en Borrador, **When** el Gestor intenta decidirla, **Then** el sistema no lo permite (no la ve).

---

### User Story 2 - En la cadena aprueba primero el Subgestor y después el Gestor (Priority: P1)

Un Generador envía una Solicitud de Cargue a un Subgestor. Solo el Subgestor la ve y decide. Si la rechaza, termina ahí y el Generador ve el motivo. Si la aprueba, la solicitud queda "Aprobada por el Subgestor" y recién entonces aparece para el Gestor que trata los residuos, que recibe un correo y da la aprobación final o la rechaza.

**Why this priority**: Es el cambio de fondo pedido para el flujo con Subgestor: orden y responsabilidad claros en vez de que cualquiera de los dos decida.

**Independent Test**: Con un Generador vinculado a un Subgestor que trabaja en cadena con un Gestor, enviar una solicitud; comprobar que el Gestor no la ve; aprobarla como Subgestor; comprobar que el Gestor ya la ve y recibe correo; aprobarla como Gestor y comprobar que queda Aprobada.

**Acceptance Scenarios**:

1. **Given** una solicitud Enviada a un Subgestor, **When** el Gestor de la cadena consulta su lista o abre el detalle, **Then** no la ve y no ha recibido correo.
2. **Given** una solicitud Enviada a un Subgestor, **When** el Gestor intenta decidirla, **Then** el sistema no lo permite.
3. **Given** una solicitud Enviada a un Subgestor, **When** el Subgestor la aprueba, **Then** queda "Aprobada por el Subgestor", el Gestor la ve y recibe un correo, y el Generador la sigue viendo "En revisión", sin correo (decisión 10).
4. **Given** una solicitud Aprobada por el Subgestor, **When** el Subgestor intenta decidirla otra vez, **Then** el sistema no lo permite.
5. **Given** una solicitud Aprobada por el Subgestor, **When** el Gestor la aprueba, **Then** queda Aprobada y el Generador y el Subgestor reciben correo.
6. **Given** una solicitud Aprobada por el Subgestor, **When** el Gestor la rechaza con motivo, **Then** queda Rechazada y el Generador y el Subgestor ven el motivo y reciben correo.
7. **Given** una solicitud Enviada a un Subgestor, **When** el Subgestor la rechaza con motivo, **Then** queda Rechazada, el Generador recibe correo y el Gestor nunca la llega a ver.
8. **Given** una solicitud rechazada en cualquiera de los dos pasos, **When** el Generador la reabre y la reenvía, **Then** vuelve a empezar por el Subgestor.

---

### User Story 3 - La cartera se revisa contra el destinatario escogido (Priority: P2)

Al crear una Solicitud de Cargue, el Generador ve marcados los destinatarios con los que tiene bloqueo de cartera y no puede crear ni enviar una solicitud para ellos. Un bloqueo con el Gestor de la cadena no impide pedirle al Subgestor.

**Why this priority**: Corrige una regla que hoy se aplica contra la organización equivocada; es una condición de negocio, no solo técnica.

**Independent Test**: Bloquear la cartera entre un Generador y un Subgestor; comprobar que el Subgestor aparece marcado en la lista y que no se puede crear ni enviar la solicitud; quitar el bloqueo y comprobar que sí.

**Acceptance Scenarios**:

1. **Given** un bloqueo de cartera entre el Generador y un destinatario, **When** el Generador abre la lista de destinatarios, **Then** ese destinatario aparece marcado como bloqueado por cartera.
2. **Given** ese bloqueo, **When** el Generador intenta crear o enviar una solicitud a ese destinatario, **Then** el sistema no lo permite y explica el motivo.
3. **Given** un bloqueo de cartera entre el Generador y el Gestor de una cadena, pero no con el Subgestor, **When** el Generador envía la solicitud al Subgestor, **Then** el sistema lo permite.
4. **Given** una solicitud en Borrador creada sin bloqueo, **When** aparece un bloqueo con su destinatario antes de enviarla, **Then** el envío se rechaza.

---

### User Story 4 - Las condiciones se revalidan al enviar y al decidir (Priority: P2)

Entre que el Generador guarda la solicitud y la envía, o entre el envío y la decisión, las condiciones pueden cambiar (se inactiva un vínculo, se revoca un tratamiento, se excluye un residuo de la sede). El sistema vuelve a comprobarlas antes de enviar y antes de cada aprobación, y explica qué falló.

**Why this priority**: Evita aprobar cargas que ya no cumplen las reglas; hoy pasan sin revisión.

**Independent Test**: Crear una solicitud en Borrador, inactivar el tratamiento de uno de sus residuos e intentar enviarla; comprobar que se rechaza con un mensaje que nombra el residuo.

**Acceptance Scenarios**:

1. **Given** una solicitud en Borrador, **When** el Generador la envía y uno de sus residuos ya no tiene tratamiento aprobado y técnicamente completo para el destinatario, o el residuo ya no está Aprobado, o quedó excluido de la sede, **Then** el envío se rechaza y el mensaje nombra el residuo y el motivo.
2. **Given** una solicitud en Borrador, **When** el Generador la envía y el vínculo con el destinatario ya no está activo, **Then** el envío se rechaza.
3. **Given** una solicitud en Borrador con un residuo de cantidad 0, sin unidad, o con una unidad inactiva, **When** el Generador la envía, **Then** el envío se rechaza.
4. **Given** una solicitud en Borrador con fecha deseada de recolección en el pasado, **When** el Generador la envía, **Then** el envío se rechaza.
5. **Given** una solicitud pendiente, **When** el vínculo Generador↔destinatario o, en la cadena, Subgestor↔Gestor deja de estar activo y alguien intenta aprobarla, **Then** la aprobación se rechaza con un mensaje que lo explica (el rechazo sigue permitido).
6. **Given** dos usuarios de la organización que decide con la misma solicitud abierta, **When** el primero la decide y el segundo intenta decidirla después, **Then** el segundo recibe un aviso de que la solicitud cambió y ve la versión actual.

---

### User Story 5 - Pantallas acordes al nuevo flujo (Priority: P3)

El detalle de la Solicitud de Cargue muestra el paso en el que está ("Pendiente del Subgestor", "Pendiente de la aprobación final del Gestor"), las acciones "Aprobar solicitud" y "Rechazar solicitud" solo a quien le toca decidir, el motivo de rechazo y quién decidió en cada paso. Desaparecen los botones de aprobar y rechazar por residuo.

**Why this priority**: Es la cara visible del cambio; depende de las historias anteriores.

**Independent Test**: Recorrer el flujo de la cadena con tres usuarios (Generador, Subgestor, Gestor) y comprobar en cada paso qué ve y qué puede hacer cada uno.

**Acceptance Scenarios**:

1. **Given** una solicitud pendiente del Subgestor, **When** la abre el Subgestor, **Then** ve "Aprobar solicitud" y "Rechazar solicitud"; **When** la abre el Generador, **Then** ve "En revisión" y ninguna acción de decisión (decisión 10: igual en el paso del Gestor).
2. **Given** una solicitud Aprobada por el Subgestor, **When** la abre el Gestor, **Then** ve las acciones de decisión y quién la aprobó en el paso anterior.
3. **Given** una solicitud Rechazada, **When** la abre cualquiera de las organizaciones que participaron, **Then** ve el motivo, quién la rechazó y en qué paso.
4. **Given** el detalle de cualquier solicitud, **Then** no aparecen acciones de aprobar o rechazar por residuo.

---

### User Story 6 - El Generador pide servicio exclusivo (Priority: P3)

Al crear la Solicitud de Cargue, el Generador marca "Servicio exclusivo" si quiere que el vehículo no lleve residuos de nadie más. La marca se ve en la lista, en el detalle y en el resumen, y la ven el destinatario y, cuando le llega, el Gestor, para tenerla en cuenta al aprobar y al programar.

**Why this priority**: Es una condición del servicio que se pide al crear la solicitud; su efecto en la programación llega con la spec 012.

**Independent Test**: Crear una solicitud con "Servicio exclusivo", enviarla y comprobar que el destinatario lo ve en el detalle y en la lista.

**Acceptance Scenarios**:

1. **Given** el asistente de nueva Solicitud de Cargue, **When** el Generador marca "Servicio exclusivo" y guarda, **Then** la solicitud queda con esa condición y se ve en el resumen y en el detalle.
2. **Given** una solicitud en Borrador, **When** el Generador cambia la opción, **Then** se guarda el cambio; **Given** una solicitud ya enviada, **Then** la opción no se puede cambiar.
3. **Given** una solicitud con servicio exclusivo, **When** la ven el destinatario o el Gestor (cuando ya le llegó), **Then** ven la marca "Servicio exclusivo" en la lista y en el detalle.
4. **Given** una solicitud con servicio exclusivo, **When** se envían los correos de envío y de decisión, **Then** indican que el servicio es exclusivo.

### Edge Cases

- **Solicitudes en curso al publicar el cambio**: una solicitud Enviada o En revisión con decisiones parciales por residuo queda pendiente del paso que corresponde según su destinatario (Subgestor o Gestor) y sus residuos vuelven a "pendiente". Las Aprobadas, Rechazadas, Canceladas y en Borrador no cambian.
- **Rechazo en cadena**: si el Gestor rechaza después de que el Subgestor aprobó, la solicitud queda Rechazada; al reabrirla se pierde también la aprobación del Subgestor.
- **Cancelación**: el Generador puede seguir cancelando la solicitud mientras no esté en un estado final, también cuando está pendiente del Gestor. El Subgestor y el Gestor (si ya la veía) ven que se canceló.
- **Destinatario Gestor que también trabaja con Subgestores**: si el Generador escoge directamente al Gestor, es flujo directo aunque ese Gestor tenga Subgestores.
- **Residuos con Gestores distintos**: se mantiene la regla actual: todos los residuos de una solicitud deben ir al mismo destinatario y al mismo Gestor; si no, la solicitud no se puede crear.
- **Personal de EcoLink**: puede ver todas las solicitudes y, como hoy, decidir cualquier paso (soporte). Su decisión queda registrada con su usuario y el paso (corregido en el plan, 2026-11-08: la versión anterior de esta línea decía que no decidía, lo que no es el comportamiento actual).
- **Programación de Recolección**: solo puede agendar residuos de solicitudes Aprobadas (aprobación final). Una solicitud Aprobada por el Subgestor todavía no se puede agendar.

## Requirements *(mandatory)*

### Functional Requirements

**Flujo de aprobación**

- **FR-001**: La decisión de una Solicitud de Cargue MUST ser sobre la solicitud completa: aprobar o rechazar. El sistema MUST dejar de ofrecer la decisión por residuo.
- **FR-002**: Rechazar MUST exigir un motivo. El motivo MUST quedar guardado en la solicitud y visible para el Generador y para las organizaciones que participaron.
- **FR-003**: Si el destinatario es un Gestor, la solicitud MUST tener un solo paso: la decide el Gestor.
- **FR-004**: Si el destinatario es un Subgestor, la solicitud MUST tener dos pasos: primero la decide el Subgestor; si la aprueba, queda en un estado intermedio "Aprobada por el Subgestor" y la decide el Gestor que trata los residuos. Excepción (decisión 9): si todos los residuos se evaluaron por delegación de ese Subgestor, un solo paso, que decide el Subgestor.
- **FR-005**: Aprobar en el último paso MUST dejar la solicitud Aprobada y todos sus residuos aceptados.
- **FR-006**: Rechazar en cualquier paso MUST dejar la solicitud Rechazada.
- **FR-007**: Solo la organización a la que le toca el paso actual MUST poder decidir, con un usuario de rol Administrador, Operaciones o Técnico Ambiental de esa organización. Ninguna organización MUST poder decidir una solicitud en Borrador, Aprobada, Rechazada o Cancelada, ni decidir dos veces el mismo paso.
- **FR-008**: Cada decisión MUST quedar en el historial de la solicitud con la organización, el usuario, el paso, la fecha y, si es rechazo, el motivo.
- **FR-009**: Reabrir una solicitud Rechazada MUST seguir permitido para el Generador. Al reabrirla MUST perder las decisiones anteriores (incluida la aprobación del Subgestor) y, al reenviarla, empezar por el primer paso.
- **FR-010**: Si dos usuarios intentan decidir la misma solicitud a la vez, solo la primera decisión MUST aplicarse; el segundo MUST recibir un aviso de que la solicitud cambió.

**Visibilidad**

- **FR-011**: En la cadena, el Gestor MUST NOT ver la solicitud (lista, detalle, búsqueda, correos) mientras esté pendiente del Subgestor o si el Subgestor la rechazó.
- **FR-012**: Desde que el Subgestor la aprueba, el Gestor MUST verla y conservar el acceso aunque después se rechace o se cancele.
- **FR-013**: Las reglas actuales sobre lo que el Generador ve del Gestor detrás de su Subgestor (spec 006) MUST NOT cambiar. Además (decisión 10), el Generador MUST ver una solicitud "Aprobada por el Subgestor" como "En revisión" (lista, detalle y filtro), sin `intermediary_decided_*` ni la marca de dos pasos.

**Condiciones al crear y al enviar**

- **FR-014**: El bloqueo de cartera MUST revisarse contra el destinatario escogido (Subgestor o Gestor), y MUST dejar de revisarse contra el Gestor que evaluó cada residuo.
- **FR-015**: La lista de destinatarios MUST marcar los que tienen bloqueo de cartera con el Generador. El sistema MUST impedir crear o enviar una solicitud a un destinatario bloqueado.
- **FR-016**: Al enviar, el sistema MUST volver a comprobar:
  - que el vínculo Generador↔destinatario sigue activo (y, en la cadena, el vínculo Subgestor↔Gestor);
  - que no hay bloqueo de cartera con el destinatario;
  - que la sede de origen sigue siendo del Generador;
  - que cada residuo sigue Aprobado, no está borrado ni excluido de la sede, y tiene un tratamiento aprobado, activo y técnicamente completo atribuible al destinatario;
  - que cada residuo tiene una cantidad mayor que cero y una unidad activa;
  - que la fecha deseada de recolección, si se indicó, no está en el pasado.
- **FR-017**: Si el envío falla, el mensaje MUST nombrar cada residuo afectado y el motivo.
- **FR-018**: Al crear o editar un Borrador, la cantidad de cada residuo MUST ser mayor que cero.

**Condiciones al decidir**

- **FR-019**: Al aprobar en cualquier paso, el sistema MUST comprobar que el vínculo Generador↔destinatario y, en la cadena, el vínculo Subgestor↔Gestor siguen activos. Si no, MUST rechazar la aprobación con un mensaje que lo explique. Rechazar MUST seguir siendo posible.

**Correos** (con la plantilla EcoLink 360)

- **FR-020**: Al enviar, MUST avisarse al destinatario escogido (Subgestor o Gestor). En la cadena, el Gestor MUST NOT recibir este correo.
- **FR-021**: Cuando el Subgestor aprueba el primer paso, MUST avisarse al Gestor que debe dar la aprobación final. El Generador MUST NOT recibir correo en este paso (decisión 10).
- **FR-022**: Cuando la solicitud queda Aprobada o Rechazada, MUST avisarse al Generador (un único correo, a nombre de su contraparte) y, en la cadena, al Subgestor si no fue él quien decidió. El correo de rechazo MUST incluir el motivo. En la delegada de un paso (decisión 9) el Gestor no recibe ningún correo.

Matriz de correos (decisiones 9 y 10):

| Momento | Destinatario escogido | Gestor (cadena) | Generador |
|---|---|---|---|
| Envío | Sí | No | No |
| Aprueba el Subgestor (primer paso de la cadena) | No | Sí | No |
| Decisión final (Aprobada o Rechazada) en directo o delegada | No | No (delegada: nunca) | Sí |
| Decisión final del Gestor en la cadena | Sí (copia al Subgestor) | No | Sí, a nombre del Subgestor |
| Rechazo del Subgestor en la cadena | No | No | Sí |
- **FR-023**: Los correos MUST NOT revelar el detalle de los residuos (criterio actual): dicen qué solicitud, quién decidió, el resultado y dónde verla.

**Pantallas**

- **FR-024**: El detalle MUST mostrar el paso actual con un texto claro ("Pendiente del Subgestor", "Pendiente de la aprobación final del Gestor", "Aprobada", "Rechazada"), quién decidió cada paso y el motivo de rechazo.
- **FR-025**: Las acciones "Aprobar solicitud" y "Rechazar solicitud" MUST mostrarse solo a quien le toca decidir. Las acciones por residuo MUST desaparecer.
- **FR-026**: La lista de Solicitudes de Cargue MUST mostrar el estado intermedio "Aprobada por el Subgestor" y permitir filtrar por él, al Subgestor, al Gestor y al personal de EcoLink. Para el Generador ese estado es "En revisión" (decisión 10).

**Servicio exclusivo**

- **FR-029**: Al crear o editar un Borrador, el Generador MUST poder marcar o desmarcar "Servicio exclusivo". Al enviar la solicitud, la opción MUST quedar fija.
- **FR-030**: La marca "Servicio exclusivo" MUST verse en la lista, en el detalle y en el resumen del asistente para el Generador, el destinatario y el Gestor (cuando ya le llegó), y MUST aparecer en los correos de envío y de decisión.

**Programación de Recolección**

- **FR-027**: Programación de Recolección MUST seguir agendando solo residuos de solicitudes con aprobación final. Una solicitud Aprobada por el Subgestor MUST NOT poder agendarse. Quién programa en cada flujo y las reglas del servicio exclusivo se definen en la spec 012.

**Transición**

- **FR-028**: Al publicar el cambio, las solicitudes Enviadas o En revisión MUST quedar pendientes del paso que les corresponde según su destinatario, con sus residuos de vuelta en "pendiente". Las demás MUST conservar su estado.

### Key Entities *(include if feature involves data)*

- **Solicitud de Cargue**: pedido del Generador a un destinatario (Gestor o Subgestor) para recoger residuos desde una sede. Gana: el paso de aprobación en que está, el motivo de rechazo, y quién decidió cada paso. Nuevo estado intermedio "Aprobada por el Subgestor".
- **Residuo de la solicitud**: deja de tener una decisión propia; su estado sigue al de la solicitud (pendiente mientras se decide, aceptado al aprobarse).
- **Historial de la solicitud**: registro de cada envío, decisión, reapertura y cancelación, con organización, usuario, paso y motivo.
- **Vínculos comerciales y bloqueo de cartera**: se consultan, no cambian.

## Success Criteria *(mandatory)*

### Measurable Outcomes

- **SC-001**: El 100 % de las Solicitudes de Cargue con destinatario Subgestor pasan por el Subgestor antes que por el Gestor; ninguna llega a Aprobada sin las dos aprobaciones.
- **SC-002**: En las pruebas, el Gestor no ve ninguna solicitud de la cadena antes de que el Subgestor la apruebe.
- **SC-003**: Ninguna solicitud con un residuo sin tratamiento vigente, con cantidad 0, con fecha pasada, con un vínculo inactivo o con bloqueo de cartera con el destinatario puede enviarse o aprobarse.
- **SC-004**: Decidir una solicitud toma una sola acción (más el motivo si es rechazo), en vez de una acción por residuo.
- **SC-005**: Cuando dos personas deciden la misma solicitud a la vez, se aplica una sola decisión y la otra persona recibe un aviso claro, en el 100 % de los casos probados.
- **SC-006**: Cada envío y decisión genera los correos indicados, a las organizaciones indicadas y a ninguna otra.

## Assumptions

- **Permisos**: deciden los roles Administrador, Operaciones y Técnico Ambiental (decisión 6), que hoy ya tienen el permiso de evaluar Solicitudes de Cargue. No se crean permisos nuevos; si algún otro rol lo tuviera, se revisa en el plan.
- **Gestor de la cadena**: es el Gestor que trata los residuos según su evaluación técnica (el mismo que hoy queda como "Gestor que trata" en la solicitud). La regla de un solo destinatario y un solo Gestor por solicitud no cambia.
- **Transición de datos**: los datos actuales son de prueba; restablecer a "pendiente" las decisiones parciales de las solicitudes en curso es aceptable.
- **Estados posteriores** (Agendada, En ejecución, Completada) siguen fuera de alcance, como hoy.
- **Renombre**: "Solicitudes de Cargue" se usa en las pantallas y correos de esta spec; el resto del sistema sigue con su texto actual.
- **Cancelar y reabrir**: mantienen su comportamiento actual, salvo lo indicado en FR-009.
- **Sin cambios** en el asistente de creación más allá de marcar destinatarios bloqueados, la opción de servicio exclusivo, exigir cantidad mayor que cero y validar la fecha.
- **Servicio exclusivo sin costo ni límite en esta spec**: solo se registra y se muestra; su efecto en la programación es de la spec 012.
