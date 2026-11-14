# Feature Specification: Horas de llegada y salida por punto del recorrido, y residuo adicional en el punto

**Feature Branch**: `014-horas-llegada-salida` (se trabaja sobre `main`, como en las specs 004–013)

**Created**: 2026-11-11

**Status**: Draft

**Input**: User description: "Spec 014 — Horas de llegada y salida por punto del recorrido de recolección", con las decisiones del usuario del 2026-11-11.

## Contexto

Estado verificado en el código el 2026-11-11:

- **Recorrido** (spec 012): tiene un punto de inicio (la sede de partida del vehículo), puntos de recolección (uno por Generador y sede) y puntos de descargue en planta. Sus estados son Borrador → Confirmado → En ruta → Finalizado, y además Cancelado. Lo opera el usuario LOGÍSTICA del transportador desde la web, también en el celular.
- **Horas que se guardan hoy**: cuándo se puso el recorrido En ruta, cuándo se finalizó y cuándo se marcó cada punto (Recogido, No recogido, Descargado). **No se registra la llegada ni la salida de ningún punto.** El esquema canónico ya lo señala como hueco ("No existe entidad de ejecución de transporte").
- **Personal**: el recorrido tiene un conductor y, opcionalmente, un auxiliar, que son fichas de personal de transporte. No existe un rol del sistema para ellos: hoy no pueden entrar a ver ni a marcar su recorrido, salvo que tengan una cuenta con el rol LOGÍSTICA.
- **Manifiesto de cargue** (spec 013): se genera al marcar "Recogido" y se firma en el punto. Su PDF (plantilla v2) muestra "Fecha y hora de la recolección", que es el momento en que se marcó "Recogido".
- **Documentación**: CU-035.5 (Registrar fecha y hora de salida) y CU-037.3 (Registrar fecha y hora de llegada). Fijan que la hora oficial es la del servidor y que el registro es inmutable (RN-186, RN-187, RN-TRA-004 a RN-TRA-008). Describen una captura sin conexión desde la app móvil (RN-184, RN-185), que todavía no existe.

## Decisiones del usuario (2026-11-11)

1. **Quién marca**: el usuario LOGÍSTICA del transportador, y un rol nuevo **Conductor/Auxiliar** ligado a la ficha de personal de transporte. El conductor y el auxiliar solo ven y marcan los recorridos donde están asignados.
2. **Errores**: un usuario LOGÍSTICA o ADMINISTRADOR del transportador anula la marca indicando el motivo. La marca anulada queda en el historial y se vuelve a pulsar. Ninguna marca se edita ni se borra, y la hora nunca se escribe a mano.
3. **Inicio y fin**: en el punto de inicio hay un solo botón, "Registrar salida", que guarda la hora y pone el recorrido En ruta. No hay llegada de regreso: el último registro del recorrido es la salida de su último punto.
4. **Orden estricto en cada punto**: primero la llegada; después Recogido, No recogido o Descargado; por último la salida. Si el punto tiene manifiesto de cargue, la salida exige que esté firmado.
5. **Manifiesto de cargue**: el PDF muestra "Hora de llegada al punto" y "Hora de generación del manifiesto" (nuevo nombre de "Fecha y hora de la recolección"). No muestra la salida, porque se firma antes de salir. La llegada queda congelada en el contenido del manifiesto, así que la plantilla pasa a v3.
6. **Llegada con manifiesto**: una vez generado el manifiesto de un punto, su llegada no se puede anular. Si estaba mal, se usa "Corregir" (spec 013), que anula el manifiesto y genera otro.
7. **Fuera de alcance**: el PDF del manifiesto de descargue (no existe todavía; tomará la llegada y la salida del punto de descargue, ver aclaración 15; qué horas muestra exactamente se decide en esa spec) y la captura sin conexión en la app móvil.

### Aclaraciones (2026-11-11, tras el borrador)

8. **Finalizar**: la salida del último punto finaliza el recorrido sola. Ya no se pulsa "Finalizar".
9. **Alcance del rol Conductor/Auxiliar**: ejecuta todo el recorrido en el punto: horas, Recogido / No recogido / Descargado con cantidades reales, registro de la firma del encargado en su dispositivo y su propia firma de conductor. No crea, edita, confirma ni cancela recorridos, ni anula marcas.
10. **Anular la llegada sin manifiesto** (punto de descargue o punto No recogido): solo mientras el punto no tenga resultado. Con resultado ya no se puede.

### Revisión de supuestos (2026-11-11)

11. **Hora de Bogotá**: la hora es siempre la del servidor y se muestra siempre en la hora de Bogotá (America/Bogota), en pantalla y en el PDF, sin depender de la zona horaria configurada en la organización ni de la del dispositivo.
12. **Cuentas**: el ADMINISTRADOR del transportador da el rol Conductor/Auxiliar a un usuario nuevo (por invitación) o a uno que ya existe en su organización, y lo liga a una ficha. Un usuario, una ficha.
13. **Cantidades**: el conductor o el auxiliar pueden ajustar las cantidades de un punto mientras no se haya generado su manifiesto. Generado el manifiesto, sus cantidades se toman como definitivas: cualquier ajuste es una corrección de Logística, que anula el manifiesto y genera otro (spec 013, RN-195).
14. **Recorridos ya ejecutados al desplegar**: se completan las horas que faltan con las horas que ya existen, para que no queden distintos (FR-026).
15. **Puntos de descargue**: cada punto de descargue tiene una sola llegada y una sola salida, sin importar cuántas recolecciones se descarguen ahí. Esas son las horas que mostrará el manifiesto de descargue cuando tenga PDF (spec aparte).

### Residuo adicional en el punto (2026-11-11)

16. **Qué**: si en la sede del Generador aparece un residuo que no estaba en la solicitud de servicio, pero tiene la declaración aprobada y la evaluación técnica completa con el mismo Gestor o contraparte del servicio, se puede agregar al servicio en el punto, sin que el Generador cree otra solicitud. Queda marcado "Incluido en sitio a solicitud del Generador", y la firma del encargado en el manifiesto de cargue lo respalda.
17. **Quién**: solo LOGÍSTICA del transportador, porque cambia la programación (kilos y capacidad). El conductor o el auxiliar después lo cargan con su peso real, como cualquier otro residuo.
18. **Cuándo**: antes de marcar Recogido en ese punto, es decir, mientras no exista su manifiesto. El residuo entra al manifiesto que se genera al marcar Recogido.
19. **Planta**: si la planta del tratamiento aprobado no es un punto de descargue del recorrido, se permite igual, con una advertencia. Logística elige en qué punto de descargue del recorrido se descarga.
20. **Solicitud de Descargue ya aprobada**: se le agrega la línea marcada como adicional y se avisa a la planta, sin anular la aprobación ni la cita.

### Implementación (2026-11-11)

21. **Punto saltado con llegada**: si se registró la llegada a un punto de descargue que después queda saltado (todas sus recolecciones fueron No recogido), ese punto acepta "Registrar salida", y el recorrido no se finaliza hasta registrarla. Los puntos saltados o cancelados sin llegada siguen sin llevar marcas.
22. **Qué recorridos ve el Conductor/Auxiliar**: los asignados en estado Confirmado, En ruta o Finalizado. No ve los Borradores ni los Cancelados.
23. **Punto cancelado con llegada**: se trata igual que un punto saltado (aclaración 21): acepta "Registrar salida", y el recorrido no se finaliza hasta registrarla.
24. **Descargue del residuo adicional** (2026-11-13, precisa la aclaración 19): Logística puede elegir cualquier punto de descargue del recorrido que esté después del punto de recolección y que todavía no se haya descargado, aunque no sea el descargue del resto de lo recogido en ese punto. El residuo baja en ese descargue: allí se registra su peso real y allí cuenta para el bloqueo por manifiesto sin firmar (RN-193) y para la carga a bordo. Si la planta no es la del tratamiento aprobado, se avisa como en la aclaración 19.

### Decisiones tras la revisión de seguridad (2026-11-13)

25. **[Reemplazada por las aclaraciones 31 y 32]** **Firma del conductor (H1)**: con cuenta Conductor/Auxiliar, solo registra la firma como conductor quien sea el conductor del manifiesto; el Auxiliar solo registra la firma del encargado en sitio. Logística conserva la capacidad de la 013 (dispositivo compartido en sitio).
26. **Personal de EcoLink (N2)**: puede registrar horas, anular marcas y agregar residuos en cualquier recorrido, para soporte operativo; queda trazado. (Distinto de las firmas, que sigue sin poder hacer: 013, M1.)
27. **Historial del Conductor/Auxiliar (H6)**: ve sus recorridos Finalizados y sus manifiestos solo durante 30 días desde la finalización. No ve el número de documento del otro miembro de la tripulación.
28. **Reasignar una ficha (H3)**: la cuenta ligada hereda todo el historial de la ficha (dentro de la ventana de 30 días de la aclaración 27); al ligar se avisa si la cuenta es de una persona distinta a la de la ficha.

### Cuentas personales y firmas del transportador (2026-11-13, reemplaza la aclaración 25)

29. **Una cuenta por persona**: cada conductor y cada auxiliar tiene su ficha de personal y su propio usuario de EcoLink, y ambos son de la **misma persona** (misma cédula). Ligar una cuenta a la ficha de otra persona se **rechaza** (deja de ser solo un aviso). Desde la ficha se puede crear la cuenta invitando a esa misma persona. El permiso para ejecutar viene del rol de usuario Conductor/Auxiliar.
30. **Cuenta obligatoria para operar**: no se puede confirmar ni poner en ruta un recorrido cuyo conductor o auxiliar (si tiene) no tenga una cuenta activa ligada a su ficha.
31. **Firma del transportador en sitio**: la registra el conductor o el auxiliar del recorrido, cada uno desde su cuenta y a su propio nombre; el manifiesto dice si firmó el conductor o el auxiliar, con nombre y cédula. Preferiblemente firma el conductor. Logística no firma en sitio.
32. **Firma remota en correcciones**: solo en un manifiesto que se volvió a generar por una corrección, la firma del transportador la registra de forma remota Logística (no el conductor), a su nombre y marcada como remota. La firma del encargado del Generador en ese manifiesto puede ser remota desde su cuenta, como en la 013. El manifiesto original siempre se firma en sitio.
33. **Fuera de alcance**: reasignar rápido recorridos o servicios a otro conductor o vehículo (ausencia, daño, accidente) va en una spec aparte.
34. **Manifiestos sin recorrido** (programación suelta, flujo de la 013): también aplican las aclaraciones 29–31. La firma del transportador en sitio la registra el conductor de la programación desde su propia cuenta ligada a su ficha (Logística ya no firma en sitio), y la programación no se confirma ni se ejecuta sin la cuenta activa de su conductor.
35. **Reemplazos**: un manifiesto de reemplazo se puede firmar en sitio por el conductor o el auxiliar si siguen en la sede, o de forma remota por Logística (aclaración 32). Lo que se registre primero queda.
36. **Cuenta pendiente de activar**: no cuenta como cuenta activa; bloquea confirmar y poner en ruta (aclaración 30).

### Revisión de seguridad de US6 (2026-11-13)

37. **Sin datos reales**: no hay operación real en producción, así que no se necesita una transición para recorridos ya confirmados sin cuentas. Antes del primer uso real se crean las cuentas de conductores y auxiliares.
38. **Autotransporte**: la firma del encargado del Generador se registra solo en sitio, en el dispositivo del conductor.
39. **Usuario con dos roles**: un usuario puede tener a la vez Logística (o Administrador) y Conductor/Auxiliar. Si es el conductor o el auxiliar asignado del manifiesto, firma en sitio como tal; en lo demás actúa como Logística.
40. **Programación suelta**: firman en sitio el conductor o el auxiliar, igual que en los recorridos.
41. **Hora en el manifiesto de reemplazo** (2026-11-13, prueba en navegador): el reemplazo conserva la hora de la recolección original (no la de su generación). Para no inducir a error, en los reemplazos esa fila se rotula "Hora de recolección" en lugar de "Hora de generación del manifiesto".

## User Scenarios & Testing *(mandatory)*

### User Story 1 - Registrar llegada y salida en cada punto (Priority: P1)

Durante el recorrido, quien lo ejecuta pulsa "Registrar salida" en el punto de inicio y el recorrido queda En ruta. En cada punto de recolección pulsa "Registrar llegada" al llegar, marca Recogido o No recogido y, al irse, pulsa "Registrar salida". En cada punto de descargue hace lo mismo con Descargado. Cada botón guarda la hora del servidor y el usuario que lo pulsó. Las horas se ven en el detalle del recorrido junto a la hora programada.

**Why this priority**: es el pedido central. Sin estas marcas no se sabe cuánto tiempo se pasó en cada punto ni a qué hora se llegó de verdad.

**Independent Test**: con un usuario LOGÍSTICA, en un recorrido Confirmado con dos recolecciones y un descargue, registrar la salida del inicio y, en cada punto, la llegada, el resultado y la salida. Comprobar que el recorrido quedó En ruta con la primera marca, que cada punto muestra sus dos horas y quién las registró, y que el sistema rechaza cualquier marca fuera de orden.

**Acceptance Scenarios**:

1. **Given** un recorrido Confirmado, **When** se pulsa "Registrar salida" en el punto de inicio, **Then** se guarda la hora del servidor, el recorrido queda En ruta y se habilita "Registrar llegada" en el primer punto.
2. **Given** un recorrido En ruta, **When** se pulsa "Registrar llegada" en un punto, **Then** se guarda la hora del servidor y quién la registró, y se habilitan las acciones del punto (Recogido o No recogido en una recolección; Descargado en un descargue).
3. **Given** un punto sin llegada registrada, **When** se intenta marcar Recogido, No recogido o Descargado, **Then** el sistema lo rechaza y explica que falta registrar la llegada.
4. **Given** un punto con llegada pero sin resultado, **When** se intenta registrar la salida, **Then** el sistema lo rechaza y explica que falta marcar el resultado del punto.
5. **Given** un punto de recolección marcado Recogido con su manifiesto sin firmar, **When** se intenta registrar la salida, **Then** el sistema lo rechaza, indica el número del manifiesto y su estado, y enlaza a la firma.
6. **Given** un punto marcado No recogido, **When** se registra la salida, **Then** se acepta sin exigir manifiesto.
7. **Given** una marca ya registrada, **When** alguien vuelve a pulsar el mismo botón (por ejemplo, desde otra pestaña), **Then** el sistema no crea una segunda marca y avisa que ya estaba registrada, con su hora.
8. **Given** cualquier marca, **When** se consulta el recorrido, **Then** se muestran la hora (siempre en hora de Bogotá), quién la registró y, en los puntos que la tienen, la hora programada para comparar.

---

### User Story 2 - Hora de llegada en el manifiesto de cargue (Priority: P1)

Cuando se marca un punto de recolección como Recogido, el manifiesto que se genera lleva la hora de llegada a ese punto. El PDF muestra "Hora de llegada al punto" y "Hora de generación del manifiesto". El Generador ve en su manifiesto a qué hora llegó el vehículo.

**Why this priority**: es lo que el Generador y el transportador necesitan como evidencia en el documento firmado. Comparte prioridad con la historia 1 porque depende directamente de ella.

**Independent Test**: registrar la llegada a un punto, esperar unos minutos y marcarlo Recogido. Abrir el manifiesto y su PDF: deben mostrar la hora de llegada y, aparte, la hora de generación, y el pie debe decir "Plantilla v3".

**Acceptance Scenarios**:

1. **Given** un punto con llegada registrada, **When** se marca Recogido, **Then** el manifiesto generado guarda la hora de llegada en su contenido congelado, junto a la hora de generación.
2. **Given** un manifiesto generado con su llegada, **When** se descarga el PDF, **Then** muestra "Hora de llegada al punto" y "Hora de generación del manifiesto", ambas en hora de Bogotá, y el pie dice "Plantilla v3".
3. **Given** un manifiesto generado, **When** se intenta anular la llegada de ese punto, **Then** el sistema lo rechaza y explica que se debe usar "Corregir".
4. **Given** una corrección de cantidades que anula el manifiesto y genera uno nuevo (spec 013), **When** se abre el nuevo, **Then** lleva la misma hora de llegada del punto.
5. **Given** un manifiesto emitido antes de esta spec (sin llegada en su contenido), **When** se descarga su PDF, **Then** se ve igual que antes; y si todavía no estaba firmado y se firma ahora, la fila de llegada muestra "—".

---

### User Story 3 - El conductor y el auxiliar marcan su propio recorrido (Priority: P2)

El transportador da a su conductor y a su auxiliar una cuenta con el rol Conductor/Auxiliar, ligada a su ficha de personal. Al entrar, ven solo los recorridos donde están asignados y los ejecutan en el punto: horas, resultados con cantidades reales y firmas del manifiesto.

**Why this priority**: es quien está físicamente en el punto. Sin este rol, Logística tiene que hacer las marcas por ellos. Se puede entregar después de la historia 1, que ya funciona con Logística.

**Independent Test**: crear una cuenta Conductor/Auxiliar ligada a la ficha del conductor de un recorrido. Entrar con ella y comprobar que ve ese recorrido y no otros del mismo transportador, que puede registrar llegadas y salidas, y que no puede editar, confirmar ni cancelar recorridos.

**Acceptance Scenarios**:

1. **Given** un usuario con el rol Conductor/Auxiliar ligado a la ficha del conductor o del auxiliar de un recorrido, **When** entra, **Then** ve ese recorrido en su listado y no ve los recorridos donde no está asignado.
2. **Given** ese usuario en su recorrido, **When** registra una llegada o una salida, marca un punto Recogido con sus cantidades o registra las firmas del manifiesto, **Then** se acepta y queda a su nombre.
3. **Given** ese usuario, **When** intenta abrir por dirección directa un recorrido donde no está asignado, o crear, editar, confirmar o cancelar un recorrido, **Then** el sistema responde que no tiene acceso.
4. **Given** un usuario Conductor/Auxiliar sin ficha de personal ligada, **When** entra, **Then** no ve ningún recorrido y se le indica que su cuenta no está ligada a una ficha.
5. **Given** que se cambia el conductor de un recorrido Confirmado, **When** el conductor anterior lo busca, **Then** ya no lo ve; el nuevo sí.
6. **Given** un usuario Conductor/Auxiliar de un transportador, **When** intenta ver recorridos o fichas de otro transportador, **Then** no tiene acceso.

---

### User Story 4 - Anular una marca hecha por error (Priority: P3)

Si alguien pulsa "Registrar llegada" o "Registrar salida" por error, un usuario LOGÍSTICA o ADMINISTRADOR del transportador la anula indicando el motivo. La marca anulada se sigue viendo en el historial del punto, tachada, con el motivo, quién la anuló y cuándo. Después se puede volver a pulsar el botón.

**Why this priority**: corrige errores sin perder la trazabilidad. Es poco frecuente y no bloquea el registro normal.

**Independent Test**: registrar una llegada, anularla con un motivo, volver a registrarla y comprobar que el punto muestra la marca nueva como vigente y la anterior como anulada, con su motivo.

**Acceptance Scenarios**:

1. **Given** una marca vigente que se puede anular, **When** un usuario LOGÍSTICA o ADMINISTRADOR la anula con un motivo, **Then** queda anulada con motivo, usuario y hora, y el botón se habilita de nuevo.
2. **Given** una anulación sin motivo, **When** se intenta guardar, **Then** el sistema la rechaza.
3. **Given** un usuario Conductor/Auxiliar, **When** intenta anular una marca, **Then** no tiene acceso.
4. **Given** una marca, **When** cualquiera intenta cambiar su hora o borrarla, **Then** no existe ninguna forma de hacerlo; solo anularla y registrar otra.
5. **Given** un recorrido Finalizado, **When** se intenta anular una de sus marcas, **Then** el sistema lo rechaza.

---

### User Story 5 - Agregar un residuo adicional del Generador en el punto (Priority: P2)

En la sede del Generador, el encargado tiene listo un residuo que olvidó incluir en la solicitud. Antes de marcar Recogido, Logística abre "Agregar residuo adicional", ve solo los residuos del Generador que se pueden agregar, elige uno y el punto de descargue donde irá. El residuo queda en el servicio y en la carga del punto, marcado como incluido a solicitud del Generador. El conductor lo pesa y lo registra con los demás al marcar Recogido, y el manifiesto lo trae con esa marca.

**Why this priority**: evita que el residuo se quede en la sede o que el Generador tenga que crear y aprobar otra solicitud en ese momento, lo que genera conflicto. No bloquea el registro de horas, que se entrega antes.

**Independent Test**: en un recorrido En ruta, con un punto sin marcar Recogido, agregar como Logística un residuo aprobado del Generador que no estaba en la solicitud. Marcar Recogido con su peso real y comprobar que aparece en la solicitud de servicio, en el manifiesto (con la marca "Incluido en sitio a solicitud del Generador") y en la Solicitud de Descargue de la planta elegida, y que al descargar se registra su peso.

**Acceptance Scenarios**:

1. **Given** un punto de recolección sin manifiesto, **When** Logística abre "Agregar residuo adicional", **Then** ve solo los residuos de ese Generador con declaración aprobada y evaluación técnica completa con el mismo Gestor o contraparte del servicio, no excluidos de esa sede y que no estén ya en el punto.
2. **Given** un residuo elegible, **When** Logística lo agrega eligiendo el punto de descargue, **Then** queda en la solicitud de servicio y en la carga del punto, marcado "Incluido en sitio a solicitud del Generador", con quién lo agregó y cuándo.
3. **Given** el residuo agregado, **When** el conductor marca Recogido, **Then** debe registrar también su peso real, y el manifiesto lo trae como una línea más, con la marca de inclusión.
4. **Given** que la planta del tratamiento aprobado no es un punto de descargue del recorrido, **When** Logística lo agrega, **Then** se permite, eligiendo un punto de descargue del recorrido, y se muestra y guarda una advertencia.
5. **Given** que la Solicitud de Descargue de esa planta ya estaba aprobada, **When** se agrega el residuo, **Then** se le agrega la línea marcada como adicional, se avisa a la planta y la aprobación y la cita siguen vigentes.
6. **Given** que con el residuo agregado la carga estimada supera la capacidad del vehículo, **When** se agrega, **Then** se muestra la advertencia de capacidad, igual que en la planificación, sin bloquear.
7. **Given** un punto con manifiesto ya generado, o un usuario Conductor/Auxiliar, **When** se intenta agregar un residuo, **Then** el sistema lo rechaza.
8. **Given** el Generador, **When** abre su solicitud de servicio, **Then** ve el residuo agregado con la marca "Incluido en sitio a solicitud del Generador".

---

### Edge Cases

- **Doble pulsación o dos personas a la vez** (el conductor y Logística): se guarda una sola marca y el segundo intento recibe "ya registrada a las HH:MM".
- **Firma remota pendiente**: si el encargado del Generador no firmó en el punto y va a firmar después desde su cuenta, el vehículo no puede registrar la salida de ese punto hasta que el manifiesto quede firmado. Es una consecuencia directa de la decisión 4.
- **Recogido corregido después de la salida**: si después de salir se corrigen las cantidades (spec 013), el manifiesto se anula y se genera otro sin firmar. La salida ya registrada se conserva, y el descargue de esos residuos queda bloqueado hasta firmar el nuevo, como hoy.
- **Punto de descargue que recibe varias recolecciones**: la llegada y la salida son del punto de descargue, una sola vez, no por cada recolección que se descarga ahí.
- **Recorrido Confirmado al que se le cambian puntos**: solo se puede antes de la salida del punto de inicio, como hoy con En ruta.
- **Recorrido con un único punto**: inicio → llegada → resultado → salida; no hay otra particularidad.
- **Finalizar**: la salida del último punto finaliza el recorrido sola (aclaración 8). Si quedan puntos sin salida, la salida de otro punto no lo finaliza.
- **Recorridos que ya estaban En ruta o Finalizados al desplegar**: se completan sus horas faltantes con las que ya existen (FR-026). Sus puntos pendientes se marcan con las reglas nuevas.
- **Anular una llegada sin manifiesto**: en un punto de descargue o uno marcado No recogido, la llegada solo se anula mientras el punto no tenga resultado (aclaración 10). Con resultado, queda definitiva.
- **Anular fuera de orden**: no se puede anular una marca si después de ella ya existe otra marca vigente en el recorrido (por ejemplo, la llegada al punto 2 cuando ya se registró su salida). Hay que anular desde la más reciente.

- **Residuo adicional sin peso**: si al marcar Recogido el residuo agregado no se recogió (el Generador ya no lo tenía), se registra con cantidad cero, como cualquier residuo del punto: no entra al manifiesto y queda en el servicio como no recogido.
- **Quitar un residuo agregado por error**: antes de marcar Recogido, Logística puede quitarlo con un motivo. Queda en el historial como retirado, no se borra.
- **Flujo en cadena** (Subgestor → Gestor): la elegibilidad usa la misma contraparte del servicio, y el punto de descargue debe ser una planta permitida para la cadena, como hoy en la Solicitud de Descargue. Si no hay ninguna, no se puede agregar.
- **Residuo con evaluación vencida**: no es elegible.

## Requirements *(mandatory)*

### Functional Requirements

**Registro de horas**

- **FR-001**: El sistema DEBE ofrecer en el punto de inicio un único botón "Registrar salida" que guarda la hora y pone el recorrido En ruta en la misma acción (decisión 3). Esta acción reemplaza al botón "En ruta" actual.
- **FR-002**: El sistema DEBE ofrecer "Registrar llegada" y "Registrar salida" en cada punto de recolección y en cada punto de descargue.
- **FR-003**: Cada marca DEBE guardar la hora del servidor en el momento de pulsar, el usuario que la registró y el punto al que pertenece. La hora no la escribe nadie (RN-186, decisión 2).
- **FR-004**: Una marca registrada NO DEBE poder editarse ni borrarse por ningún medio (RN-187). Solo puede anularse según FR-014 a FR-018.
- **FR-005**: Cada punto DEBE tener como máximo una llegada vigente y una salida vigente. Un segundo intento sobre una marca vigente DEBE rechazarse indicando la hora de la existente.

**Orden estricto (decisión 4)**

- **FR-006**: Marcar Recogido, No recogido o Descargado en un punto DEBE exigir que el punto tenga su llegada vigente.
- **FR-007**: Registrar la salida de un punto DEBE exigir que el punto tenga su resultado (Recogido, No recogido o Descargado).
- **FR-008**: Registrar la salida de un punto de recolección marcado Recogido DEBE exigir que su manifiesto de cargue esté Firmado. El rechazo DEBE indicar el número y el estado del manifiesto y enlazar a su firma.
- **FR-009**: Registrar la llegada a un punto DEBE exigir que el recorrido esté En ruta, es decir, con la salida del punto de inicio registrada.
- **FR-010**: Registrar la salida vigente del último punto pendiente DEBE finalizar el recorrido en la misma acción (aclaración 8). El botón "Finalizar" actual desaparece, y el recorrido no puede finalizarse de ninguna otra forma mientras algún punto no tenga su salida vigente.

**Manifiesto de cargue (decisiones 5 y 6)**

- **FR-011**: Al generar el manifiesto de un punto de recolección, el sistema DEBE congelar en su contenido la hora de llegada vigente a ese punto. Un manifiesto que reemplaza a otro por una corrección DEBE llevar la misma llegada.
- **FR-012**: El PDF del manifiesto de cargue DEBE mostrar "Hora de llegada al punto" y "Hora de generación del manifiesto", siempre en hora de Bogotá, y no la salida. Si el contenido no trae llegada (manifiestos anteriores a esta spec), la fila muestra "—". La plantilla pasa a "v3".
- **FR-013**: El detalle del manifiesto en la web DEBE mostrar las mismas dos horas.

**Anulación (decisiones 2 y 6)**

- **FR-014**: Un usuario LOGÍSTICA o ADMINISTRADOR del transportador DEBE poder anular una marca vigente indicando un motivo obligatorio.
- **FR-015**: Una marca anulada DEBE conservarse visible en el historial del punto, con su hora original, el motivo, quién la anuló y cuándo. Después de anularla, el botón correspondiente se habilita de nuevo.
- **FR-016**: La llegada a un punto de recolección NO DEBE poder anularse si el punto ya tiene un manifiesto generado (vigente, firmado o no); el rechazo DEBE remitir a "Corregir". La llegada a un punto de descargue o a uno marcado No recogido NO DEBE poder anularse una vez que el punto tiene resultado (aclaración 10).
- **FR-017**: Una marca NO DEBE poder anularse si existe otra marca vigente posterior en el mismo recorrido, ni si el recorrido está Finalizado o Cancelado.
- **FR-018**: Anular la salida del punto de inicio NO DEBE devolver el recorrido a Confirmado; solo permite volver a registrar esa salida.

**Rol Conductor/Auxiliar (decisión 1)**

- **FR-019**: El sistema DEBE tener un rol del sistema Conductor/Auxiliar, asignable por el ADMINISTRADOR del transportador a usuarios de su organización.
- **FR-020**: Un usuario con ese rol DEBE quedar ligado a una ficha de personal de transporte de su organización; sin ficha ligada no ve ningún recorrido.
- **FR-021**: Un usuario Conductor/Auxiliar DEBE ver solo los recorridos donde su ficha es el conductor o el auxiliar, y solo mientras siga asignado.
- **FR-022**: Un usuario Conductor/Auxiliar DEBE poder ejecutar sus recorridos en el punto (aclaración 9): registrar la salida del inicio, las llegadas y las salidas; marcar Recogido, No recogido y Descargado con las cantidades reales; registrar en su dispositivo la firma del encargado del Generador; y firmar el manifiesto como conductor. NO DEBE poder crear, editar, confirmar ni cancelar recorridos, ni anular marcas.
- **FR-022a**: El ADMINISTRADOR del transportador DEBE poder dar el rol Conductor/Auxiliar a un usuario nuevo (invitación) o a uno existente de su organización, y ligarlo a una ficha de personal de su organización que no esté ligada a otro usuario (aclaración 12).
- **FR-022b**: El conductor o el auxiliar DEBE poder registrar y ajustar las cantidades de un punto mientras no exista su manifiesto. Con el manifiesto generado, solo Logística corrige, anulando el manifiesto y generando otro (aclaración 13, RN-195).
- **FR-023**: El aislamiento entre organizaciones NO DEBE cambiar: un usuario Conductor/Auxiliar no ve recorridos, fichas ni manifiestos de otra organización.

**Consulta**

- **FR-024**: El detalle del recorrido DEBE mostrar, por cada punto, la hora programada (si la tiene), la llegada y la salida vigentes, quién las registró y el tiempo en el punto (de la llegada a la salida).
- **FR-025**: Cada marca y cada anulación DEBE quedar en la auditoría del recorrido (RN-100).
- **FR-026**: Al desplegar, los recorridos En ruta o Finalizados DEBEN quedar con sus horas completas (aclaración 14): la salida del punto de inicio toma la hora en que se puso En ruta, y la llegada y la salida de cada punto ya ejecutado toman la hora en que se marcó su resultado. Estas marcas quedan identificadas como "completada al desplegar", sin usuario.
**Residuo adicional en el punto (aclaraciones 16–20)**

- **FR-028**: El sistema DEBE ofrecer a LOGÍSTICA del transportador "Agregar residuo adicional" en un punto de recolección de un recorrido En ruta mientras el punto no tenga manifiesto. NO DEBE ofrecerlo al rol Conductor/Auxiliar.
- **FR-029**: Solo DEBEN ser elegibles los residuos del mismo Generador con declaración aprobada y evaluación técnica completa y vigente con el mismo Gestor o contraparte del servicio, que no estén excluidos de la sede del punto ni ya incluidos en él (misma regla que para crear la solicitud).
- **FR-030**: Agregar el residuo DEBE crear, en una sola operación, su ítem en la solicitud de servicio, su ítem en la carga del punto y su línea en la Solicitud de Descargue del punto de descargue elegido. Todo queda marcado "Incluido en sitio a solicitud del Generador", con el usuario y la hora.
- **FR-031**: Si la planta del tratamiento aprobado no es un punto de descargue del recorrido, el sistema DEBE permitir elegir uno del recorrido y DEBE mostrar y guardar la advertencia. En la cadena, solo se ofrecen las plantas permitidas para la cadena.
- **FR-032**: Si la Solicitud de Descargue ya estaba aprobada, agregar la línea NO DEBE anular su aprobación ni su cita; DEBE marcar la línea como adicional y avisar a la planta.
- **FR-033**: Al marcar Recogido, el residuo agregado DEBE exigir su cantidad real como los demás. El manifiesto DEBE mostrarlo como una línea más, con la marca "Incluido en sitio a solicitud del Generador".
- **FR-034**: Al descargar, el peso real del residuo agregado DEBE registrarse en su línea de la Solicitud de Descargue, como el de los demás.
- **FR-035**: Antes de marcar Recogido, Logística DEBE poder retirar un residuo agregado indicando el motivo. Queda en el historial, no se borra, y se retira también de la carga y de la Solicitud de Descargue.
- **FR-036**: El Generador DEBE ver el residuo agregado en su solicitud de servicio con su marca de inclusión.

- **FR-027**: Todas las horas de esta spec, en pantalla y en el PDF, DEBEN mostrarse en hora de Bogotá (America/Bogota), sin depender de la zona horaria configurada en la organización ni de la del dispositivo (aclaración 11).

### Key Entities

- **Marca de paso**: el registro de que el vehículo llegó a un punto o salió de él. Tiene el recorrido, el punto (o el punto de inicio), el tipo (llegada o salida), la hora del servidor, quién la registró y, si se anuló, el motivo, quién y cuándo. Nunca se modifica ni se borra.
- **Recorrido** (existente): gana la salida del punto de inicio como su primera marca; su paso a En ruta queda unido a ella, y su paso a Finalizado, a la salida del último punto.
- **Punto del recorrido** (existente, recolección o descargue): gana su llegada y su salida vigentes y el historial de las anuladas.
- **Manifiesto de cargue** (existente): su contenido congelado gana la hora de llegada al punto; plantilla v3.
- **Residuo adicional** (ítem existente con marca nueva): un ítem de la solicitud de servicio, de la carga del punto y de la Solicitud de Descargue, marcado "Incluido en sitio a solicitud del Generador", con quién lo agregó, cuándo, la advertencia de planta si la hubo y, si se retiró, el motivo.
- **Rol Conductor/Auxiliar** (nuevo): rol del sistema, por organización, ligado a una ficha de personal de transporte.

## Success Criteria *(mandatory)*

### Measurable Outcomes

- **SC-001**: Registrar una llegada o una salida toma un solo toque y la confirmación aparece en menos de 2 segundos en un celular con datos móviles.
- **SC-002**: El 100 % de los manifiestos de cargue generados después de la spec muestran la hora de llegada al punto, y esa hora es anterior o igual a la hora de generación.
- **SC-003**: El 0 % de las marcas cambia de hora después de registrada: cualquier intento de modificarla o borrarla se rechaza, y las anulaciones conservan la marca original.
- **SC-004**: En un recorrido completo, el sistema rechaza el 100 % de los intentos fuera de orden (resultado sin llegada, salida sin resultado, salida con manifiesto sin firmar, llegada antes de salir del inicio).
- **SC-005**: Un usuario Conductor/Auxiliar ve exactamente los recorridos donde está asignado: ninguno de otros conductores ni de otras organizaciones.
- **SC-006**: Para cualquier recorrido finalizado, Logística puede ver en una sola pantalla la hora de llegada, la hora de salida y el tiempo en cada punto.
- **SC-007**: Agregar un residuo adicional en el punto toma menos de 1 minuto para Logística, y el 100 % de los residuos agregados aparecen con su marca en el servicio, el manifiesto y el descargue.

## Assumptions

- La web funciona con conexión: la hora oficial es siempre la del servidor y no se guarda una hora del dispositivo. La captura sin conexión (RN-184, RN-185) y la hora del dispositivo como dato informativo llegan con la app móvil.
- El Generador ve la hora de llegada solo en su manifiesto; las demás marcas del recorrido son del transportador.
- No se guarda ubicación GPS con las marcas.
- Las horas completadas en los recorridos anteriores (FR-026) no tienen un usuario que las registró: se identifican como "completada al desplegar". Los manifiestos ya generados no cambian (su contenido está congelado y tiene huella), así que siguen sin hora de llegada.
- El manifiesto de descargue en PDF y la captura sin conexión quedan fuera (decisión 7).
