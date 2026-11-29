# Feature Specification: Inventario de almacenamiento por sede

**Feature Branch**: `main` (sin rama propia)

**Created**: 2026-11-28 · **Revisada**: 2026-11-28, sobre el modelo de la spec 028

**Status**: Draft

**Input**: User description: "Inventario de las áreas de almacenamiento (CU-076 Ubicar residuo, CU-077 Retirar residuo, CU-071.8): ubicar en los espacios diseñados en la spec 026 los residuos recibidos en planta, trasladarlos arrastrando entre espacios, sacarlos a tratamiento arrastrándolos al tratamiento, entregarlos a otro gestor o ajustar mermas, buscar dónde está un residuo, ver la ocupación por colores y avisar en la campana al pasar a amarillo y a rojo."

## Contexto

La spec 026 dejó diseñados los pisos, áreas y espacios de almacenamiento de cada sede, con su capacidad (kg o litros) y sus umbrales de alerta. La spec 028 creó el **residuo recibido**: cada grupo cerrado de un descargue se maneja como un **agrupado** (un solo residuo, por ejemplo los 1.545 kg de incineración de un Subgestor) o **residuo por residuo** (con el nombre declarado por cada generador), y se trata por partes sin esperar la distribución de pesos.

Esta spec agrega el **inventario**: qué residuos recibidos están en cada espacio y en qué cantidad, cómo entran, cómo se mueven y cómo salen. El almacenamiento sigue siendo **opcional**: un residuo recibido que nunca se ubica se trata como hoy.

Flujo de referencia: recepción y cierre del descargue (specs 015 y 028) → **ubicar en un espacio** → (traslados) → **salida** a tratamiento, a otro gestor o por merma.

## Clarifications

### Session 2026-11-28

1. Q: ¿Qué se guarda en un espacio? → A: **El residuo recibido de la spec 028**: el agrupado completo o cada residuo, según lo que haya elegido el gestor para ese grupo. Los descargues en gestores externos a la plataforma no aplican. *(Revisada sobre la 028; antes decía "cada residuo del recorrido".)*
2. Q: ¿Qué cantidad se registra al ubicar? → A: **La que digita el operador**: kg siempre y, si el espacio es en litros, también los litros. Lo ubicado no puede superar lo que el grupo tiene físicamente fuera del almacenamiento (ver FR-003). La distribución posterior no cambia lo almacenado.
3. Q: ¿Se mezclan kg y litros en un espacio? → A: **No**. La unidad del espacio la fija el diseño. Un espacio en kg mide su ocupación en kg; uno en litros, en litros.
4. Q: ¿Qué pasa al exceder la capacidad? → A: **Se bloquea** el ingreso o el traslado.
5. Q: ¿Qué residuos pueden compartir un espacio? → A: **Cualquiera**; no hay reglas de compatibilidad.
6. Q: ¿Se guardan cantidades parciales? → A: **Sí**. Un residuo recibido puede quedar repartido en varios espacios y una parte sin ubicar.
7. Q: ¿Quién opera? → A: **Operaciones y Administrador** de la organización dueña de la sede ingresan, trasladan y sacan. El Técnico ambiental y el staff de EcoLink solo consultan.
8. Q: ¿Cómo se ve? → A: **Mapa a pantalla completa** tipo "mapa de Zelda": pisos a la izquierda, plano al centro con cada espacio coloreado por su ocupación, contenido del espacio seleccionado a la derecha. Con dos espacios seleccionados, la columna derecha se divide en dos.
9. Q: ¿Cómo se traslada? → A: **Arrastrando** el residuo de un espacio a otro (en el plano o entre las dos columnas), con un **modal** que pide la cantidad.
10. Q: ¿Cómo sale a tratamiento? → A: **Arrastrándolo al tratamiento** desde el mapa: se crea un tratamiento nuevo o se agrega a uno en proceso de la misma sede, con un modal de cantidad. *(Con la 028 ya no hace falta la distribución confirmada.)*
11. Q: ¿Y si el tratamiento se crea desde la pantalla de Tratamientos con un residuo que está almacenado? → A: **Pide de qué espacio(s) sale** la cantidad, igual que al arrastrar.
12. Q: ¿Qué otras salidas hay? → A: **Entrega a otro gestor** y **merma o ajuste** (con justificación obligatoria). No hay devolución al generador.
13. Q: ¿Se avisa la ocupación? → A: **Aviso en la campana** al pasar a amarillo y al pasar a rojo, a Operaciones y Administrador de la organización dueña de la sede. Un aviso por cruce; no se repite mientras el espacio siga en ese nivel.
14. Q: ¿Desde qué momento se ubica lo recibido? → A: **Desde el cierre del descargue**, cuando el peso ya no cambia y existe el residuo recibido.
15. Q: ¿Qué pasa si se anula el tratamiento o se le quita el residuo después de salir del almacenamiento? → A: **Vuelve al mismo espacio** de donde salió si cabe; si no cabe, queda en "Por ubicar".
16. Q: ¿La entrega a otro gestor o la merma afectan lo pendiente de tratar? → A: **No**: solo salen del inventario. El saldo se cierra en Tratamientos como hoy (spec 028), si corresponde. La entrega a otro gestor sí llena la cantidad **entregada a otro gestor** del resumen del residuo recibido (spec 028).
17. Q: ¿Se puede cambiar entre agrupado y por residuo con algo almacenado? → A: **No**; la spec 028 ya bloquea el cambio con movimiento, y el almacenamiento cuenta como movimiento.
18. Q: Si se trata parte de un residuo sin pasar por el almacenamiento, ¿cuánto queda por ubicar? → A: **Se descuenta**: de un agrupado de 1.000 kg con 300 kg tratados directamente quedan 700 kg por ubicar.
19. Q: Al arrastrar a "Tratar", ¿el tratamiento es de la misma sede del almacenamiento? → A: **Sí**; para tratar en otra sede se usa la pantalla de Tratamientos o una entrega.

### Session 2026-11-28 (decisiones del usuario sobre la implementación del backend)

20. Q: El aviso de ocupación nombra la sede, y la regla de avisos de la 022/023 dice "sin sedes". ¿Se mantiene? → A: **Sí, como excepción documentada**: el aviso lo recibe solo la organización dueña de la sede.
21. Q: ¿Qué se puede hacer en el almacenamiento de una sede inactiva? → A: **Solo salidas.** No se ubica ni se traslada (422 `BRANCH_INACTIVE`). Tratar (desde el mapa o desde Pendientes con fuentes), entregar y registrar merma sí se permiten, para poder vaciarla. Los regresos automáticos de un tratamiento anulado hacia una sede inactiva van a "Por ubicar".
22. Q: Al crear un tratamiento desde Pendientes, ¿se puede elegir la cantidad de cada residuo? → A: **Sí**: `POST treatment-executions` acepta `quantities:[{lot_uuid, quantity_kg}]`; sin ellas, cada residuo entra con todo su saldo (como en la 028). La web precarga las fuentes con lo almacenado. Quedan aceptadas además: `storage_sources: []` = nada sale de un espacio; en Por residuo la web muestra "por ubicar del grupo"; al bajar una cantidad regresa primero lo que salió de los espacios (litros proporcionales; espacio borrado → Por ubicar); la plantilla del aviso sin roles llega a todos los que tienen `storage_inventory.operate`.

### Session 2026-11-29 (decisiones del usuario tras la revisión de seguridad)

23. Q: Si la sede del espacio está inactiva, ¿dónde se trata lo que se arrastra a "Tratar"? → A: **En otra sede activa del gestor con ese tratamiento habilitado**: al crear uno nuevo, la sede es obligatoria (`new.branch_id`); también se puede agregar a uno sin finalizar de la sede elegida. En sedes activas sigue la Clarification 19 (misma sede).
24. Q: ¿El Técnico ambiental puede indicar de qué espacio sale lo que trata (`storage_sources`)? → A: **Sí, como excepción explícita** (revisión M2): es parte de registrar el tratamiento. Sigue sin poder ubicar, trasladar, entregar, registrar mermas ni tratar desde el mapa.
25. Q: ¿Qué pasa si una conciliación acordada baja el tope por debajo de lo ya ubicado? → A: **Lo almacenado se respeta** y "Por ubicar" queda en 0 (nunca negativo). La diferencia se expone como `over_placed_kg` en el residuo (contenido, Por ubicar y búsqueda) para que la web la marque y el operador la ajuste con una merma (las mermas del grupo la compensan).

26. Q: En un grupo Por residuo, ¿cada residuo se puede ubicar hasta lo que le queda al grupo? → A: **No: hasta su propia cantidad** (/code-review). Es la distribuida si ya hay distribución confirmada; si no, la descargada estimada (`unloaded_kg` del resumen de la 028), menos lo ya ubicado, lo tratado directo y lo demás, como en el grupo pero por residuo. El tope del grupo se sigue aplicando. "Por ubicar" de un residuo Por residuo muestra su propio remanente (reemplaza lo dicho en R2 y en la duda 5 de la implementación).

## User Scenarios & Testing *(mandatory)*

### User Story 1 - Ver el mapa con la ocupación y lo pendiente de ubicar (Priority: P1)

El operador abre Almacenamiento de su sede. A la izquierda ve los pisos; al centro, el plano de la spec 026 con cada espacio coloreado según su ocupación (verde, amarillo o rojo según los umbrales del espacio) y su porcentaje. Un panel "Por ubicar" lista los residuos recibidos en la sede que aún tienen cantidad fuera del almacenamiento.

**Why this priority**: sin ver lo que hay y lo que falta ubicar no se puede operar nada más.

**Independent Test**: con un descargue cerrado en la sede (un grupo agrupado y otro por residuo), abrir el mapa: los espacios aparecen en verde al 0 % y "Por ubicar" muestra el agrupado como una sola fila y los residuos del otro grupo por separado.

**Acceptance Scenarios**:

1. **Given** una sede con áreas diseñadas, **When** el operador abre el mapa, **Then** ve los pisos, el plano y cada espacio con su ocupación (cantidad, capacidad, porcentaje y color).
2. **Given** un descargue cerrado en la sede, **When** abre "Por ubicar", **Then** ve cada residuo recibido con su nombre (el del agrupado o el del residuo), tratamiento, fecha de recepción y lo que queda por ubicar; un agrupado muestra cuántos generadores y residuos tiene; un residuo por residuo muestra su generador y su solicitud.
3. **Given** un usuario de otra organización o un generador, **When** intenta abrir el mapa o el inventario de la sede, **Then** no lo ve y la respuesta es la misma que si la sede no existiera.
4. **Given** un Técnico ambiental o el staff de EcoLink, **When** abre el mapa, **Then** ve todo pero sin acciones de ingreso, traslado ni salida.

---

### User Story 2 - Ubicar un residuo recibido en un espacio (Priority: P1)

El operador arrastra un residuo de "Por ubicar" a un espacio del plano (o elige el espacio desde el residuo). Un modal pide los kg y, si el espacio es en litros, también los litros. Al confirmar, el espacio muestra el residuo y su nueva ocupación.

**Why this priority**: es la entrada al inventario.

**Independent Test**: ubicar 300 kg de un agrupado de 1.545 kg en un espacio de 1.000 kg: el espacio queda al 30 % en verde y el agrupado queda con 1.245 kg por ubicar.

**Acceptance Scenarios**:

1. **Given** un residuo por ubicar y un espacio en kg con cupo, **When** ubica 300 kg, **Then** el espacio lo muestra con 300 kg y lo pendiente baja 300 kg.
2. **Given** un espacio en litros, **When** ubica un residuo, **Then** debe indicar los kg y los litros; la ocupación del espacio sube en litros.
3. **Given** un espacio con 900 de 1.000 kg, **When** intenta ubicar 200 kg, **Then** se rechaza indicando el cupo disponible (100 kg).
4. **Given** un grupo con 200 kg por ubicar, **When** intenta ubicar 300 kg de un residuo de ese grupo, **Then** se rechaza indicando que solo quedan 200 kg.
5. **Given** un residuo recibido, **When** ubica una parte en un espacio y otra parte en otro, **Then** aparece en ambos y la parte no ubicada sigue en "Por ubicar".
6. **Given** dos operadores ubicando a la vez en el mismo espacio o del mismo grupo, **When** la suma excede la capacidad o lo disponible, **Then** solo se acepta lo que cabe y el otro recibe el rechazo con el cupo real.

---

### User Story 3 - Buscar dónde está un residuo y ver el contenido de los espacios (Priority: P1)

El operador escribe en el buscador el nombre del residuo o del agrupado, el generador, el código de la solicitud o el código del residuo. Los espacios donde está se resaltan en el plano (cambiando de piso si hace falta) y la lista muestra cada ubicación con su cantidad. Buscar un generador encuentra también los agrupados que contienen residuos suyos. Al seleccionar un espacio, la columna derecha muestra su contenido; con la tecla de selección múltiple elige un segundo espacio y la columna se divide en dos.

**Why this priority**: encontrar un residuo es uno de los motivos principales del módulo.

**Independent Test**: con un agrupado repartido en dos espacios de pisos distintos, buscar uno de sus generadores: aparecen las dos ubicaciones del agrupado; al elegir una, el mapa cambia a ese piso y la resalta.

**Acceptance Scenarios**:

1. **Given** residuos almacenados, **When** busca por generador, **Then** ve los residuos de ese generador y los agrupados que lo incluyen, con espacio, piso y cantidad.
2. **Given** un resultado en otro piso, **When** lo elige, **Then** el mapa cambia a ese piso y resalta el espacio.
3. **Given** un espacio seleccionado, **When** mira la columna derecha, **Then** ve cada residuo recibido con su nombre, cantidad (kg y litros si aplica), fecha de ingreso y quién lo ubicó, y el total y el cupo del espacio; un agrupado muestra su número de generadores y residuos.
4. **Given** un espacio seleccionado, **When** selecciona otro con la tecla de selección múltiple, **Then** la columna derecha se divide en dos, una por espacio.

---

### User Story 4 - Trasladar entre espacios arrastrando (Priority: P1)

El operador arrastra un residuo de un espacio a otro (en el plano, o de una columna a la otra cuando hay dos espacios seleccionados). Un modal pide la cantidad a trasladar (kg y litros según los espacios) y muestra el cupo del destino.

**Why this priority**: reorganizar la bodega es la operación diaria; el usuario la pidió con arrastre y modal.

**Independent Test**: trasladar 100 de 300 kg de un espacio a otro: el origen queda con 200 kg, el destino con 100 kg y el historial registra el traslado.

**Acceptance Scenarios**:

1. **Given** un residuo con 300 kg en el espacio A, **When** traslada 100 kg al espacio B, **Then** A queda con 200 kg y B con 100 kg, y el historial registra el traslado con quién y cuándo.
2. **Given** un destino sin cupo suficiente, **When** confirma el traslado, **Then** se rechaza indicando el cupo disponible.
3. **Given** un origen en kg y un destino en litros, **When** traslada, **Then** el modal pide también los litros que entran al destino.
4. **Given** un origen en litros, **When** traslada, **Then** el modal pide los kg y los litros que salen; si saca todos los kg, salen también todos los litros.
5. **Given** un arrastre que suelta el residuo fuera de un espacio o en el mismo espacio, **When** suelta, **Then** no pasa nada.
6. **Given** origen y destino en áreas distintas con otra persona rediseñando una de ellas, **When** ambos guardan, **Then** el traslado y el rediseño no se pisan: uno espera al otro y las reglas de la spec 026 se cumplen con la ocupación real.

---

### User Story 5 - Sacar a tratamiento arrastrando al tratamiento (Priority: P1)

El operador arrastra un residuo almacenado a la zona "Tratar" del mapa. Un modal le deja crear un tratamiento nuevo o elegir uno en proceso de la misma sede y del mismo tratamiento del catálogo, y pide la cantidad en kg (y los litros que salen si el espacio es en litros). Al confirmar, la cantidad sale del espacio y entra al tratamiento.

**Why this priority**: el almacenamiento existe para alimentar el tratamiento.

**Independent Test**: arrastrar 200 kg de un agrupado aún sin distribución a "Tratar" → nuevo tratamiento: el espacio baja 200 kg y el tratamiento queda creado con el agrupado y 200 kg.

**Acceptance Scenarios**:

1. **Given** un residuo almacenado (con o sin distribución), **When** lo arrastra a "Tratar" y crea un tratamiento nuevo con 200 kg, **Then** el tratamiento queda creado con el residuo recibido y 200 kg, y el espacio baja 200 kg.
2. **Given** un tratamiento en proceso de la misma sede y del mismo tratamiento del catálogo, **When** agrega a él el residuo, **Then** la cantidad tratada de ese residuo en el tratamiento sube en lo que salió del espacio.
3. **Given** una cantidad mayor que lo almacenado en ese espacio o que lo que el grupo todavía admite tratar (tope de la spec 028), **When** confirma, **Then** se rechaza indicando el máximo.
4. **Given** un tratamiento en proceso con residuos distintos y una sede que no permite mezclarlos para ese tratamiento, **When** intenta agregar otro residuo, **Then** se rechaza con la regla de Tratamientos (un agrupado cuenta como un solo residuo).

---

### User Story 6 - Tratar desde la pantalla de Tratamientos un residuo almacenado (Priority: P2)

Desde Tratamientos → Pendientes, el usuario crea un tratamiento o agrega residuos a uno. Si algún residuo recibido tiene cantidad almacenada, la pantalla muestra en qué espacios está y pide cuánto sale de cada uno.

**Why this priority**: mantiene el inventario cuadrado cuando no se usa el mapa.

**Independent Test**: crear desde Pendientes un tratamiento con un residuo que tiene 150 kg en un espacio: aparece el paso "¿De qué espacio sale?"; al indicar 150 kg, el espacio queda vacío.

**Acceptance Scenarios**:

1. **Given** un residuo con cantidad almacenada, **When** se agrega a un tratamiento desde Pendientes o se cambia su cantidad, **Then** se muestran sus ubicaciones y se pide cuánto sale de cada una.
2. **Given** un residuo sin cantidad almacenada, **When** se agrega a un tratamiento, **Then** el flujo de Tratamientos no cambia.
3. **Given** las cantidades indicadas por espacio, **When** suman más que la cantidad tratada del residuo, **Then** se rechaza.

---

### User Story 7 - Entregar a otro gestor o registrar una merma (Priority: P2)

Desde el contenido de un espacio, el operador saca un residuo por **entrega a otro gestor** (indica a quién y una referencia) o por **merma o ajuste** (justificación obligatoria). La cantidad sale del espacio y queda en el historial.

**Why this priority**: cierra los casos en que el residuo sale sin tratarse aquí o el inventario no cuadra con la realidad.

**Independent Test**: registrar una merma de 5 kg por humedad: el espacio baja 5 kg y el historial guarda el motivo, la justificación, quién y cuándo.

**Acceptance Scenarios**:

1. **Given** un residuo almacenado, **When** registra una merma de 5 kg con justificación, **Then** el espacio baja 5 kg y queda en el historial.
2. **Given** una merma o entrega sin justificación o destino, **When** confirma, **Then** se rechaza.
3. **Given** una entrega a otro gestor, **When** confirma, **Then** la cantidad sale del espacio con el destino y la referencia registrados, y la cantidad **entregada a otro gestor** del residuo recibido sube en el resumen (spec 028).

---

### User Story 8 - Aviso en la campana por ocupación (Priority: P2)

Cuando un ingreso o traslado hace que un espacio pase a amarillo o a rojo, Operaciones y el Administrador de la organización dueña de la sede reciben una notificación en la campana con el espacio, el área, el piso, la sede y el porcentaje.

**Why this priority**: evita que se llene una bodega sin que nadie lo note.

**Independent Test**: ubicar residuo hasta pasar el 70 % de un espacio: llega un aviso amarillo; seguir hasta el 90 %: llega un aviso rojo; volver a ubicar dentro del rojo: no llega otro.

**Acceptance Scenarios**:

1. **Given** un espacio al 60 %, **When** un ingreso lo deja al 75 %, **Then** llega un aviso de nivel amarillo.
2. **Given** un espacio al 75 %, **When** un ingreso lo deja al 92 %, **Then** llega un aviso de nivel rojo.
3. **Given** un espacio en rojo, **When** otro ingreso lo deja aún en rojo, **Then** no llega otro aviso.
4. **Given** un espacio en rojo que baja a verde por una salida y luego vuelve a subir a rojo, **When** cruza de nuevo, **Then** llega un aviso nuevo.
5. **Given** el aviso desactivado por el staff (spec 023), **When** cruza un umbral, **Then** no se avisa.

---

### User Story 9 - Historial de movimientos (Priority: P3)

Desde un espacio o un residuo recibido, el usuario ve el historial: ingresos, traslados y salidas con fecha, quién, cantidades, origen y destino, y el motivo.

**Why this priority**: trazabilidad y auditoría; no bloquea la operación.

**Independent Test**: tras ubicar, trasladar y tratar un residuo, su historial muestra los tres movimientos en orden.

**Acceptance Scenarios**:

1. **Given** movimientos de un residuo recibido, **When** abre su historial, **Then** los ve en orden cronológico con todos sus datos.
2. **Given** un espacio, **When** abre su historial, **Then** ve las entradas y salidas de ese espacio.

---

### Edge Cases

- **Rediseño con residuos**: un espacio con residuos no cambia de forma ni baja su alto, su capacidad no baja de lo almacenado y no se elimina (regla de la spec 026, que ahora consulta el inventario real).
- **Cambio entre agrupado y por residuo**: no se permite con algo almacenado (Clarification 17).
- **Descargue sin cerrar**: lo pesado pero aún no cerrado no aparece en "Por ubicar" (Clarification 14).
- **Tratado sin pasar por el almacenamiento**: lo que se trata de un residuo directamente (sin salir de un espacio) reduce lo que queda por ubicar de su grupo, porque físicamente ya no está.
- **Tratamiento anulado o residuo quitado del tratamiento** después de salir del almacenamiento: la cantidad vuelve al mismo espacio de donde salió (de cada espacio, lo que salió de él) si cabe; lo que no cabe queda en "Por ubicar". Queda registrado como movimiento de regreso (Clarification 15).
- **Distribución de pesos anulada o confirmada**: no cambia lo almacenado.
- **Entrega a otro gestor o merma**: solo salen del inventario; lo pendiente de tratar no cambia (Clarification 16).
- **Espacio en litros vaciado**: si salen todos los kg de un residuo, salen también todos sus litros.
- **Sede sin áreas diseñadas**: el mapa invita a diseñarlas (si el usuario puede) o informa que no hay áreas; "Por ubicar" sigue visible.
- **Cantidades**: kg y litros con hasta 3 decimales; siempre mayores que cero.
- **Operaciones simultáneas**: dos movimientos sobre el mismo espacio o el mismo residuo no pueden dejar cantidades negativas ni exceder capacidades.

## Requirements *(mandatory)*

### Functional Requirements

**Qué se almacena**

- **FR-001**: Se ubican **residuos recibidos** (spec 028: agrupado o por residuo) de descargues **en plataforma cerrados** en una sede de la organización (gestor o subgestor). Los descargues en gestores externos y los no cerrados no aparecen.
- **FR-002**: La cantidad ubicada la digita el operador: **kg siempre**, y además **litros** si el espacio es en litros. Ambas mayores que cero.
- **FR-003**: Lo **por ubicar** de un grupo es su tope (spec 028) menos lo ingresado desde "Por ubicar", menos lo tratado sin pasar por el almacenamiento (Clarification 18). No se ubica más de eso. Los traslados no cuentan como nuevos ingresos; los regresos por tratamiento anulado que no caben vuelven a "Por ubicar".
- **FR-004**: La distribución de pesos no cambia lo almacenado.

**Capacidad**

- **FR-005**: Un espacio mide su ocupación en su unidad (kg o litros) y **no acepta** un ingreso o traslado que supere su capacidad. El rechazo indica el cupo disponible.
- **FR-006**: La ocupación y el color de cada espacio usan sus umbrales (spec 026): verde por debajo del amarillo, amarillo desde el umbral amarillo, rojo desde el umbral rojo.
- **FR-007**: Cualquier residuo puede compartir espacio con otro.

**Movimientos**

- **FR-008**: Cada estancia de un residuo recibido en un espacio es un registro con cantidad en kg (y litros si aplica), quién y cuándo. Un residuo recibido puede tener varias estancias en distintos espacios.
- **FR-009**: **Traslado**: arrastrando entre espacios, con modal de cantidad; sale del origen y entra al destino en una sola operación, que se cumple completa o no se cumple.
- **FR-010**: **Salida a tratamiento** desde el mapa: crea un tratamiento nuevo o agrega a uno en proceso de la misma sede y el mismo tratamiento del catálogo, con las reglas de Tratamientos (specs 025 y 028: tope del grupo, mezcla, sede habilitada; **sin exigir distribución**). La cantidad que sale del espacio se suma a la cantidad tratada del residuo en ese tratamiento.
- **FR-011**: Si un tratamiento se crea o se completa desde la pantalla de Tratamientos con un residuo que tiene cantidad almacenada, se pide cuánto sale de cada espacio; la suma no supera la cantidad tratada del residuo.
- **FR-012**: **Entrega a otro gestor** (destino y referencia obligatorios) y **merma o ajuste** (justificación obligatoria) sacan la cantidad del espacio. La entrega suma a la cantidad **entregada a otro gestor** del resumen del residuo recibido (spec 028, con su historial).
- **FR-012a**: Si un tratamiento se anula o se le quita un residuo que había salido del almacenamiento, la cantidad vuelve a cada espacio de donde salió si cabe; lo que no cabe queda en "Por ubicar".
- **FR-013**: Ninguna salida o traslado supera lo almacenado de ese residuo en ese espacio. Si en un espacio en litros salen todos los kg del residuo, salen también todos sus litros.
- **FR-014**: Los movimientos no se editan ni se borran; un error se corrige con otro movimiento (traslado o ajuste).
- **FR-015**: Ingresos, traslados y salidas bloquean el grupo del residuo recibido y el área (o las dos áreas, siempre en el mismo orden) mientras escriben, para no chocar con el rediseño de la spec 026, con los tratamientos ni con otros movimientos.

**Consulta**

- **FR-016**: Mapa a pantalla completa por sede: pisos a la izquierda, plano con la ocupación al centro, contenido del espacio seleccionado a la derecha; con dos espacios seleccionados, la columna derecha se divide en dos.
- **FR-017**: Panel **"Por ubicar"** con los residuos recibidos que tienen cantidad por ubicar.
- **FR-018**: **Buscador** por residuo o agrupado, generador (incluye los agrupados que lo contienen), solicitud o código; resalta los espacios y permite saltar al piso.
- **FR-019**: **Historial** de movimientos por espacio y por residuo recibido.
- **FR-020**: La spec 026 ve la ocupación real: un espacio con residuos queda protegido contra el rediseño. La spec 028 cuenta lo almacenado como movimiento para bloquear el cambio entre agrupado y por residuo.

**Avisos**

- **FR-021**: Al pasar un espacio a amarillo o a rojo por un movimiento, se notifica en la campana a Operaciones y Administrador de la organización dueña de la sede. Un aviso por cruce de nivel; si el espacio baja de nivel y vuelve a cruzar, se avisa otra vez. El aviso es un evento administrable (spec 023) y no expone datos de generadores.

**Acceso**

- **FR-022**: Ingresan, trasladan y sacan **Operaciones y Administrador** de la organización dueña de la sede. Consultan además el **Técnico ambiental** y el **staff de EcoLink**. Fuera de ese alcance, la respuesta es la misma que si la sede no existiera.
- **FR-023**: Cada movimiento queda auditado (quién, cuándo, qué, cantidades antes y después).

### Key Entities

- **Residuo recibido** (spec 028): agrupado o por residuo, de un descargue cerrado; pertenece a un grupo con tope.
- **Estancia**: un residuo recibido en un espacio, con cantidad en kg y, si aplica, en litros; activa mientras tenga cantidad.
- **Movimiento**: ingreso, traslado, salida a tratamiento, regreso por tratamiento anulado, entrega a otro gestor o merma; con quién, cuándo, cantidades, origen, destino, motivo y vínculo al tratamiento cuando aplica.
- **Nivel de ocupación del espacio**: verde, amarillo o rojo; se recuerda el último nivel avisado para no repetir avisos.

## Cambios a lo especificado antes

| Fuente | Decía | Esta spec |
|---|---|---|
| D-TRT `waste_storage_placements` | Estancia por residuo (`waste_id`) con `placed_quantity` | Estancia por **residuo recibido** (spec 028), con kg y litros |
| CU-071.8 / `manifest_unload_items.storage_location_id` | Ubicación actual como dato del ítem del manifiesto de descargue | No se usa (prohibido en la API desde la spec 026); la ubicación vive en el inventario |
| D-TRT `final_treatment_completed` / `storage_release_completed_at` | Condición del certificado | Fuera de alcance; el certificado sigue las reglas de la spec 028 |
| Borrador anterior de esta spec | Se guardaba "cada residuo del recorrido" y arrastrar a tratar exigía la distribución confirmada | Se guarda el residuo recibido de la 028 y no se exige distribución |

## Success Criteria *(mandatory)*

### Measurable Outcomes

- **SC-001**: Un operador ubica un residuo recibido en un espacio en menos de 30 segundos desde que abre el mapa.
- **SC-002**: Un operador encuentra en qué espacio(s) está un residuo en menos de 10 segundos.
- **SC-003**: Ningún espacio supera su capacidad y ningún grupo tiene más ubicado que lo disponible (0 casos en pruebas, también con movimientos simultáneos).
- **SC-004**: Ninguna estancia queda con cantidad negativa (0 casos, también con movimientos simultáneos).
- **SC-005**: Al cruzar un umbral llega exactamente un aviso por cruce.
- **SC-006**: Ningún usuario ve el inventario de una organización que no es la suya (salvo el staff, solo lectura).

## Assumptions

- Las specs 026 (diseño) y 028 (residuo recibido) están desplegadas.
- Las cantidades de tratamiento y certificado siguen en kg; los litros solo existen en el inventario.
- El aviso usa la bandeja (spec 022) y el catálogo de avisos administrable (spec 023); no hay correo.
- La pantalla del mapa reutiliza el plano de la spec 026 en modo solo lectura de forma (no se rediseña desde ahí).
- El tratamiento al que se arrastra es de la misma sede del espacio (Clarification 19).
- Fuera de alcance: correo, reglas de compatibilidad, devoluciones al generador, app móvil, lectura de códigos QR o etiquetas, condición de liberación del almacenamiento para el certificado.
