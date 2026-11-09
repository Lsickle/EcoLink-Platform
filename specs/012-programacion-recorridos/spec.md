# Feature Specification: Programación de recorridos de recolección (primera entrega)

**Feature Branch**: `012-programacion-recorridos` (se trabaja sobre `main`, como en las specs 004–011)

**Created**: 2026-11-09

**Status**: Draft

**Input**: User description: "Programación de recorridos de recolección (spec 012, primera entrega; mapa, coordenadas, km reales por carretera y 'Sugerir orden' quedan para la 012b), según las decisiones de la spec 011 y el prototipo 'Planificador de Recorridos'."

## Contexto

Verificación hecha el 2026-11-09 sobre el código. Hoy:

- **Programación = un viaje por solicitud**: cada programación lleva una sola Solicitud de Cargue, de la sede del Generador a una sede destino, con vehículo, conductor y auxiliar opcional. Estados Borrador → Pendiente → Programada → Confirmada; "En ejecución" y "Finalizada" existen pero no tienen acción.
- **Rutas**: existen "rutas" que agrupan programaciones en orden (Tablero de Despacho), pero no tienen vehículo, punto de partida, estado ni kilómetros, y sus paradas no distinguen recolección de descargue.
- **Capacidad**: el vehículo solo tiene capacidad en kg. Los residuos de la solicitud traen una cantidad con su unidad (KG, TON, LB, LT, M3) y, opcionalmente, peso y medidas; no hay conversión entre unidades.
- **Descargue**: al confirmar una programación se crea sola una Solicitud de Descargue, que la planta agenda en su Calendario de Recepciones (spec 010) y de la que sale el manifiesto de descargue. Hoy hay una por programación, no una por planta.
- **Quién programa**: Administrador o Logística de una organización que transporta. En la cadena programa hoy el Gestor (el Subgestor no pasa la validación de residuos) y en la solicitud delegada nadie puede programar (deuda de la spec 011).
- **Pantallas**: Calendario (arrastrar solicitudes), Tablero de Despacho, mapa por localidad y listado/formulario/detalle.
- **Sin coordenadas**: las sedes solo tienen dirección, municipio y localidad.

## Decisiones del usuario (2026-11-08 y 2026-11-09)

1. **Quién programa**: Logística o Administrador. En el flujo directo, del **Gestor**, con sus vehículos, conductores y auxiliares. En la cadena y en la delegada, del **Subgestor**, con los suyos. El Gestor **ve en solo lectura** la programación de la cadena; en la delegada no la ve.
2. **Recorrido**: un vehículo, con conductor y auxiliar, sale de un **punto de partida** (base), hace recolecciones en orden y descargues en una o varias plantas. Un vehículo puede tener **varios recorridos el mismo día**. Debe escalar a decenas de recolecciones por recorrido.
3. **Dos niveles de pantalla**: tablero del día (un carril por vehículo, recorridos como bloques con paradas y barras de capacidad) y editor del recorrido (base, paradas en orden, carga a bordo por parada, agregar solicitudes en lote por zona).
4. **Capacidad en kg y m³**: el vehículo tiene capacidad en ambas. La carga sube en cada recolección y baja en cada descargue. Se usa **solo el dato que exista** por residuo; si falta, esa dimensión no se controla para ese residuo y se indica.
5. **Exceso de capacidad: solo advertir**. Se muestra en rojo, pero se permite guardar y confirmar.
6. **Servicio exclusivo**: el recorrido lleva solo a ese Generador, sin otras recolecciones, y va directo de la recolección a la planta.
7. **Repartir por residuo**: los residuos de una solicitud pueden ir en recorridos distintos; la solicitud queda "programada parcialmente" hasta que todos tengan recorrido.
8. **Descargue**: un manifiesto de descargue **por planta** visitada. Al confirmar el recorrido se crea **una Solicitud de Descargue por planta**, con todo lo que se baja allí, que la planta agenda en su Calendario de Recepciones como hoy.
9. **Sin mezclar organizaciones**: cada Gestor o Subgestor arma recorridos solo con lo que le toca programar y con sus propios recursos.
10. **Kilómetros**: en esta entrega se registran a mano (estimados). Los reales por carretera, el mapa, las coordenadas y "Sugerir orden" llegan en la **012b**.
11. **Las pantallas actuales conviven** con el planificador nuevo.
12. **Ciclo**: Borrador → Confirmado (aviso al Generador), reprogramar y cancelar, **y ejecución desde la web** mientras no exista la app móvil: recorrido "En ruta", cada recolección "Recogido" o "No recogido" (con motivo), cada descargue "Descargado", y Finalizado.
13. **Fuera de alcance**: el manifiesto de cargue en PDF firmado (spec 013).

## User Scenarios & Testing *(mandatory)*

### User Story 1 - Armar un recorrido con varias recolecciones (Priority: P1)

Logística del Gestor abre el planificador en una fecha, crea un recorrido para un vehículo, elige conductor, auxiliar y punto de partida, agrega varias solicitudes aprobadas (o algunos de sus residuos) como recolecciones en orden, agrega la planta donde descarga y lo guarda como Borrador.

**Why this priority**: Es el núcleo: sin recorrido no hay nada que confirmar, ejecutar ni ver.

**Independent Test**: Con tres solicitudes aprobadas para el Gestor, crear un recorrido con las tres recolecciones y un descargue, guardarlo y ver que las solicitudes quedan programadas y ya no aparecen como pendientes.

**Acceptance Scenarios**:

1. **Given** solicitudes con aprobación final que le toca programar a la organización, **When** Logística las agrega a un recorrido en Borrador, **Then** cada una aparece como una recolección en el orden elegido, con sus residuos y cantidades estimadas.
2. **Given** un recorrido en Borrador, **When** Logística reordena las paradas, **Then** el orden se guarda y la carga a bordo se recalcula en cada parada.
3. **Given** un recorrido, **When** Logística agrega un descargue en una planta, **Then** las recolecciones anteriores a ese descargue quedan asignadas a esa planta y la carga a bordo baja a cero (o a lo que quede para otra planta).
4. **Given** una solicitud con varios residuos, **When** Logística agrega solo algunos al recorrido, **Then** la solicitud queda "programada parcialmente" y los demás residuos siguen disponibles para otro recorrido.
5. **Given** un residuo ya incluido en un recorrido activo, **When** se intenta agregarlo a otro, **Then** el sistema no lo permite.
6. **Given** un recorrido con recolecciones que no descargan en ninguna planta, **When** se intenta confirmar, **Then** el sistema lo impide e indica qué recolecciones faltan por asignar a un descargue.

---

### User Story 2 - Tablero del día por vehículo (Priority: P1)

Logística ve, para una fecha, un carril por cada vehículo de su organización con sus recorridos del día como bloques (hora de salida, número de paradas, km estimados, barras de capacidad en kg y m³), y la lista de solicitudes pendientes por programar, filtrable por municipio y localidad.

**Why this priority**: Es la entrada al planificador y lo que permite manejar decenas o cientos de recolecciones al día.

**Independent Test**: Con dos vehículos y tres recorridos en un día, abrir el tablero de esa fecha y ver cada recorrido en el carril de su vehículo con sus datos, y las pendientes en el panel lateral.

**Acceptance Scenarios**:

1. **Given** varios recorridos en una fecha, **When** Logística abre el tablero, **Then** cada vehículo muestra sus recorridos en orden de salida, con estado, paradas, km y uso de capacidad.
2. **Given** solicitudes pendientes de distintas zonas, **When** Logística filtra por municipio o localidad y las selecciona en lote, **Then** puede agregarlas juntas a un recorrido nuevo o existente.
3. **Given** un vehículo con un recorrido que termina a una hora, **When** Logística crea un segundo recorrido el mismo día, **Then** el sistema lo permite y lo muestra a continuación en el mismo carril.
4. **Given** un vehículo inactivo o en mantenimiento, **When** se abre el tablero, **Then** no se le pueden asignar recorridos nuevos.

---

### User Story 3 - Capacidad en kg y m³ (Priority: P1)

Al armar el recorrido, Logística ve en cada parada la carga a bordo estimada en kg y en m³ frente a la capacidad del vehículo. Lo que excede se ve en rojo, y los residuos sin dato en alguna dimensión quedan marcados.

**Why this priority**: Es la razón de agrupar recolecciones: aprovechar el vehículo sin sobrecargarlo.

**Independent Test**: Con un vehículo de 1000 kg y 10 m³, agregar recolecciones que sumen 1200 kg y ver la barra en rojo y el aviso; confirmar igual y ver que lo permite.

**Acceptance Scenarios**:

1. **Given** residuos con cantidad en KG, TON o LB, **When** se agregan, **Then** suman a la carga en kg (convertida a kg).
2. **Given** residuos con cantidad en M3 o LT, **When** se agregan, **Then** suman a la carga en m³ (convertida a m³).
3. **Given** un residuo con peso estimado o medidas además de su cantidad, **When** se agrega, **Then** se usa también ese dato para la dimensión que falte.
4. **Given** un residuo sin dato para una dimensión, **When** se agrega, **Then** esa dimensión no suma para él y la parada muestra "sin dato de peso" o "sin dato de volumen".
5. **Given** una carga que supera la capacidad, **When** Logística guarda o confirma, **Then** se le advierte el exceso, pero el sistema lo permite.
6. **Given** un vehículo sin capacidad registrada en una dimensión, **When** se arma el recorrido, **Then** esa barra se muestra como "sin capacidad registrada".

---

### User Story 4 - Quién programa según el flujo (Priority: P1)

En el flujo directo programa el Gestor. En la cadena y en la delegada programa el Subgestor con sus propios recursos. El Gestor de la cadena ve, en solo lectura, cuándo y cómo se recogen sus solicitudes y qué llega a su planta.

**Why this priority**: Es una decisión de negocio de la spec 011 y hoy está al revés en la cadena y bloqueada en la delegada.

**Independent Test**: Con una solicitud de cadena aprobada, comprobar que el Subgestor la ve en sus pendientes y la programa con su vehículo, que el Gestor no puede programarla pero ve el recorrido en solo lectura, y que en una delegada el Gestor no ve nada.

**Acceptance Scenarios**:

1. **Given** una solicitud directa aprobada, **When** Logística del Gestor abre el planificador, **Then** la ve en pendientes y la puede programar con sus recursos.
2. **Given** una solicitud de cadena aprobada, **When** Logística del Subgestor abre el planificador, **Then** la ve en pendientes y la programa con sus vehículos, conductores y auxiliares.
3. **Given** esa misma solicitud, **When** Logística del Gestor intenta programarla, **Then** el sistema no lo permite.
4. **Given** un recorrido del Subgestor que incluye solicitudes de cadena de un Gestor, **When** el Gestor lo consulta, **Then** ve en solo lectura la fecha, el vehículo, el conductor, las recolecciones de **sus** solicitudes y el descargue en su planta, pero no las recolecciones de otras solicitudes del recorrido.
5. **Given** una solicitud delegada aprobada, **When** el Gestor de referencia busca su programación, **Then** no la ve.
6. **Given** un recorrido, **When** se intenta usar un vehículo, conductor o auxiliar de otra organización o agregar solicitudes que le toca programar a otra, **Then** el sistema no lo permite.

---

### User Story 5 - Confirmar, avisar, reprogramar y cancelar (Priority: P1)

Logística confirma el recorrido. Cada Generador incluido recibe un correo con la fecha y la franja de recolección. Al confirmar se crea una Solicitud de Descargue por planta visitada. Después puede reprogramar (cambiar fecha, vehículo, personal, orden o paradas) o cancelar, con aviso a los afectados.

**Why this priority**: Sin confirmación el Generador no sabe cuándo lo recogen y la planta no sabe qué le llega.

**Independent Test**: Confirmar un recorrido con dos Generadores y dos plantas: llegan dos correos a los Generadores y aparecen dos Solicitudes de Descargue, una en cada planta, con lo que se baja allí.

**Acceptance Scenarios**:

1. **Given** un recorrido en Borrador completo (vehículo, conductor, base, al menos una recolección y todas las recolecciones con descargue), **When** se confirma, **Then** queda Confirmado, cada Generador recibe un correo con fecha y franja, y se crea una Solicitud de Descargue por planta.
2. **Given** un recorrido Confirmado, **When** Logística cambia la fecha, la franja o el vehículo, **Then** los Generadores afectados reciben un correo con el cambio y las Solicitudes de Descargue se actualizan.
3. **Given** un recorrido Confirmado, **When** Logística quita una recolección, **Then** sus residuos vuelven a pendientes y su Generador recibe aviso.
4. **Given** un recorrido Confirmado, **When** se cancela con motivo, **Then** todos sus residuos vuelven a pendientes, los Generadores reciben aviso y sus Solicitudes de Descargue se cancelan.
5. **Given** un recorrido ya En ruta, **When** se intenta reprogramar la fecha o el vehículo, **Then** el sistema no lo permite.

---

### User Story 6 - Ejecución desde la web (Priority: P2)

Mientras no exista la app móvil, Logística marca el recorrido "En ruta", cada recolección "Recogido" (con la cantidad real por residuo) o "No recogido" (con motivo), cada descargue "Descargado", y el recorrido termina Finalizado.

**Why this priority**: Permite operar sin la app móvil; depende de los anteriores.

**Independent Test**: Llevar un recorrido de Confirmado a Finalizado marcando una recolección Recogida, otra No recogida y el descargue, y ver que la no recogida vuelve a pendientes.

**Acceptance Scenarios**:

1. **Given** un recorrido Confirmado, **When** Logística lo marca En ruta, **Then** ya no se puede reprogramar su fecha ni su vehículo.
2. **Given** una recolección en un recorrido En ruta, **When** se marca Recogido, **Then** se registra la cantidad real por residuo (propuesta: la estimada) y la carga a bordo usa esa cantidad.
3. **Given** una recolección, **When** se marca No recogido, **Then** el sistema exige un motivo, sus residuos vuelven a pendientes y su Generador recibe aviso.
4. **Given** un descargue con recolecciones previas resueltas, **When** se marca Descargado, **Then** queda listo el paso al manifiesto de descargue de esa planta, con lo recogido para ella.
5. **Given** todas las paradas resueltas, **When** se finaliza el recorrido, **Then** queda Finalizado y ya no se puede editar.
6. **Given** paradas sin resolver, **When** se intenta finalizar, **Then** el sistema lo impide e indica cuáles faltan.

---

### User Story 7 - Servicio exclusivo (Priority: P2)

Una solicitud marcada como servicio exclusivo solo puede ir en un recorrido sin otras recolecciones, con su descargue inmediatamente después.

**Why this priority**: Es una condición del servicio pedida por el Generador desde la spec 011.

**Independent Test**: Agregar una solicitud exclusiva a un recorrido que ya tiene otra recolección y ver que lo impide; crear un recorrido solo con ella y su descargue y confirmarlo.

**Acceptance Scenarios**:

1. **Given** un recorrido con recolecciones, **When** se agrega una solicitud exclusiva, **Then** el sistema no lo permite.
2. **Given** un recorrido con una solicitud exclusiva, **When** se agrega otra recolección, **Then** el sistema no lo permite.
3. **Given** una solicitud exclusiva con varios residuos, **When** se reparte, **Then** cada recorrido que la lleve es exclusivo para ese Generador.
4. **Given** un recorrido exclusivo, **When** se arma, **Then** la recolección va seguida directamente de su descargue; no puede haber descargues intermedios en otras plantas.

---

### User Story 8 - Kilómetros estimados a mano (Priority: P3)

Logística registra los km estimados de cada tramo (o del recorrido completo) y el sistema muestra los acumulados por parada y el total del recorrido en el tablero.

**Why this priority**: Dato útil para planear mientras llegan los km reales (012b); no bloquea nada.

**Independent Test**: Ingresar los km de tres tramos y ver el acumulado por parada y el total en el bloque del tablero.

**Acceptance Scenarios**:

1. **Given** un recorrido, **When** se ingresan los km de cada tramo, **Then** se muestra el acumulado en cada parada y el total.
2. **Given** tramos sin km, **When** se ve el recorrido, **Then** el total indica que es parcial.

### Edge Cases

- **Solicitud cancelada por el Generador después de programada**: sus recolecciones se quitan del recorrido (o se marcan canceladas si ya está En ruta) y Logística recibe aviso.
- **Vínculo inactivo o cartera bloqueada después de programar**: el recorrido se puede confirmar o ejecutar solo con lo que siga válido; lo inválido se marca y Logística decide quitarlo.
- **Recurso que deja de estar disponible** (vehículo inactivo, conductor sin vínculo vigente): no se puede confirmar ni poner En ruta hasta reemplazarlo; un recorrido confirmado con recurso inválido se puede reasignar (hoy solo se puede cancelar).
- **Dos personas editando el mismo recorrido**: la segunda en guardar recibe aviso de que cambió y recarga.
- **Conductor o auxiliar en dos recorridos que se cruzan en hora**: se advierte el cruce.
- **Recorrido sin descargue**: se puede guardar como Borrador, no confirmar.
- **Planta de descargue**: debe ser una sede de la organización que programa o, en la cadena, del Gestor de la solicitud; la recolección solo puede descargar en una planta que corresponda a su solicitud.
- **Programaciones antiguas de un viaje por solicitud**: se siguen viendo y operando en las pantallas actuales; el planificador no las rompe.
- **Tipo de flujo cambiado tras el envío**: el tipo de flujo de la solicitud (directo, cadena, delegada) se fija al enviarla, para que quién programa no cambie a mitad de camino (deuda de la spec 011).
- **Recorrido con muchas paradas**: decenas de recolecciones se manejan sin que el editor se vuelva inusable (orden por arrastre o por número).

## Requirements *(mandatory)*

### Functional Requirements

**Recorrido**

- **FR-001**: El sistema MUST permitir crear un recorrido con fecha, hora de salida, vehículo, conductor, auxiliar opcional (distinto del conductor) y punto de partida.
- **FR-002**: El punto de partida MUST ser una sede de la organización que programa; por defecto, la sede asociada al vehículo si tiene una.
- **FR-003**: Un recorrido MUST tener paradas en orden de dos tipos: recolección (una solicitud, con uno o varios de sus residuos) y descargue (una planta).
- **FR-004**: Cada recolección MUST quedar asignada al primer descargue posterior compatible con su solicitud; no se puede confirmar si alguna recolección queda sin descargue.
- **FR-005**: Un vehículo MUST poder tener varios recorridos el mismo día. El sistema MUST advertir si se cruzan en hora el vehículo, el conductor o el auxiliar.
- **FR-006**: Un residuo de solicitud MUST estar como máximo en un recorrido activo (no cancelado y no "No recogido").
- **FR-007**: Los residuos de una solicitud MUST poder repartirse entre recorridos. La solicitud MUST mostrarse como "programada parcialmente" mientras queden residuos sin recorrido y "programada" cuando todos lo tengan.
- **FR-008**: Solo se MUST poder programar residuos de solicitudes con aprobación final (spec 011) y que le toque programar a la organización (FR-013).
- **FR-009**: El editor MUST permitir reordenar paradas y agregar solicitudes pendientes en lote, filtradas por municipio y localidad de la sede de origen.

**Capacidad**

- **FR-010**: El vehículo MUST tener capacidad en kg y en m³ (las dos opcionales). Se MUST poder registrar la de m³ en el formulario del vehículo.
- **FR-011**: La carga de cada residuo MUST calcularse con el dato que exista: cantidad en KG/TON/LB → kg; en M3/LT → m³; peso estimado → kg; medidas → m³. Si una dimensión no tiene dato, ese residuo no suma en ella y se marca.
- **FR-012**: El editor MUST mostrar la carga a bordo en cada parada (sube en recolecciones, baja en descargues) frente a la capacidad, y el tablero, el máximo del recorrido. Exceder la capacidad MUST advertirse en rojo pero no bloquear guardar ni confirmar. En ejecución, se usan las cantidades reales de lo recogido.

**Quién programa y quién ve**

- **FR-013**: Le toca programar a: el Gestor en el flujo directo; el Subgestor destinatario en la cadena y en la delegada. Lo pueden hacer Administrador y Logística de esa organización.
- **FR-014**: El tipo de flujo de la solicitud (directo, cadena, delegada) MUST fijarse al enviarla y MUST ser el que determine quién programa.
- **FR-015**: Vehículo, conductor, auxiliar y punto de partida MUST ser de la organización que programa, activos y con vínculo vigente; un recorrido MUST contener solo solicitudes que le toque programar a esa organización.
- **FR-016**: El Gestor de una solicitud de cadena MUST ver en solo lectura los recorridos que la incluyen: fecha, franja, estado, vehículo, conductor y auxiliar (datos limitados como en la spec 009), las recolecciones de **sus** solicitudes y los descargues en **sus** plantas, sin las recolecciones de otras solicitudes ni de otros Gestores.
- **FR-017**: En la delegada el Gestor de referencia MUST NOT ver la programación.
- **FR-018**: El Generador MUST ver en su solicitud la fecha, la franja y el estado de cada recolección de sus residuos, con el vehículo y el conductor (datos limitados), sin ver el resto del recorrido. En la cadena se conserva la máscara de la spec 011 (no se revela el Gestor).
- **FR-018a** *(decisión del usuario 2026-11-09)*: Cada Generador incluido en una Solicitud de Descargue agrupada MUST ver esa solicitud y su cita en planta, pero SOLO sus propios residuos dentro de ella, y MUST recibir el correo de la cita (spec 010, decisión 16). No ve los residuos, sedes ni nombres de los demás Generadores. En la cadena, el Generador MUST ver la fecha y el estado de la recepción sin el nombre ni la dirección de la planta, para no revelar al Gestor (máscara de la spec 011; decisión del usuario 2026-11-09). En el flujo directo la ve completa.

**Ciclo**

- **FR-019**: Estados del recorrido: Borrador → Confirmado → En ruta → Finalizado, y Cancelado desde Borrador o Confirmado.
- **FR-020**: Confirmar MUST exigir vehículo, conductor, punto de partida, al menos una recolección y descargue para todas; MUST validar que todo siga vigente (solicitud aprobada, vínculos, recursos activos).
- **FR-021**: Al confirmar, cada Generador incluido MUST recibir un correo con la fecha, la franja y los residuos que se recogen.
- **FR-022**: Al confirmar, el sistema MUST crear una Solicitud de Descargue por planta visitada, con todos los residuos que se bajan allí, que la planta agenda en su Calendario de Recepciones (spec 010) como hoy. Cada Generador incluido la ve filtrada a lo suyo (FR-018a).
- **FR-023**: Un recorrido Confirmado MUST poder reprogramarse (fecha, franja, vehículo, personal, orden, paradas) mientras no esté En ruta. Los Generadores afectados MUST recibir aviso del cambio y las Solicitudes de Descargue MUST actualizarse (o cancelarse/crearse según cambien las plantas). *(Decisión del usuario 2026-11-09)*: si la planta ya la había aprobado o agendado y el cambio la afecta, la Solicitud de Descargue MUST volver a "Enviada" para que la planta la revise y la reagende; si la planta sale del recorrido, su solicitud y su cita se cancelan.
- **FR-024**: Cancelar MUST exigir motivo, devolver todos los residuos a pendientes, avisar a los Generadores y cancelar sus Solicitudes de Descargue.
- **FR-025**: Un recorrido Confirmado con un recurso que dejó de ser válido MUST poder reasignarse sin cancelarlo.
- **FR-026**: Dos personas guardando el mismo recorrido: la segunda MUST recibir aviso de que cambió.

**Ejecución web**

- **FR-027**: Logística o Administrador MUST poder marcar el recorrido En ruta (solo si está Confirmado y sus recursos son válidos).
- **FR-028**: Cada recolección MUST poder marcarse Recogido, con la cantidad real por residuo (propuesta: la estimada), o No recogido con motivo obligatorio. No recogido MUST devolver sus residuos a pendientes y avisar al Generador.
- **FR-029**: Cada descargue MUST poder marcarse Descargado cuando sus recolecciones estén resueltas; su Solicitud de Descargue MUST reflejar las cantidades reales recogidas para esa planta, para el manifiesto de descargue (un manifiesto por planta).
- **FR-030**: Finalizar MUST exigir todas las paradas resueltas; después el recorrido no se puede editar.

**Servicio exclusivo y km**

- **FR-031**: Un recorrido con una solicitud exclusiva MUST NOT tener recolecciones de otras solicitudes, y su recolección MUST ir seguida de su descargue.
- **FR-032**: Se MUST poder registrar km estimados por tramo; el sistema MUST mostrar el acumulado por parada y el total, indicando si es parcial.

**Convivencia**

- **FR-033**: El Calendario, el Tablero de Despacho, el mapa por localidad y el listado/detalle actuales MUST seguir funcionando con las programaciones existentes. Los residuos programados en un recorrido MUST NOT aparecer como disponibles en esas pantallas, ni viceversa.
- **FR-034**: El planificador MUST estar en el menú de Programación Logística para Administrador y Logística.

### Key Entities

- **Recorrido**: fecha, hora de salida, franja, vehículo, conductor, auxiliar, punto de partida, organización que programa, estado, km total, motivo de cancelación, versión.
- **Parada**: recorrido, orden, tipo (recolección/descargue), estado de ejecución, km del tramo, motivo de "No recogido".
  - **Recolección**: solicitud, sede de origen, residuos incluidos con cantidad estimada y real, descargue asignado.
  - **Descargue**: planta (sede), Solicitud de Descargue creada al confirmar.
- **Vehículo**: se agrega capacidad en m³.
- **Solicitud de Cargue**: se agrega el tipo de flujo fijado al enviar y el estado de programación (sin programar, parcial, programada).

## Success Criteria *(mandatory)*

### Measurable Outcomes

- **SC-001**: Logística arma un recorrido de 20 recolecciones con su descargue en menos de 10 minutos.
- **SC-002**: El tablero de un día con 10 vehículos y 200 recolecciones abre en menos de 3 segundos.
- **SC-003**: El 100 % de las solicitudes de cadena y delegadas aprobadas se pueden programar por el Subgestor, y ninguna por el Gestor.
- **SC-004**: Ningún Gestor ve recolecciones de solicitudes que no son suyas en los recorridos del Subgestor (verificado en pruebas de aislamiento).
- **SC-005**: El 100 % de los Generadores de un recorrido confirmado reciben el correo con la fecha de recolección.
- **SC-006**: Cada planta visitada tiene exactamente una Solicitud de Descargue por recorrido, con lo que se baja allí.
- **SC-007**: Las pantallas actuales de programación siguen pasando sus pruebas sin cambios de comportamiento, salvo no ofrecer residuos ya programados en recorridos y aplicar la regla nueva de quién puede programar (FR-013/FR-014: en la cadena y la delegada programa el Subgestor, no el Gestor; decisión 1).

## Assumptions

- **Conversión de unidades**: TON = 1000 kg, LB = 0,4536 kg, LT = 0,001 m³; las medidas del residuo son en cm (largo × ancho × alto) y se multiplican por la cantidad de contenedores si existe. No se convierte entre peso y volumen (sin densidades). *(Supuesto 2026-11-09, corregible)*: el asistente captura las medidas y el volumen en la cabecera de la solicitud, no por residuo; el volumen de la cabecera se usa solo si la solicitud tiene un único residuo. El peso estimado del residuo se asume en kg.
- **Capacidad del vehículo en kg** *(supuesto 2026-11-09, corregible)*: solo cuentan las unidades KG y TON; cualquier otra se trata como "sin capacidad registrada".
- **Planta compatible** *(supuesto 2026-11-09, corregible)*: no se restringe a la sede del tratamiento aprobado del residuo; si no coincide, solo se advierte.
- **Transportador autorizado (Modalidad 3)** *(decisión del usuario 2026-11-09)*: solo puede programar el transportador autorizado por la organización a la que le toca programar. Uno autorizado solo por el Gestor deja de poder programar solicitudes de cadena.
- **Reordenar paradas** *(decisión del usuario 2026-11-09)*: arrastrar y soltar, además de botones y número de posición. Librería: `@dnd-kit/core@6.3.1`, `@dnd-kit/sortable@10.0.0` y `@dnd-kit/utilities@3.2.2` (confirmada por `stack-advisor`); los botones se mantienen como alternativa.
- **Franja**: el recorrido tiene hora de salida; la franja de cada recolección se propone a partir de ella y se puede ajustar por parada.
- **Correos**: con la plantilla EcoLink 360; el Gestor de la cadena no recibe los correos del Generador; el aviso a la planta es la Solicitud de Descargue.
- **Ejecución web**: la hace Logística o Administrador en nombre del conductor; no hay firma (spec 013).
- **Rutas del Tablero de Despacho**: siguen siendo agrupaciones de programaciones de un viaje; el recorrido es una entidad nueva o una ampliación compatible, a decidir en el plan, sin romper las existentes.
- **Personal**: conductor y auxiliar salen del mismo catálogo de personal de transporte, como hoy.
- **Permisos**: se reutilizan los de programación de transporte de Administrador y Logística; el Gestor en solo lectura usa permiso de lectura.
- **012b**: coordenadas con pin, mapa, km reales por carretera y "Sugerir orden".
