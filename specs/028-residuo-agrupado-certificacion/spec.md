# Feature Specification: Residuo agrupado, resumen de cantidades por etapa y certificación desde lo tratado

**Feature Branch**: `main` (sin rama propia)

**Created**: 2026-11-28

**Status**: Draft

**Input**: User description: "El gestor recibe lo que trae un Subgestor de muchos generadores como un solo residuo agrupado por tratamiento, lo almacena y lo trata por partes sin esperar la distribución de pesos. La distribución solo dice qué certificados emitir (uno por generador) y de cuánto; cada certificado se emite cuando lo tratado alcanza su cantidad. En relación directa, cada residuo se maneja con su nombre."

## Contexto

Un Subgestor puede llevar en un solo descargue residuos de decenas de generadores (por ejemplo, hospitalarios recogidos en farmacias y locales pequeños: 1 kg, 5 kg…). En planta no se pesa generador por generador: se descarga y se pesa **todo lo de un mismo tratamiento** (spec 015, descargue por totales). El gestor maneja ese total como **un solo residuo agrupado**: lo almacena, lo mueve y lo trata por partes, sin ver los residuos de cada generador.

Después, el Subgestor **distribuye** el peso del grupo entre los residuos de sus generadores (spec 020). La distribución no mueve kilos: dice **qué certificados hay que emitir y de cuánto**. El gestor emite cada certificado (uno por solicitud del generador, spec 021) cuando **lo tratado y aún no certificado** del agrupado alcanza su cantidad.

Hoy la plataforma funciona al revés: un residuo solo se puede tratar cuando su distribución está confirmada, porque el tratamiento se registra por residuo de cada generador (spec 025). Esta spec cambia eso. Es requisito del inventario (spec 027), que almacena el residuo agrupado o cada residuo según lo que elija el gestor.

**Ejemplo de referencia** (usuario, 2026-11-28): descargue de incineración pesado en 1.500 kg, conciliado en 1.545 kg y distribuido en A 700, B 320 y C 525. El gestor trata 100 kg el lunes y 400 kg el martes. Con 500 kg tratados puede emitir el certificado de B (320 kg), pero no el de A (700) ni el de C (525). Al final, lo certificado = lo tratado = lo recibido.

## Clarifications

### Session 2026-11-28

1. Q: ¿Cuándo se maneja un grupo del descargue como residuo agrupado y cuándo residuo por residuo? → A: **Lo elige el gestor** para cada grupo (tratamiento + gestor) de un descargue cerrado, con cualquier transportador.
2. Q: ¿Tratar espera la distribución de pesos? → A: **No**. Se trata desde que el descargue está cerrado; la distribución se puede hacer antes, durante o después.
3. Q: ¿Qué es un certificado? → A: Igual que hoy: **uno por solicitud del generador y gestor**, con la **cantidad distribuida completa** de cada residuo. No hay certificados parciales de un residuo.
4. Q: ¿Cuándo se puede emitir un certificado? → A: Cuando, para cada residuo del certificado, el **tratado aún sin certificar** de su agrupado (o del propio residuo, si no está agrupado) **alcanza** su cantidad distribuida. Al emitir, esos kilos quedan comprometidos con ese certificado.
5. Q: Si lo tratado alcanza para varios certificados, ¿quién decide cuál se emite? → A: **El gestor elige** los que quiera, mientras alcance.
6. Q: ¿Qué fechas de tratamiento lleva cada certificado? → A: **Por orden de tratamiento**: los kilos tratados se asignan a los certificados en orden cronológico; cada certificado lleva desde el primer hasta el último día de los tratamientos de los que tomó kilos, y los métodos aplicados de esos tratamientos.
7. Q: ¿Cómo se organiza? → A: **Spec aparte, antes del inventario**; cambia las specs 025 y 021.
8. Q: ¿Cuál es el tope de lo que se trata de un agrupado o grupo? → A: **Lo pesado en planta mientras no haya conciliación acordada ni distribución; después, esa base** (lo conciliado, p. ej. 1.545 kg), para que todo lo distribuido se pueda certificar con kilos tratados reales.
9. Q: En Por residuo, ¿qué pasa si se trató más de lo que luego se distribuyó a ese residuo? → A: **Queda como diferencia**, visible para el gestor y sin certificar; no sirve para otros residuos del grupo.
10. Q: ¿Dónde se ve cuánto lleva un residuo en cada etapa? → A: Cada residuo de una solicitud tiene un **resumen de cantidades por etapa**: inicial, cargada, descargada, conciliada, distribuida, tratada y certificada. Al principio solo existe la inicial; las demás se llenan a medida que avanza el proceso, y cada cambio queda en el **historial** con quién, cuándo, desde qué proceso y el valor anterior. El residuo recibido del gestor (agrupado o por residuo) tiene descargada, conciliada, tratada, certificada y entregada a otro gestor (usuario, 2026-11-28).
11. Q: ¿Qué se llena solo? → A: La cargada es igual a la inicial si no hay registro de cargue; con Subgestor, la descargada es igual a la cargada; la conciliada de cada residuo es igual a su descargada (Clarification 15); sin Subgestor, la distribuida es igual al reparto automático.
12. Q: Sin Subgestor y con varios residuos en un mismo grupo pesado en total, ¿qué descargada queda en cada residuo? → A: **Proporcional a lo cargado** (el mismo reparto de la distribución automática).
13. Q: En un agrupado, ¿cómo se llena la tratada del residuo de cada generador? → A: **Al emitir su certificado**: su tratada y su certificada quedan iguales a lo distribuido. Mientras tanto muestra 0 y el estado del agrupado.
14. Q: ¿Se corrigen a mano? → A: **Solo las de antes de distribuir** (inicial, cargada, descargada y conciliada), con motivo obligatorio, por el Administrador de la organización responsable de esa etapa (generador, transportador o gestor) o el staff de EcoLink. Distribuida, tratada y certificada solo cambian con su proceso (anular la distribución, tratamientos, revocar el certificado).
15. Q: ¿Cómo queda la conciliada de cada residuo cuando se acuerda la conciliación del grupo? → A: **Solo a nivel de grupo**: la conciliada del residuo queda igual a su descargada; la del grupo (y del agrupado) es la acordada.
16. Q: ¿Se puede cerrar saldo más de una vez? → A: **Sí**, varios cierres, cada uno con su cantidad y justificación.
17. Q: En Por residuo, ¿se cierra saldo sin distribución? → A: **No**, exige la distribución confirmada.
18. Q: ¿Qué es la cantidad inicial? → A: **El peso estimado en kg** declarado en la solicitud.
19. Q: ¿Qué pasa con los certificados emitidos antes de Tratamientos (spec 025), que certificaron kilos sin tratar? → A: **Respaldo heredado**. La migración no falla: lo que lo tratado más lo cerrado del lote no cubre queda comprometido con un origen **LEGACY**, sin tratamiento ni cierre, marcado como "emitido antes de Tratamientos". El certificado no cambia, las cuentas del lote cuadran y su disponible no queda negativo. Ese origen solo lo crea la migración, nunca la emisión (usuario, 2026-11-28).
20. Q: Por residuo, si el grupo llegó a su tope y luego se distribuyó más a un residuo de lo que se le trató, ¿puede cerrar su saldo? → A: **Sí: el cierre de saldo no cuenta contra el tope del grupo**. El control duro del grupo queda solo para lo tratado; el cierre se limita al saldo del lote (distribuido − tratado − cerrado). Ejemplo: tope 100, tratado X 70 e Y 30, distribuido X 50 e Y 50; Y cierra 20 kg con justificación y se certifica con las fechas de sus propios tratamientos (usuario, 2026-11-28).
21. Q: ¿Cómo corrige la cargada un transportador que no es el Subgestor (no ve la solicitud)? → A: **Desde la parada de recolección de su recorrido**, donde ya ve los residuos que cargó: solo la etapa LOADED de esos ítems, con motivo, por el ADMINISTRADOR del transportador o el staff de EcoLink, sin exponer nada más de la solicitud. Ahí también lee el historial de la etapa LOADED de los ítems que transportó (usuario, 2026-11-28).
22. Q: ¿Tiene límite el cierre de saldo de un agrupado? → A: **Sí**. OPERACIONES y TÉCNICO cierran hasta el **5 % del tope** del agrupado, sumando todos sus cierres. Por encima, solo cierra el **ADMINISTRADOR** del gestor, con **evidencia adjunta** obligatoria (uno o más archivos, mismo patrón y validación que las evidencias de tratamiento). Queda auditado. En Por residuo no cambia nada (usuario, 2026-11-28, revisión de seguridad M2).

## User Scenarios & Testing *(mandatory)*

### User Story 1 - Elegir agrupado o por residuo en un descargue cerrado (Priority: P1)

Al cerrarse un descargue en su sede, el usuario del gestor ve sus grupos (tratamiento + gestor). Por cada grupo elige **Agrupado** o **Por residuo**. Si elige Agrupado, el grupo aparece en adelante como un solo residuo, con un nombre que propone el sistema ("Agrupado Incineración · DES-…") y que puede cambiar.

**Why this priority**: sin esta elección no existe el residuo agrupado.

**Independent Test**: cerrar un descargue con un grupo de 3 generadores, marcarlo Agrupado: en Tratamientos → Pendientes aparece un solo renglón con el total pesado del grupo.

**Acceptance Scenarios**:

1. **Given** un descargue cerrado en una sede del gestor, **When** el usuario abre sus grupos, **Then** ve cada grupo con tratamiento, cantidad de residuos y generadores, total pesado y la opción Agrupado o Por residuo. La sugerencia inicial es Agrupado si intermedió un Subgestor y Por residuo si no.
2. **Given** un grupo marcado Agrupado, **When** abre Pendientes, **Then** ve un solo residuo con el nombre del agrupado y el total del grupo.
3. **Given** un grupo con algo ya tratado o almacenado, **When** intenta cambiar entre Agrupado y Por residuo, **Then** se rechaza explicando por qué.
4. **Given** un usuario de otra organización, **When** intenta ver o cambiar los grupos, **Then** la respuesta es la misma que si no existieran.

---

### User Story 2 - Tratar por partes sin esperar la distribución (Priority: P1)

El usuario del gestor abre Pendientes y ve los agrupados y los residuos de descargues cerrados con su **saldo por tratar**. Crea un tratamiento con 100 kg del agrupado y lo finaliza; al día siguiente, otro con 400 kg. El saldo baja en cada uno, aunque la distribución todavía no exista.

**Why this priority**: es lo que el gestor necesita para operar sin depender del Subgestor.

**Independent Test**: con un descargue cerrado sin distribución, tratar 100 kg del agrupado: el tratamiento se crea, se finaliza y el saldo del agrupado baja 100 kg.

**Acceptance Scenarios**:

1. **Given** un agrupado de un descargue cerrado sin distribución, **When** crea un tratamiento con 100 kg, **Then** se acepta y el saldo baja al finalizarlo.
2. **Given** un residuo Por residuo sin distribución, **When** lo trata, **Then** se acepta con la cantidad que digite el usuario; lo tratado de todos los residuos del grupo no supera el tope del grupo.
3. **Given** un agrupado con saldo de 200 kg, **When** intenta tratar 300 kg, **Then** se rechaza indicando el saldo.
4. **Given** las reglas actuales de la spec 025 (mismo tratamiento del catálogo, sede habilitada y vigente, mezcla permitida, evidencias, fechas), **When** crea o finaliza un tratamiento, **Then** se siguen aplicando. Un agrupado cuenta como un solo residuo para la regla de mezcla.

---

### User Story 3 - Emitir certificados a medida que alcanza lo tratado (Priority: P1)

En el borrador de un certificado (spec 021), el gestor ve, por cada residuo, de qué agrupado sale, cuánto necesita y cuánto **tratado disponible** tiene ese agrupado. Si alcanza en todos sus residuos, puede emitirlo; si no, el botón explica qué falta. En la bandeja de borradores puede filtrar los que **ya se pueden emitir**.

**Why this priority**: es el resultado que buscan el gestor y el generador.

**Independent Test**: con el ejemplo de referencia y 500 kg tratados: el borrador de B (320) se puede emitir; los de A (700) y C (525) dicen que faltan 200 y 25 kg. Tras emitir B, el disponible del agrupado queda en 180 kg.

**Acceptance Scenarios**:

1. **Given** un agrupado con 500 kg tratados y nada certificado, **When** el gestor abre el borrador de B (320 kg), **Then** puede emitirlo.
2. **Given** el mismo agrupado, **When** abre el de A (700 kg), **Then** no puede emitirlo y ve cuánto falta (200 kg).
3. **Given** B emitido, **When** abre el de C (525 kg), **Then** ve un disponible de 180 kg y que faltan 345 kg.
4. **Given** dos usuarios emitiendo a la vez dos certificados del mismo agrupado, **When** lo disponible solo alcanza para uno, **Then** solo se emite uno y el otro recibe el rechazo con el disponible real.
5. **Given** un certificado con residuos de dos agrupados (por ejemplo, la solicitud se descargó en dos partes), **When** uno de ellos no alcanza, **Then** no se puede emitir y se indica cuál falta.
6. **Given** un certificado emitido que se revoca (spec 021), **When** se revoca, **Then** los kilos que tenía comprometidos vuelven a estar disponibles en su agrupado y el nuevo borrador los vuelve a necesitar al emitirse.

---

### User Story 4 - Fechas y método del certificado por orden de tratamiento (Priority: P1)

Cada certificado imprime las fechas de tratamiento y el método de los tratamientos de los que realmente tomó kilos, asignados en orden cronológico.

**Why this priority**: la fecha de tratamiento es obligatoria en el certificado (spec 021) y debe ser verdadera.

**Independent Test**: agrupado tratado 100 kg el lunes (1–1) y 400 kg el martes (2–2); emitir B (320 kg) y luego, tras tratar 700 kg el jueves, A (700 kg): B lleva lunes a martes; A lleva martes a jueves.

**Acceptance Scenarios**:

1. **Given** tratamientos finalizados del agrupado en orden, **When** se emite un certificado, **Then** toma los kilos disponibles más antiguos primero y su rango de fechas va del inicio del primer tratamiento usado al fin del último.
2. **Given** un tratamiento usado en parte por un certificado, **When** se emite el siguiente, **Then** empieza por lo que quedó de ese tratamiento.
3. **Given** los tratamientos usados por un certificado, **When** se genera el PDF, **Then** lista los métodos aplicados de esos tratamientos.

---

### User Story 5 - Cerrar el saldo de un agrupado (Priority: P2)

Cuando lo tratado de un agrupado no llega al total (por ejemplo, merma por humedad), el gestor cierra el saldo con una justificación, como hoy en la spec 025. Lo cerrado cuenta como disponible para certificar, para que al final lo certificado iguale lo distribuido.

**Why this priority**: sin esto el último certificado de un agrupado con merma nunca podría emitirse.

**Independent Test**: agrupado de 1.545 kg con 1.500 kg tratados; cerrar 45 kg de saldo con justificación: el último certificado (que necesitaba esos 45 kg) se puede emitir y lleva las fechas del último tratamiento.

**Acceptance Scenarios**:

1. **Given** un agrupado con saldo, **When** cierra el saldo con justificación, **Then** el saldo queda en 0 y lo cerrado queda disponible para certificar.
2. **Given** un agrupado sin ningún tratamiento finalizado, **When** intenta cerrar el saldo, **Then** se rechaza (regla actual de la spec 025).

---

### User Story 6 - El generador y el Subgestor ven el avance (Priority: P2)

En la solicitud, el generador y el Subgestor ven por residuo: recibido, en tratamiento, tratado o certificado. Si el residuo está en un agrupado, ven el estado del agrupado ("En tratamiento") sin el detalle de otros generadores.

**Why this priority**: transparencia sin exponer datos de otros generadores.

**Independent Test**: con el agrupado del ejemplo y B certificado: el generador B ve "Certificado"; el A ve "En tratamiento"; ninguno ve cantidades ni nombres de los demás.

**Acceptance Scenarios**:

1. **Given** un residuo de un agrupado en tratamiento, **When** el generador abre su solicitud, **Then** ve "En tratamiento" con las fechas, sin datos de otros generadores.
2. **Given** su certificado emitido, **When** abre la solicitud, **Then** ve "Certificado".

---

### User Story 7 - Resumen de cantidades del residuo con su historial (Priority: P1)

En el detalle de una solicitud, cada residuo muestra su resumen: inicial, cargada, descargada, conciliada, distribuida, tratada y certificada, con lo que aún no ocurre vacío. Un enlace abre el historial de cambios de cada cantidad. El gestor ve el mismo resumen para sus residuos recibidos y agrupados (descargada, conciliada, tratada, certificada y entregada a otro gestor).

**Why this priority**: es la trazabilidad de punta a punta que pidió el usuario y la base para cuadrar todo el proceso.

**Independent Test**: seguir un residuo desde la solicitud (inicial 50 kg) por cargue (48), pesaje (sin Subgestor, 1 solo residuo en el grupo: 47), sin conciliación (conciliada 47 automática), distribución automática (47), tratamiento y certificado: el resumen muestra cada etapa y el historial registra cada cambio con su origen.

**Acceptance Scenarios**:

1. **Given** una solicitud recién creada, **When** se abre el residuo, **Then** solo tiene la cantidad inicial.
2. **Given** un cargue registrado, **When** se marca recogido, **Then** se llena la cargada y queda en el historial.
3. **Given** un descargue con Subgestor, **When** se cierra, **Then** la descargada de cada residuo queda igual a su cargada (automática).
4. **Given** un descargue sin Subgestor con dos residuos cargados de 60 y 40 kg en un grupo pesado en 110 kg, **When** se cierra, **Then** sus descargadas quedan en 66 y 44 kg.
5. **Given** un grupo, con o sin conciliación, **When** se cierra el descargue, **Then** la conciliada de cada residuo queda igual a su descargada; la cantidad acordada se ve en el grupo y en su agrupado (Clarification 15).
6. **Given** un residuo de un agrupado, **When** se emite su certificado, **Then** su tratada y su certificada quedan iguales a su distribuida.
7. **Given** el Administrador del transportador, **When** corrige la cargada de un residuo con un motivo, **Then** el resumen cambia y el historial guarda el valor anterior, el nuevo, el motivo, quién y cuándo.
8. **Given** cualquier usuario, **When** intenta corregir a mano la distribuida, la tratada o la certificada, **Then** se rechaza indicando el proceso que la cambia.
9. **Given** un residuo que vuelve a estar sin certificar porque se revocó su certificado, **When** se revoca, **Then** su certificada vuelve al valor anterior y queda en el historial.

---

### Edge Cases

- **Distribución anulada** (spec 020): sin certificados emitidos se puede anular aunque haya tratamientos (ya no dependen de ella); con certificados emitidos vigentes, primero hay que revocarlos (regla actual).
- **Distribución con más o menos que lo tratado**: lo distribuido define los certificados; lo tratado define cuándo se pueden emitir. El tope pasa de lo pesado a la base conciliada o distribuida cuando existe (Clarification 8). Si la base resulta menor que lo ya tratado, el exceso queda como diferencia, sin certificar.
- **Residuo Por residuo antes de la distribución**: lo tratado de cada residuo se digita; si al distribuir resulta que se trató más de lo distribuido a ese residuo, el excedente queda registrado como diferencia y no se certifica ni sirve a otros residuos (Clarification 9); si se trató menos, falta tratar o cerrar saldo.
- **Residuo con 0 kg distribuidos**: no entra en ningún certificado (regla actual); lo tratado de él queda como diferencia.
- **Gestor externo** (modo externo de la spec 015): no cambia; se sube el certificado del tercero.
- **Tratamiento anulado** después de que sus kilos se usaron en un certificado emitido: no se puede anular un tratamiento finalizado (regla actual, Finalizado es inmutable).
- **Resumen de cantidades**

- **FR-019**: Cada residuo de una solicitud tiene un **resumen de cantidades por etapa** en kg: inicial, cargada, descargada, conciliada, distribuida, tratada y certificada. La inicial sale de la solicitud; las demás quedan vacías hasta que su etapa ocurra.
- **FR-020**: Cada residuo recibido por el gestor (agrupado o por residuo) tiene descargada, conciliada, tratada, certificada y entregada a otro gestor.
- **FR-021**: Cada proceso actualiza su cantidad: cargue (cargada), cierre del descargue (descargada y, si no hay conciliación, conciliada), conciliación acordada (conciliada), distribución confirmada o anulada (distribuida), tratamientos (tratada en Por residuo), emisión o revocación de certificado (certificada, y tratada en agrupado), inventario de la spec 027 (entregada a otro gestor).
- **FR-022**: Valores automáticos: cargada = inicial si no hay registro de cargue; descargada = cargada con Subgestor; sin Subgestor, descargada proporcional a lo cargado dentro del total pesado del grupo; conciliada del residuo = descargada (la acordada se ve en el grupo y en el agrupado); distribuida = reparto automático sin Subgestor; en un agrupado, tratada y certificada = distribuida al emitir el certificado del generador.
- **FR-023**: Cada cambio de una cantidad queda en el **historial**: cantidad, valor anterior y nuevo, origen (proceso o corrección manual), motivo si es manual, quién y cuándo.
- **FR-024**: **Corrección a mano** con motivo obligatorio solo de inicial, cargada, descargada y conciliada, por el Administrador de la organización responsable de esa etapa (generador para la inicial, transportador para cargada, gestor receptor para descargada y conciliada) o el staff de EcoLink. Distribuida, tratada y certificada no se corrigen a mano.
- **FR-025**: El resumen y su historial se ven en el detalle de la solicitud con las mismas reglas de visibilidad de cada parte (el generador y el Subgestor ven su residuo; el gestor ve lo recibido por él; nadie ve datos de otros generadores).

**Datos existentes**: los tratamientos registrados con la spec 025 quedan como tratamientos Por residuo; los certificados emitidos no cambian.
- **Descargue con varios grupos**: cada grupo se elige por separado.
- **Corrección a mano** de una cantidad anterior a la distribución: queda en el resumen y en el historial, pero no cambia los documentos firmados (manifiestos) ni los totales del grupo que usa la recepción; si ya existe una distribución, no la recalcula.
- **Solicitud descargada en partes o en varios gestores**: el resumen suma todas las partes; el historial muestra cada una.
- **Residuo retirado antes de recogerse** (spec 014): conserva la inicial y no avanza.

## Requirements *(mandatory)*

### Functional Requirements

**Agrupado o por residuo**

- **FR-001**: Cada grupo (tratamiento + gestor) de un descargue **en plataforma cerrado** se maneja como **Agrupado** o **Por residuo**, a elección del usuario del gestor receptor. La sugerencia inicial es Agrupado si intermedió un Subgestor y Por residuo si no.
- **FR-002**: Un grupo Agrupado aparece en Tratamientos (y en el inventario de la spec 027) como **un solo residuo**, con un nombre editable que propone el sistema.
- **FR-003**: La elección solo se cambia mientras el grupo no tenga nada tratado ni almacenado.

**Tratamiento**

- **FR-004**: Son **pendientes de tratar** los agrupados y los residuos Por residuo de descargues cerrados con saldo. El saldo es el tope menos lo tratado en tratamientos finalizados menos el saldo cerrado. Ya **no se exige la distribución confirmada** (reemplaza el FR-001 de la spec 025).
- **FR-005**: El **tope** de un grupo es lo pesado en planta mientras no haya conciliación acordada ni distribución, y esa base después (Clarification 8). Lo tratado de un agrupado no supera su tope; lo tratado del conjunto de residuos Por residuo de un grupo no supera el tope del grupo (reemplaza el FR-005 de la spec 025).
- **FR-006**: Siguen vigentes las reglas de la spec 025 sobre catálogo, sede, mezcla, evidencias, fechas, estados, subproductos y cierre de saldo. Un agrupado es un solo residuo para la regla de mezcla.

**Certificación desde lo tratado**

- **FR-007**: El **disponible para certificar** de un agrupado (o de un residuo Por residuo) es lo tratado en tratamientos finalizados más el saldo cerrado, menos lo comprometido en certificados emitidos vigentes.
- **FR-008**: Un certificado (spec 021) se puede **emitir** solo si, para cada uno de sus residuos, el disponible de su agrupado (o del propio residuo) alcanza su cantidad distribuida. Reemplaza el FR-011 de la spec 025.
- **FR-009**: Al emitir, el certificado **compromete** esos kilos tomándolos de los tratamientos finalizados en **orden cronológico** (y del saldo cerrado al final). La emisión es atómica: dos emisiones simultáneas no comprometen más que lo disponible.
- **FR-010**: Las **fechas de tratamiento** del certificado van desde el inicio del primer tratamiento usado hasta el fin del último, y el **método** es la lista de métodos aplicados de esos tratamientos. Reemplaza el FR-012 de la spec 025.
- **FR-011**: Al **revocar** un certificado, sus kilos comprometidos vuelven a estar disponibles.
- **FR-012**: El borrador y la bandeja de certificados muestran, por residuo, el agrupado de origen, lo necesario, lo disponible y lo que falta; la bandeja filtra los borradores **listos para emitir**.
- **FR-012a**: Lo tratado por encima de lo distribuido (en un residuo Por residuo, o en un agrupado cuya base quedó por debajo de lo tratado) se muestra como **diferencia** y no se certifica.
- **FR-013**: El gestor elige qué certificados emite y en qué orden mientras alcance lo disponible.

**Distribución**

- **FR-014**: Se puede anular una distribución con tratamientos registrados si no tiene certificados emitidos vigentes. Reemplaza el FR-013 de la spec 025.

**Consulta y acceso**

- **FR-015**: El generador y el Subgestor ven por residuo: recibido, en tratamiento, tratado o certificado. Si el residuo está en un agrupado, ven el estado del agrupado sin cantidades ni datos de otros generadores.
- **FR-016**: Elegir Agrupado o Por residuo y renombrar el agrupado lo pueden hacer Operaciones y Administrador del gestor receptor. El resto de permisos no cambia.
- **FR-017**: Cada elección, cambio de nombre, compromiso y liberación de kilos queda auditada.

**Datos existentes**

- **FR-018**: Los grupos ya cerrados quedan **Por residuo**, y sus tratamientos actuales se conservan. Los certificados emitidos no cambian; para ellos se registran como comprometidos los kilos que ya certificaron. El resumen de cantidades se llena para los residuos existentes con los datos que ya hay, y su historial arranca con una entrada "carga inicial".

### Key Entities

- **Grupo del descargue**: tratamiento + gestor de un descargue cerrado, con total pesado y, si existe, base de distribución. Tiene modo Agrupado o Por residuo y, si es agrupado, nombre.
- **Agrupado**: el grupo manejado como un solo residuo para tratar y almacenar.
- **Tratamiento**: igual que en la spec 025, pero sus entradas son agrupados o residuos de descargues cerrados, no líneas de distribución.
- **Resumen de cantidades**: por residuo de solicitud (y por residuo recibido), una cantidad por etapa.
- **Historial de cantidades**: cada cambio con valor anterior, nuevo, origen, motivo, quién y cuándo.
- **Compromiso de certificado**: kilos de un tratamiento (o del saldo cerrado) asignados a un certificado emitido.

## Cambios a lo especificado antes

| Spec | Decía | Esta spec |
|---|---|---|
| 025 FR-001 | Pendientes = residuos de distribuciones confirmadas | Pendientes = agrupados y residuos de descargues cerrados |
| 025 FR-005 | Tratado ≤ distribuido por residuo | Tratado ≤ tope del agrupado o del grupo |
| 025 FR-011 | Emitir exige todos los residuos tratados (tratado + cerrado = distribuido) | Emitir exige disponible suficiente en cada agrupado o residuo |
| 025 FR-012 | Fechas: primer inicio y último fin de todos los tratamientos del residuo | Fechas de los tratamientos usados por el certificado, en orden cronológico |
| 025 FR-013 | No se anula una distribución con tratamientos | Se anula si no tiene certificados emitidos vigentes |
| 021 | Un certificado por solicitud y gestor con lo distribuido | Sin cambio en lo que ampara; cambia cuándo se puede emitir |

## Success Criteria *(mandatory)*

### Measurable Outcomes

- **SC-001**: El gestor puede tratar un descargue de un Subgestor el mismo día que lo cierra, sin esperar la distribución.
- **SC-002**: Ningún agrupado tiene más kilos comprometidos en certificados que tratados más cerrados (0 casos en pruebas, también con emisiones simultáneas).
- **SC-003**: Cuando todos los certificados de un agrupado están emitidos y su saldo está en 0, lo certificado iguala lo distribuido.
- **SC-004**: Las fechas de cada certificado corresponden a tratamientos reales de los que tomó kilos (verificable en el 100 % de los casos de prueba).
- **SC-006**: Para cualquier residuo, el usuario ve en un solo lugar sus cantidades de todas las etapas y quién cambió cada una (100 % de los residuos con historial desde su creación o desde la carga inicial).
- **SC-005**: Ningún generador ve cantidades ni nombres de otros generadores del mismo agrupado.

## Assumptions

- La distribución de pesos (spec 020) no cambia: sigue siendo manual con Subgestor y automática sin él.
- La cantidad del certificado sigue siendo la distribuida y confirmada.
- Solo cuentan como tratados los tratamientos finalizados (spec 025).
- Los datos existentes están en staging y en local; la migración no requiere ventana especial.
- Fuera de alcance: certificados parciales de un mismo residuo, cambio del agrupado después de tratar, unir grupos de descargues distintos en un mismo agrupado.
