# Feature Specification: Conciliación de pesos de descargue

**Feature Branch**: `main` (sin rama propia, como las specs 004–018)

**Created**: 2026-11-21

**Status**: Draft

**Input**: User description: "Conciliación de pesos de descargue (CU-073). Después vendrán la distribución de pesos entre residuos y generadores y luego los certificados. Decisiones del usuario del 2026-11-21 (no reabrir): se concilia por grupo tratamiento + gestor; solo los grupos fuera de tolerancia; cualquiera de las dos partes abre proponiendo una cantidad, la otra acepta o rechaza contraproponiendo, hasta que una acepte; con gestor externo o misma organización concilia una sola parte; la cantidad acordada se guarda aparte; sin plazo y sin cancelación; actúan Administrador, Operaciones y Logística; el staff solo consulta; motivo en texto libre; avisos en el Inicio y por correo; la conciliación masiva (CU-074) queda fuera."

## Contexto

La spec 015 (descargue por totales) registra, en cada punto de descargue de un recorrido, lo que el transportador declara que descarga y lo que la báscula de la planta recibe, agrupado por **tratamiento + gestor**. Por ejemplo: "Incineración · Veolia: declarado 500 kg, recibido 470 kg, diferencia −6 %". Cada gestor configura un porcentaje de tolerancia. Si la diferencia lo supera, el grupo queda marcado como **"requiere conciliación"**. Aun así, el descargue se cierra y el manifiesto de descargue (MDE) se genera con el peso de báscula.

Hoy esa marca no tiene salida: nadie puede resolver la diferencia dentro de la plataforma. El Inicio (spec 017) solo cuenta los grupos fuera de tolerancia de los últimos 30 días. Esta funcionalidad permite que las dos partes (la organización transportadora y la organización que recibió y pesó) acuerden una **cantidad conciliada** por cada grupo fuera de tolerancia, con motivo, evidencias y un historial completo.

La cantidad conciliada será la base de dos procesos posteriores, que quedan **fuera de esta spec**:
1. La **distribución de pesos** entre los residuos y Generadores del grupo.
2. La **generación de certificados** (CU-042; CU-073.8, "habilitar generación de certificado").

**Relación con la documentación**: los CU-073.1–073.7 y 073.9 describen la conciliación, pero suponen una conciliación **por residuo** (`waste_service_request_item_id`) y comparan cuatro cantidades (declarada por el Generador, cargada, recibida y pesada). El módulo nunca pasó por la migración de diseño: no tiene decisiones D-CNC, ni sección en la Matriz CRUD, ni máquina de estados formal, y los estados de Notion no tienen transiciones definidas. Las decisiones del usuario del 2026-11-21 (Clarifications) **reemplazan explícitamente** estos puntos:
- la unidad de conciliación (grupo y no residuo);
- quiénes son las partes;
- la máquina de estados;
- el tratamiento del gestor externo.

Las reglas locales RN-CNC-* se aplican en todo lo que no contradigan esas decisiones (ver "Trazabilidad con CU-073").

## Clarifications

### Session 2026-11-21

1. Q: ¿Sobre qué unidad se concilia? → A: Por **grupo tratamiento + gestor** de cada descargue (lo que la spec 015 ya mide). La distribución a residuos y Generadores se hace después, sobre la cantidad acordada.
2. Q: ¿Quién abre la conciliación y cómo se cierra? → A: **Cualquiera de las dos partes** la abre proponiendo una cantidad. La otra acepta, o rechaza y **está obligada a contraproponer** otra cantidad con motivo. Se alterna hasta que una de las dos acepte la última propuesta de la otra.
3. Q: ¿Y con un gestor externo (fuera de EcoLink), o si transportadora y receptora son la misma organización? → A: **Concilia una sola parte**: registra la cantidad acordada con motivo y evidencia, sin aceptación de otra.
4. Q: ¿Qué descargues se pueden conciliar? → A: **Solo los grupos fuera de tolerancia**. Los demás quedan aceptados con el peso de báscula.
5. Q: ¿Qué efecto tiene la cantidad acordada? → A: **Se guarda aparte**. El MDE, la recepción y el peso de báscula no cambian. El grupo queda conciliado y la cantidad acordada será la base de la distribución y del certificado.
6. Q: ¿Hay plazo para conciliar? → A: **No, por ahora.** Queda pendiente hasta que se acuerde, y el Inicio muestra los pendientes sin ventana de días.
7. Q: ¿Se puede cancelar una conciliación abierta? → A: **No.** Una vez abierta solo termina en "Acordada".
8. Q: ¿Qué roles actúan? → A: **Administrador, Operaciones y Logística** de cada parte. El **staff de EcoLink solo consulta**.
9. Q: ¿El motivo es texto libre o una lista? → A: **Texto libre**, como en D-RCP-03, más evidencias adjuntas opcionales.
10. Q: ¿Cómo se entera la otra parte? → A: Por la **tarjeta de pendientes del Inicio** y por **correo** a los usuarios con permiso de la otra organización cuando le toca responder. Al aceptarse, se avisa a quien hizo la propuesta aceptada.
11. Q: ¿Entra la conciliación masiva (CU-074)? → A: **No**, va en otra spec.

## User Scenarios & Testing *(mandatory)*

### User Story 1 - Proponer y acordar la cantidad de un grupo fuera de tolerancia (Priority: P1)

Un usuario de la organización transportadora, o de la organización que recibió y pesó, ve el grupo "Incineración · Veolia" marcado como fuera de tolerancia y abre su conciliación. Ve el comparativo (cargado, declarado, recibido en báscula, diferencia en kg y %, y tolerancia aplicada), propone una cantidad conciliada, escribe el motivo y, si quiere, adjunta evidencias. La otra organización recibe el aviso y responde de una de dos maneras:
- **acepta** la propuesta, y el grupo queda conciliado con esa cantidad;
- **la rechaza contraproponiendo** otra cantidad con su motivo, y le toca responder a la primera organización.

Esto se repite hasta que una de las dos acepte.

**Why this priority**: Es el núcleo de la funcionalidad. Sin ella, la marca "requiere conciliación" no tiene salida, y la distribución y los certificados no tienen una cantidad definitiva sobre la cual trabajar.

**Independent Test**: Con un descargue cerrado que tenga un grupo fuera de tolerancia entre dos organizaciones de la plataforma: el transportador propone 480 kg, el gestor contrapropone 470 kg y el transportador acepta. Se comprueba que el grupo queda conciliado en 470 kg, que el MDE y el peso de báscula no cambiaron y que el historial muestra las dos propuestas.

**Acceptance Scenarios**:

1. **Given** un grupo fuera de tolerancia sin conciliación, en un descargue cerrado, **When** un usuario autorizado de cualquiera de las dos partes propone una cantidad con motivo, **Then** se crea la conciliación en estado "Abierta", esperando respuesta de la otra parte, con la propuesta como primera entrada del historial.
2. **Given** una conciliación que espera respuesta de mi organización, **When** acepto la última propuesta, **Then** la conciliación queda "Acordada" con esa cantidad, la fecha y quién aceptó, y ya no admite más cambios.
3. **Given** una conciliación que espera respuesta de mi organización, **When** la rechazo, **Then** el sistema me exige proponer una cantidad distinta de la rechazada y un motivo, y ahora la conciliación espera respuesta de la otra parte.
4. **Given** una conciliación que espera respuesta de la otra organización, **When** intento aceptar o contraproponer, **Then** el sistema no lo permite porque no es mi turno.
5. **Given** un grupo que ya tiene una conciliación (abierta o acordada), **When** alguien intenta abrir otra, **Then** el sistema lo rechaza y lleva a la existente.
6. **Given** un grupo dentro de tolerancia, o un descargue que todavía no está cerrado, **When** alguien intenta abrir una conciliación, **Then** el sistema lo rechaza.
7. **Given** una conciliación acordada, **When** se consulta el MDE o la recepción del descargue, **Then** el peso de báscula y el documento son exactamente los mismos de antes de conciliar.

---

### User Story 2 - Ver qué está pendiente de conciliar y qué espera mi respuesta (Priority: P1)

Un usuario de Logística, Operaciones o Administración entra a "Conciliación de pesos" y ve:
- los grupos fuera de tolerancia de su organización que **aún no tienen conciliación**;
- las conciliaciones que **esperan su respuesta**;
- las que **esperan respuesta de la otra parte**;
- las **acordadas**.

Puede filtrar por la otra organización, la sede de descargue y las fechas. El Inicio muestra cuántas conciliaciones esperan respuesta de su organización y cuántos grupos fuera de tolerancia están sin conciliar, sin límite de días.

**Why this priority**: Sin una bandeja, ni el aviso ni la conciliación sirven: hay que poder encontrar qué falta. Comparte prioridad con US1 porque juntas forman el mínimo usable.

**Independent Test**: Con datos de varias organizaciones, comprobar que cada usuario ve solo los grupos y conciliaciones donde su organización es parte, en la pestaña correcta, y que los contadores del Inicio coinciden con la bandeja.

**Acceptance Scenarios**:

1. **Given** grupos fuera de tolerancia de mi organización sin conciliación, **When** abro la bandeja, **Then** los veo en "Por conciliar", con recorrido, fecha de pesaje, sede de descargue, tratamiento, gestor, la otra organización, declarado, recibido, diferencia y tolerancia.
2. **Given** conciliaciones abiertas, **When** abro la bandeja, **Then** las que esperan a mi organización están en "Esperan mi respuesta" y las que esperan a la otra en "Esperan a la otra parte".
3. **Given** un grupo o una conciliación entre otras dos organizaciones, **When** un usuario de una tercera organización intenta verla o actuar, por listado o por enlace directo, **Then** recibe exactamente la misma respuesta de "no existe" que si no existiera.
4. **Given** una conciliación que espera a mi organización, **When** entro al Inicio, **Then** la tarjeta de pendientes la cuenta y su enlace me lleva a la pestaña "Esperan mi respuesta".
5. **Given** el staff de EcoLink, **When** abre la bandeja, **Then** ve las conciliaciones y los grupos de todas las organizaciones, pero no puede proponer, aceptar ni contraproponer.

---

### User Story 3 - Conciliar sin contraparte en la plataforma (Priority: P2)

Cuando el descargue fue en la planta de un **gestor externo** (gestor de referencia que no usa EcoLink, modo externo de la spec 015), o cuando la organización transportadora y la receptora son la **misma organización**, un usuario autorizado de esa organización registra directamente la cantidad conciliada. Debe dar un motivo y adjuntar al menos una evidencia (por ejemplo, el acta o el correo del gestor externo). La conciliación queda "Acordada" en un solo paso.

**Why this priority**: Los descargues en gestores externos son frecuentes (spec 015), y sin esta vía sus grupos fuera de tolerancia nunca quedarían conciliados.

**Independent Test**: Con un descargue externo fuera de tolerancia, el transportador registra 455 kg con motivo y un PDF. Se comprueba que queda "Acordada" sin esperar respuesta y que el historial muestra una sola entrada, marcada como "conciliación de una sola parte".

**Acceptance Scenarios**:

1. **Given** un grupo fuera de tolerancia de un descargue en gestor externo, **When** un usuario autorizado del transportador registra la cantidad con motivo y al menos una evidencia, **Then** la conciliación queda "Acordada" de inmediato.
2. **Given** el mismo caso sin evidencia adjunta, **When** intenta registrar, **Then** el sistema lo rechaza indicando que la evidencia es obligatoria en la conciliación de una sola parte.
3. **Given** un descargue donde transportadora y receptora son la misma organización, **When** un usuario autorizado de esa organización concilia, **Then** se aplica la misma vía de una sola parte.

---

### User Story 4 - Consultar el detalle y la línea de tiempo de una conciliación (Priority: P2)

Cualquiera de las dos partes, y el staff, abre una conciliación y ve:
- el encabezado: recorrido, descargue, sede, tratamiento, gestor, las dos organizaciones y el estado;
- el comparativo del grupo;
- cada propuesta en orden, con cantidad, motivo, organización, usuario, fecha, si fue aceptada o rechazada, y sus evidencias;
- la cantidad acordada final;
- la línea de tiempo de eventos (abierta, contrapropuesta, acordada).

Puede descargar las evidencias.

**Why this priority**: Da trazabilidad ante auditorías y desacuerdos posteriores (RTX-004), y es lo que se consultará al distribuir y al certificar.

**Independent Test**: Después del escenario de US1, abrir el detalle con un usuario de cada parte y con staff, y comprobar que los tres ven las mismas propuestas, motivos, evidencias y cantidad acordada.

**Acceptance Scenarios**:

1. **Given** una conciliación acordada tras varias propuestas, **When** una de las partes abre el detalle, **Then** ve todas las propuestas en orden cronológico, con quién propuso, el motivo, las evidencias y cuál fue aceptada.
2. **Given** una evidencia adjunta a una propuesta, **When** una de las partes la descarga, **Then** obtiene el archivo original. Un usuario ajeno a las dos partes no puede descargarla.

---

### Edge Cases

- **Respuestas simultáneas**: dos usuarios de la misma organización aceptan o contraproponen a la vez. Solo se aplica la primera acción. La segunda recibe un aviso de que la conciliación cambió y debe recargar.
- **Propuesta igual a la rechazada**: al rechazar no se puede contraproponer la misma cantidad que se rechaza.
- **Proponer el peso de báscula**: es válido. Una parte puede proponer que la cantidad conciliada sea exactamente lo recibido, o exactamente lo declarado.
- **Cantidades válidas**: la cantidad propuesta es en kg, con hasta 3 decimales, y debe ser mayor o igual a 0. Se acepta la coma como separador decimal. Una cantidad mayor que lo cargado se permite con advertencia, porque puede haber residuos que viajaron sin peso registrado (spec 015).
- **Descargue con remanente** (descargue parcial): se concilia lo **declarado a descargar en ese punto**, no lo cargado. El remanente sigue su propio curso.
- **Grupo cuyo gestor no es la receptora**: en recolecciones mixtas el grupo puede ser de un gestor distinto de la organización que recibió y pesó (spec 015). La contraparte es siempre la **organización receptora**, que es la que pesó.
- **Descargue anulado o corregido**: mientras la recepción no está cerrada (por ejemplo, durante un "re-pesaje" de la spec 015), no se puede abrir una conciliación. Una vez cerrada, la recepción es inmutable.
- **Organización o usuario desactivado** durante una conciliación abierta: la conciliación sigue abierta. Otro usuario autorizado de esa organización puede responder. Si la organización está inactiva, sus usuarios no pueden actuar, y queda en espera (ver ECO-424).
- **Grupos fuera de tolerancia anteriores al despliegue**: aparecen en "Por conciliar", sin límite de antigüedad.
- **Ninguna parte con usuarios autorizados activos**: la conciliación queda en espera. El staff la ve, pero no la destraba (Clarification 8).

## Requirements *(mandatory)*

### Functional Requirements

**Elegibilidad y partes**

- **FR-001**: Solo se puede conciliar un grupo tratamiento + gestor marcado "requiere conciliación" en un descargue **cerrado**. Cada grupo admite **una sola** conciliación (CU-073.1 FA-02, RN-CNC-001 adaptada: aplica también a descargues externos sin MDE).
- **FR-002**: Las partes de la conciliación son la **organización transportadora** del recorrido (Subgestor, o Generador que se transporta a sí mismo) y la **organización receptora** del descargue (la que pesó o, en modo externo, el gestor de referencia).
- **FR-003**: Si la receptora es un gestor externo (modo externo de la spec 015), o si transportadora y receptora son la misma organización, la conciliación es **de una sola parte** (FR-011). En los demás casos es **bilateral** (FR-005 a FR-010). RN-CNC-005 (organizaciones distintas) se aplica solo a la conciliación bilateral.

**Conciliación bilateral**

- **FR-004**: La bandeja calcula el turno a partir de la última propuesta: espera respuesta de la parte que **no** la hizo.
- **FR-005**: Un usuario autorizado de cualquiera de las dos partes abre la conciliación con una **propuesta**: cantidad conciliada, motivo en texto libre obligatorio (RN-CNC-004, D-RCP-03) y evidencias opcionales (RN-CNC-016). La conciliación queda **Abierta**, esperando a la otra parte.
- **FR-006**: Solo la parte a la que le toca responder puede actuar. Tiene dos opciones:
  - **Aceptar** la última propuesta de la otra parte (FR-008).
  - **Rechazarla con contrapropuesta** (FR-007).
- **FR-007**: Rechazar exige una contrapropuesta con una cantidad **distinta** de la rechazada, motivo obligatorio y evidencias opcionales. La propuesta rechazada queda marcada como rechazada en el historial, y el turno pasa a la otra parte.
- **FR-008**: Al aceptar, la conciliación pasa a **Acordada**. Queda registrada la cantidad acordada (igual a la propuesta aceptada), la fecha, el usuario y la organización que aceptó (RN-CNC-009, RN-CNC-010).
- **FR-009**: Una conciliación abierta **no se cancela ni se retira**, y no tiene plazo de vencimiento.
- **FR-010**: Una conciliación **Acordada es inmutable**: no se agregan propuestas ni evidencias, y no cambia la cantidad (RN-CNC-015).

**Conciliación de una sola parte**

- **FR-011**: En la conciliación de una sola parte, un usuario autorizado de la organización transportadora (o de la organización única) registra en un solo paso la cantidad conciliada, el motivo obligatorio y **al menos una evidencia obligatoria**. La conciliación queda Acordada de inmediato y marcada como "de una sola parte".

**Efecto y datos**

- **FR-012**: Conciliar **no modifica** el MDE, la recepción, el peso de báscula, la diferencia calculada ni la tolerancia copiada del descargue. La cantidad acordada se guarda en la conciliación y queda disponible como **cantidad conciliada del grupo** para la distribución de pesos y los certificados futuros (RN-CNC-012, RN-127).
- **FR-013**: El sistema conserva la referencia al grupo, a la recepción, al recorrido y, si existe, al MDE. También guarda una copia fija de las cantidades del comparativo al abrir: cargado, declarado, recibido, diferencia kg y %, y tolerancia (CU-073.2).
- **FR-014**: Cada conciliación tiene un número de referencia legible, único y consecutivo por año (por ejemplo, CNC-2026-000001).

**Visibilidad, permisos y auditoría**

- **FR-015**: Pueden **proponer, aceptar y contraproponer** los usuarios con rol Administrador, Operaciones o Logística de cada parte, mediante un permiso de conciliación propio. Pueden **consultar** esos mismos roles y el staff de plataforma. El staff no puede actuar.
- **FR-016**: Una conciliación, o un grupo por conciliar, solo es visible para las dos organizaciones del grupo y para el staff. Para cualquier otro usuario, el listado no la muestra y el acceso directo responde con el mismo "no existe" que un identificador inexistente (CU-073.9 FA-02).
- **FR-017**: Las evidencias se aceptan en PDF o imagen (JPG/PNG), con el mismo tamaño máximo que el comprobante de descargue de la spec 015. Solo las dos partes y el staff las descargan. Se permiten archivos repetidos: no se rechaza por contenido duplicado, a diferencia de lo que pedía CU-073.6 FA-02 (ver Trazabilidad).
- **FR-018**: Cada acción queda auditada con usuario, organización, fecha, cantidad y motivo, y aparece en la línea de tiempo del detalle (RN-CNC-025):
  - abrir;
  - contraproponer;
  - aceptar;
  - conciliar de una sola parte;
  - adjuntar evidencia.
- **FR-019**: Si dos acciones compiten sobre la misma conciliación, solo se aplica la primera. La segunda se rechaza con un mensaje para recargar.

**Bandeja, detalle e Inicio**

- **FR-020**: La bandeja "Conciliación de pesos" tiene cuatro pestañas: **Por conciliar** (grupos fuera de tolerancia sin conciliación), **Esperan mi respuesta**, **Esperan a la otra parte** y **Acordadas**. Se puede filtrar por la otra organización, la sede de descargue y el rango de fechas de pesaje. Para el staff, las dos pestañas de turno se reemplazan por una sola, **Abiertas**.
- **FR-021**: El detalle muestra:
  - el encabezado y el comparativo (FR-013);
  - el historial de propuestas (cantidad, motivo, organización, usuario, fecha, estado aceptada/rechazada/pendiente y evidencias);
  - la cantidad acordada;
  - la línea de tiempo;
  - las acciones que correspondan al turno y al rol del usuario.
- **FR-022**: Desde el detalle del descargue y del recorrido (spec 015), cada grupo fuera de tolerancia muestra su estado de conciliación ("Por conciliar", "Conciliación abierta" o "Acordada: X kg") con un enlace a la conciliación. El manifiesto de descargue conserva la marca general "Pendiente de conciliación", porque se arma desde su copia congelada.
- **FR-023**: La tarjeta de pendientes del Inicio (spec 017) deja de contar los fuera de tolerancia de los últimos 30 días y pasa a mostrar, sin ventana de días:
  - las conciliaciones que **esperan respuesta de mi organización**;
  - los grupos **por conciliar** de mi organización.

  Cada contador enlaza a su pestaña. Aplica a los dos lados (transportador y receptora).

**Avisos**

- **FR-024**: Al abrir una conciliación bilateral o contraproponer, se envía un correo a los usuarios activos con permiso de conciliación de la organización a la que le toca responder. El correo indica el grupo, la cantidad propuesta y un enlace al detalle, y no adjunta evidencias. Al aceptarse, se envía un correo a quien hizo la propuesta aceptada.
- **FR-025**: Si el correo no se puede enviar, la acción de conciliación igual se completa. El aviso del Inicio no depende del correo.

### Key Entities *(include if feature involves data)*

- **Conciliación**: el acuerdo sobre la cantidad de un grupo tratamiento + gestor fuera de tolerancia. Tiene:
  - número de referencia;
  - grupo, recepción, recorrido y MDE asociados;
  - organización transportadora y organización receptora;
  - tipo (bilateral o de una sola parte);
  - estado (Abierta o Acordada);
  - organización a la que le toca responder;
  - copia fija del comparativo;
  - cantidad acordada, fecha y usuario y organización que acordaron;
  - quién la abrió.

  Corresponde a `conciliations` del esquema, con las adaptaciones de unidad y partes de esta spec.
- **Propuesta de conciliación**: cada cantidad propuesta dentro de una conciliación, en orden. Tiene cantidad, motivo, organización y usuario que propone, fecha, estado (pendiente, aceptada o rechazada) y, si fue rechazada, quién la rechazó y cuándo. Reemplaza al "mensaje de disputa" (`conciliation_messages`, que no tiene DDL) de CU-073.5.
- **Evidencia de conciliación**: un archivo (PDF o imagen) adjunto a una propuesta, en el almacén de archivos existente (RN-CNC-016).
- **Grupo de descargue** (existente, spec 015): agrega su estado de conciliación, derivado (sin conciliación, abierta o acordada), y la cantidad conciliada cuando la hay.

## Trazabilidad con CU-073 y desvíos aprobados

| Fuente | Qué dice la documentación | Qué hace esta spec |
|---|---|---|
| CU-073.1, RN-CNC-001 | Solo se concilia lo que tiene MDE | También se concilian descargues externos sin MDE, con su comprobante (Clarification 3) |
| CU-073.2, RN-CNC-002/003 | Comparativo por residuo de declarado, cargado, recibido y pesado | Comparativo por grupo: cargado, declarado a descargar, recibido, diferencia y tolerancia (Clarification 1) |
| CU-073.3, RN-CNC-008 | Estado "En disputa" con al menos una discrepancia | No hay estado de disputa: Abierta con turno, y Acordada (Clarification 2) |
| CU-073.4, RN-CNC-004 | Motivo obligatorio por discrepancia, catálogo pendiente | Motivo de texto libre obligatorio por propuesta (Clarification 9) |
| CU-073.5, RN-CNC-017 | Hilo de mensajes y disputa, con plazo y escalamiento pendientes | Propuestas alternadas con motivo, sin plazo ni escalamiento (Clarifications 2 y 6) |
| CU-073.6 FA-02 | Rechazar evidencias duplicadas por hash | Se permiten repetidas: los documentos no son únicos (corrección vigente del almacén de archivos) |
| CU-073.7, RN-CNC-009/010/015 | Cantidad acordada, inmutable | Igual, por grupo |
| CU-073.7, RN-CNC-013 frente a RN-128 | Inconsistencia pendiente entre cantidad certificada y cantidad tratada | **Sigue abierta**: se resuelve en la spec de certificados, no aquí |
| CU-073.8, RN-CNC-014 | Habilitar el certificado | Fuera de alcance: la cantidad conciliada queda disponible (FR-012) |
| CU-073.9 | Consulta con línea de tiempo y visibilidad para la contraparte | Igual (US4, FR-016) |
| CU-074 | Conciliación masiva | Fuera de alcance (Clarification 11) |
| Notion "Catálogos y Estados" | 7 estados (ABI, REV, CONTRA, NEG, ACO, RECH, CERR) | Se cargan en el motor de workflow solo 2 estados (Abierta y Acordada), y el turno va aparte (decisión del usuario, 2026-11-22). Los demás se agregan con configuración si la distribución o el certificado los piden; **actualizar Notion** al cerrar la spec |

## Success Criteria *(mandatory)*

### Measurable Outcomes

- **SC-001**: El 100 % de los grupos fuera de tolerancia entre organizaciones de la plataforma se puede llevar a "Acordada" sin salir de EcoLink, con el historial completo de propuestas.
- **SC-002**: Un usuario encuentra en la bandeja o en el Inicio una conciliación que espera su respuesta y la responde en menos de 2 minutos.
- **SC-003**: En el 100 % de las conciliaciones acordadas, el MDE y el peso de báscula del descargue quedan idénticos a los de antes de conciliar.
- **SC-004**: Ningún usuario ajeno a las dos organizaciones de un grupo puede ver ni deducir la existencia de su conciliación o de sus evidencias.
- **SC-005**: Cada propuesta, aceptación y conciliación de una sola parte queda en la auditoría y en la línea de tiempo, con usuario, organización, fecha, cantidad y motivo.
- **SC-006**: Cuando le toca responder, la otra parte ve el aviso en el Inicio y recibe el correo en menos de 5 minutos. Los 5 minutos son el mismo margen de actualización que ya tiene el Inicio (aclaración 19 de la spec 017); con "Actualizar", el aviso aparece de inmediato.

## Assumptions

- La cantidad conciliada se expresa en **kg**, la unidad del descargue de la spec 015.
- La **contraparte** es siempre la organización **receptora** que pesó, aunque el gestor del tratamiento del grupo sea otra organización (recolecciones mixtas, spec 015).
- Los **Generadores** cuyos residuos van en el grupo **no son parte** de la conciliación, ni la ven en esta spec. Su participación llega con la distribución y los certificados.
- En la conciliación de una sola parte con gestor externo, el usuario autorizado es de la organización **transportadora**, porque la receptora no usa la plataforma.
- El permiso de conciliación se asigna a los roles Administrador, Operaciones y Logística de **todas** las organizaciones. Que una organización actúe como transportadora o como receptora en un descargue concreto se deduce de ese descargue, no del rol.
- El correo se envía en segundo plano, con la infraestructura de notificaciones existente.
- La **distribución de pesos**, los **certificados** y la **conciliación masiva** dependen de esta spec, pero quedan fuera de ella.
- La conciliación no reemplaza ni cambia la tolerancia de cada gestor (spec 015, US5).
