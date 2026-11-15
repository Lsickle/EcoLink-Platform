# Feature Specification: Descargue por totales con peso recibido y tolerancia por gestor

**Feature Branch**: `015-descargue-por-totales` (se trabaja sobre `main`, como en las specs 004–014)

**Created**: 2026-11-14

**Status**: Draft

**Input**: User description: "Spec 015 — Descargue por totales agrupados por tratamiento y gestor, peso recibido, tolerancia por gestor y marca de conciliación", con las decisiones de los stakeholders del 2026-11-13.

## Contexto

Estado verificado en el código el 2026-11-14:

- **Descargue en el recorrido** (specs 012 y 014): al llegar a un punto de descargue se marca "Descargado". Hoy no se ingresa ninguna cantidad: el sistema copia en la Solicitud de Descargue las cantidades registradas al recoger. Exige la llegada al punto y los manifiestos de cargue firmados (RN-193).
- **Recepción en planta**: no hay pesaje ni recepción real. El esquema canónico propone tiquetes de báscula, pero no están construidos.
- **Manifiesto de descargue** (Fase 5): existe, pero se crea a mano desde una Solicitud de Descargue aprobada con cita, no está conectado al recorrido y no genera PDF.
- **Gestores**: una organización con rol de Gestor puede operar en EcoLink o ser un gestor "de referencia" (externo), que no usa la plataforma. Cada residuo cargado lleva su tratamiento aprobado en una planta de un gestor.
- **No existen** tolerancia de peso, conciliación ni comprobantes en PDF (solo fotos).
- **Documentación**: conciliación en CU-073 y CU-074 (RN-CNC-002, RN-CNC-003 con la tolerancia "PENDIENTE", RN-CNC-011, RN-CNC-013, RN-CNC-020).

## Decisiones de los stakeholders (2026-11-13, no reabrir)

1. **Agrupación**: al descargar, la carga a bordo se muestra agrupada por **tratamiento + gestor**, no por residuo (cada Generador nombra distinto sus residuos). Cada grupo muestra el peso total, el número de residuos y el de generadores. Separar físicamente en el vehículo lo de cada gestor es responsabilidad de la tripulación; EcoLink solo muestra lo que se debe descargar de cada tratamiento en cada planta.
2. **Total o parcial**: por defecto se propone descargar el total de cada grupo; opcionalmente se descarga solo una parte (un incidente, algo que no cumple condiciones). El resto sigue a bordo.
3. **Quién registra lo recibido**:
   - **Gestor que opera en EcoLink**: su personal con rol OPERACIONES registra el peso recibido de cada grupo, y EcoLink genera el manifiesto de descargue.
   - **Gestor externo (de referencia)**: el personal del transportador registra la cantidad descargada de cada tratamiento y sube un comprobante (preferiblemente PDF, o una imagen del manifiesto de la plataforma del gestor). EcoLink no analiza el archivo ni genera manifiesto propio.
4. **Tolerancia**: es un porcentaje que se configura para cada gestor, también para los externos, en su registro. Si la diferencia entre lo recibido y lo cargado supera ese porcentaje, el peso igual se registra, el descargue se cierra y el manifiesto se genera, pero queda **marcado como pendiente de conciliación**, un subproceso aparte.
5. **Fuera de alcance**: el reparto del total recibido entre residuos, solicitudes y generadores ("la macro"), los certificados y el proceso de conciliación en sí.

### Aclaraciones (2026-11-14)

6. **Manifiesto de descargue firmado y en PDF**: en un gestor que opera en EcoLink, el manifiesto de descargue se firma en pantalla por quien recibe en la planta (OPERACIONES) y por el conductor o el auxiliar, y genera un PDF inmutable con la misma plantilla del manifiesto de cargue (marca de agua en mosaico, "Página X de Y", totales, hora de Bogotá).
7. **Remanente de un descargue parcial**: lo que no se descarga se puede descargar en un punto posterior del recorrido del mismo gestor. Si no hay ninguno, el recorrido se finaliza igual y lo no descargado queda marcado "pendiente de descargue" para resolverlo después.
8. **Salida del punto en una planta de EcoLink**: el conductor no puede registrar la salida hasta que OPERACIONES registre el peso recibido y se firme el manifiesto de descargue; el vehículo espera.

### Aclaraciones de implementación (2026-11-14)

9. **Descargue en el gestor externo** (modifica la decisión de la spec 012 "en la delegada solo se descarga en plantas del Subgestor"): en la delegada, el recorrido del Subgestor también puede tener un punto de descargue en la planta del gestor de referencia (la sede de su tratamiento aprobado). Ahí la recepción va en modo externo: el transportador registra lo descargado y sube el comprobante. Se mantiene la opción de descargar en plantas propias del Subgestor.
10. **Tolerancia del Subgestor**: cuando recibe una planta del Subgestor, se aplica la tolerancia que configure su ADMINISTRADOR, igual que un gestor.
11. **Solicitud de Descargue de un gestor externo**: queda en un estado propio "Externa" ("Gestor externo, sin aprobación en EcoLink"); no aparece como pendiente de aprobar en ningún listado y se cierra al cerrar la recepción con su comprobante.
12. **Remanente y descargue sin recolecciones propias**: si el siguiente descargue de la misma organización receptora no tiene recolecciones propias pero sí un remanente a bordo, no se marca saltado: se ofrece el remanente para descargarlo ahí (coherente con la aclaración 7).

### Decisiones tras la revisión de seguridad (2026-11-14)

13. **Transportador y receptora de la misma organización** (por ejemplo, el Subgestor descarga en su propia sede): se permite, pero quien firma como receptor y quien firma como transportador deben ser personas distintas, y el manifiesto lo indica ("receptora = transportador").
14. **Tolerancia**: se mantiene como está: se lee al pesar y los cambios quedan auditados.
15. **Corregir el manifiesto de descargue**: mientras no esté firmado por las dos partes, la planta puede volver a pesar con motivo; el manifiesto se anula y se genera otro, como el "Corregir" del de cargue. Firmado, ya no se corrige: cualquier diferencia va a conciliación. La cancelación del flujo viejo no aplica a los manifiestos de recorrido.
16. **Planta de otro gestor**: al planificar, no se puede asignar a una planta residuos cuyo tratamiento aprobado es de otro gestor (pasa de advertencia a bloqueo), salvo la delegada con planta del Subgestor.
    - *Precisión (2026-11-14, revisión de código):* "otro gestor" es otra organización que trata residuos (las sedes de un transportador autorizado y la planta propia del Subgestor siguen con advertencia). En una recolección con residuos de varios gestores, la planta es válida si es de cualquiera de ellos; para los residuos de los demás gestores queda la advertencia. Si no es de ninguno, se bloquea.
17. **Solicitud de Descargue de una planta de EcoLink** (2026-11-14, prueba en navegador): cuando se cierran todas las recepciones de esa planta en el recorrido, pasa a un estado final "Recibida", sin que la planta tenga que aprobarla antes.
18. **Descargue que solo recibe un remanente**: si un descargue no tiene recolecciones propias pero recibe un remanente, se crea su Solicitud de Descargue al abrir la recepción (con las líneas del remanente), para que la planta pueda entrar a pesar.

## User Scenarios & Testing *(mandatory)*

### User Story 1 - Ver la carga a bordo por totales al llegar a la planta (Priority: P1)

Al registrar la llegada a un punto de descargue, el conductor, el auxiliar o Logística ven lo que llevan a bordo para esa planta agrupado por tratamiento y gestor: "Incineración · Veolia: 12 residuos de 7 generadores, 340 kg". Para cada grupo, la cantidad a descargar viene propuesta por el total, y pueden cambiarla por una parte.

**Why this priority**: es la base de todo lo demás y el cambio que la operación pidió: dejar de mirar residuo por residuo y generador por generador.

**Independent Test**: en un recorrido con tres recolecciones de dos generadores cuyos residuos tienen dos tratamientos de un mismo gestor, llegar al descargue y comprobar que aparecen dos grupos con su peso, residuos y generadores, que la suma coincide con lo recogido y que la cantidad propuesta es el total.

**Acceptance Scenarios**:

1. **Given** un punto de descargue con llegada registrada, **When** se abre el descargue, **Then** se muestran los grupos (tratamiento + gestor) de lo que va a bordo para la planta de ese punto, con peso total en kg, número de residuos y número de generadores.
2. **Given** residuos de varios generadores con nombres distintos pero el mismo tratamiento y gestor, **When** se muestran los grupos, **Then** quedan en un solo grupo.
3. **Given** un grupo, **When** se abre el descargue, **Then** la cantidad a descargar viene propuesta por el total del grupo.
4. **Given** residuos a bordo de otro gestor u otro tratamiento que no se reciben en esta planta, **When** se abre el descargue, **Then** no se ofrecen para descargar aquí y se ven aparte como "sigue a bordo".
5. **Given** algún residuo del grupo sin peso registrado al recoger, **When** se muestra el grupo, **Then** se advierte que el total está incompleto y cuáles residuos no tienen peso.

---

### User Story 2 - Registrar lo recibido en una planta que opera en EcoLink (Priority: P1)

El personal de OPERACIONES del gestor recibe el vehículo, pesa lo que se descarga de cada grupo y registra el peso recibido. EcoLink compara cada grupo con lo cargado usando la tolerancia del gestor, genera el manifiesto de descargue y, si alguna diferencia supera la tolerancia, lo deja marcado como pendiente de conciliación.

**Why this priority**: es el caso principal con gestores de la plataforma y produce el documento de descargue.

**Independent Test**: con un gestor que opera en EcoLink y tolerancia del 2 %, descargar un grupo de 100 kg y registrar 102 kg: el descargue se cierra sin marca de conciliación. Repetir con 103 kg: se cierra igual, con la marca. En los dos casos se genera el manifiesto de descargue.

**Acceptance Scenarios**:

1. **Given** el conductor indicó qué descarga de cada grupo, **When** OPERACIONES del gestor registra el peso recibido de cada grupo, **Then** queda registrado con la hora del servidor y el usuario, y el sistema calcula la diferencia en kg y en porcentaje contra lo descargado según la carga.
2. **Given** una diferencia dentro de la tolerancia del gestor, **When** se cierra el descargue, **Then** se genera el manifiesto de descargue sin marca de conciliación.
3. **Given** una diferencia que supera la tolerancia, **When** se cierra el descargue, **Then** igual se genera el manifiesto, y el descargue y el grupo quedan marcados "Pendiente de conciliación" con la diferencia.
4. **Given** el manifiesto de descargue generado, **When** se consulta, **Then** muestra la planta, el gestor, el vehículo, el conductor, cada grupo con lo cargado y lo recibido, la diferencia, la marca de conciliación si aplica y la fecha y hora en hora de Bogotá.
5. **Given** un usuario del transportador, **When** intenta registrar el peso recibido en una planta que opera en EcoLink, **Then** el sistema lo rechaza: lo registra la planta.

---

### User Story 3 - Registrar el descargue en un gestor externo (Priority: P1)

En un gestor que no usa EcoLink, el conductor, el auxiliar o Logística registran la cantidad descargada de cada tratamiento según el manifiesto que entrega la plataforma del gestor, y suben ese comprobante. Se aplica la tolerancia configurada para ese gestor.

**Why this priority**: muchos gestores no usan la plataforma, y sin esto esos descargues quedan sin peso real ni evidencia.

**Independent Test**: con un gestor de referencia y tolerancia del 3 %, descargar un grupo de 200 kg, registrar 204 kg y subir un PDF: el descargue se cierra sin marca de conciliación y el archivo queda guardado y descargable. Sin archivo, el sistema no deja cerrar.

**Acceptance Scenarios**:

1. **Given** un punto de descargue en un gestor externo, **When** el transportador registra la cantidad descargada de cada tratamiento, **Then** queda registrada con la hora del servidor y el usuario, y se calcula la diferencia contra lo cargado.
2. **Given** el registro, **When** se intenta cerrar el descargue sin comprobante, **Then** el sistema lo rechaza y pide el archivo.
3. **Given** un comprobante PDF o una imagen, **When** se sube, **Then** se guarda asociado al descargue, se puede descargar después, y EcoLink no lo interpreta ni genera manifiesto propio.
4. **Given** una diferencia que supera la tolerancia del gestor externo, **When** se cierra, **Then** queda marcado "Pendiente de conciliación".
5. **Given** un archivo de otro tipo o demasiado grande, **When** se sube, **Then** se rechaza con un mensaje claro.

---

### User Story 4 - Descargar solo una parte (Priority: P2)

Si una parte de un grupo no se puede descargar (no cumple condiciones o hubo un incidente), el conductor indica una cantidad menor que el total. Lo descargado se compara con esa cantidad, y lo que no se descargó sigue a bordo.

**Why this priority**: es un caso real pero menos frecuente; el flujo total funciona sin él.

**Independent Test**: de un grupo de 100 kg, descargar 60 kg con un motivo; comprobar que el recibido se compara con 60 kg, que quedan 40 kg a bordo y que el destino de esos 40 kg sigue la regla definida.

**Acceptance Scenarios**:

1. **Given** un grupo de 100 kg, **When** el conductor indica 60 kg, **Then** debe escribir el motivo, y la comparación del peso recibido se hace contra 60 kg.
2. **Given** un descargue parcial cerrado, **When** se consulta la carga a bordo, **Then** el grupo muestra los 40 kg restantes. Lo que queda se puede descargar en un punto posterior del recorrido del mismo gestor; si no hay ninguno, el recorrido se finaliza igual y queda marcado "pendiente de descargue" (aclaración 7).
3. **Given** una cantidad mayor que el total del grupo, **When** se intenta registrar, **Then** se rechaza.

---

### User Story 5 - Configurar la tolerancia de cada gestor (Priority: P2)

El administrador del gestor (o el personal de EcoLink para los gestores de referencia) configura el porcentaje de tolerancia. Ese porcentaje se usa para decidir qué descargues quedan pendientes de conciliación.

**Why this priority**: sin tolerancia configurada la comparación no tiene criterio; pero puede empezar con un valor por defecto.

**Independent Test**: configurar 2 % en un gestor que opera en EcoLink y 3 % en uno de referencia; comprobar que cada descargue usa la tolerancia de su gestor y que un cambio posterior no altera los descargues ya cerrados.

**Acceptance Scenarios**:

1. **Given** un gestor que opera en EcoLink, **When** su ADMINISTRADOR guarda una tolerancia (por ejemplo 2 %), **Then** queda en su registro y se usa en sus próximos descargues.
2. **Given** un gestor de referencia, **When** quien lo administra en EcoLink guarda su tolerancia, **Then** se usa en los descargues de ese gestor.
3. **Given** un descargue ya cerrado, **When** cambia la tolerancia del gestor, **Then** ese descargue conserva la tolerancia con la que se evaluó.
4. **Given** una tolerancia negativa o mayor que 100 %, **When** se guarda, **Then** se rechaza.

---

### Edge Cases

- **Grupo con residuos sin peso**: se advierte; la comparación usa solo lo que tiene peso y el grupo queda señalado como "comparación incompleta".
- **Varias plantas del mismo gestor en el recorrido**: en cada punto se ofrecen los grupos del gestor de esa planta cuyo tratamiento se realiza allí.
- **Cadena (Subgestor → Gestor) y delegada**: el gestor del grupo es la organización dueña de la planta del tratamiento aprobado. Lo que la planta no debe ver (D9/D10) sigue oculto.
- **Residuo adicional (spec 014)**: se suma a su grupo como cualquier otro residuo. Esto reemplaza la tarea pausada T047a.
- **Recolección no recogida**: no entra en ningún grupo.
- **Diferencia exactamente igual a la tolerancia**: se considera dentro de la tolerancia.
- **Peso recibido mayor que lo cargado**: se compara igual (diferencia positiva); la tolerancia aplica en ambos sentidos.
- **Manifiestos de cargue sin firmar**: el descargue sigue bloqueado como hoy (RN-193).
- **Salida del punto de descargue** (spec 014): en una planta que opera en EcoLink, la salida exige que OPERACIONES ya haya registrado el peso de lo descargado y que el manifiesto de descargue esté firmado (aclaraciones 6 y 8). En un gestor externo, la salida exige el registro y el comprobante.
- **Gestor sin tolerancia configurada**: se usa 0 % (cualquier diferencia queda pendiente de conciliación) y se avisa al configurarlo.

## Requirements *(mandatory)*

### Functional Requirements

**Carga a bordo por totales**

- **FR-001**: Al abrir el descargue de un punto con llegada registrada, el sistema DEBE mostrar lo que va a bordo para la planta de ese punto agrupado por tratamiento + gestor, con peso total (kg), número de residuos y número de generadores.
- **FR-002**: El sistema DEBE proponer por defecto descargar el total de cada grupo y permitir indicar una cantidad menor con motivo obligatorio; nunca una mayor.
- **FR-003**: Lo que va a bordo para otros gestores o tratamientos que no se reciben en esa planta NO DEBE ofrecerse para descargar allí y DEBE mostrarse como "sigue a bordo".
- **FR-004**: Si algún residuo del grupo no tiene peso registrado al recoger, el sistema DEBE advertirlo e identificar los residuos sin peso.

**Registro de lo recibido**

- **FR-005**: En un gestor que opera en EcoLink, el peso recibido de cada grupo DEBE registrarlo un usuario OPERACIONES de ese gestor; el transportador NO DEBE poder registrarlo.
- **FR-006**: En un gestor externo, la cantidad descargada de cada tratamiento DEBE registrarla el transportador (Conductor/Auxiliar asignado o Logística) y DEBE adjuntar al menos un comprobante (PDF o imagen) antes de cerrar el descargue.
- **FR-007**: Cada registro DEBE guardar la hora del servidor y el usuario, y mostrarse en hora de Bogotá.
- **FR-008**: El comprobante DEBE poder descargarse después por quien puede ver el descargue; EcoLink NO DEBE interpretarlo.

**Tolerancia y conciliación**

- **FR-009**: Cada gestor (de la plataforma o de referencia) DEBE tener un porcentaje de tolerancia configurable entre 0 y 100. Lo configura el ADMINISTRADOR del gestor; el de un gestor de referencia, quien hoy administra esos registros.
- **FR-010**: Por cada grupo descargado, el sistema DEBE calcular la diferencia entre lo recibido y lo descargado según la carga, en kg y en porcentaje sobre lo descargado según la carga.
- **FR-011**: Si el valor absoluto del porcentaje supera la tolerancia del gestor, el grupo y el descargue DEBEN quedar marcados "Pendiente de conciliación"; el descargue igual se cierra y, en un gestor de la plataforma, el manifiesto igual se genera.
- **FR-012**: El descargue DEBE guardar la tolerancia con la que se evaluó; un cambio posterior de la tolerancia NO DEBE alterarlo.
- **FR-013**: Los descargues pendientes de conciliación DEBEN poder listarse para el gestor y el transportador (el proceso de conciliación en sí queda fuera de alcance).

**Manifiesto de descargue**

- **FR-014**: En un gestor que opera en EcoLink, al registrar el peso el sistema DEBE generar el manifiesto de descargue con la planta, el gestor, el vehículo, el conductor, cada grupo con lo cargado, lo recibido y la diferencia, la marca de conciliación y la fecha y hora de llegada en hora de Bogotá. Lo firman en pantalla quien recibe (OPERACIONES) y el conductor o el auxiliar; firmado, se genera su PDF inmutable con la plantilla del manifiesto de cargue (aclaración 6).
- **FR-014a**: En una planta de EcoLink, la salida del punto de descargue DEBE exigir el peso registrado y el manifiesto de descargue firmado (aclaración 8). En un gestor externo, DEBE exigir el registro y el comprobante.
- **FR-014b**: Lo no descargado de un grupo DEBE seguir a bordo y poder descargarse en un punto posterior del mismo gestor; si el recorrido se finaliza con remanente, ese remanente DEBE quedar marcado "pendiente de descargue" y listarse para Logística (aclaración 7).
- **FR-015**: En un gestor externo, EcoLink NO DEBE generar manifiesto propio; el comprobante subido cumple esa función.

**Integración con el recorrido**

- **FR-016**: El descargue por totales DEBE reemplazar al "Descargado" actual del punto de descargue en el recorrido, conservando sus exigencias (llegada vigente y manifiestos de cargue firmados).
- **FR-017**: Lo que se registre por grupo DEBE quedar trazable a los residuos y recolecciones que lo componen, para el reparto futuro ("la macro"), sin repartirlo en esta spec.
- **FR-018**: El aislamiento entre organizaciones NO DEBE cambiar: la planta ve solo lo que se descarga en ella, sin datos ocultos de cadena o delegada; el transportador ve su recorrido.

### Key Entities

- **Grupo de descargue**: lo que va a bordo para una planta con un mismo tratamiento y gestor. Tiene peso cargado, número de residuos y de generadores, y la lista de residuos que lo componen.
- **Registro de descargue** (por punto): por cada grupo, la cantidad que se decide descargar, el motivo si es parcial, el peso recibido, la diferencia, la tolerancia aplicada, la marca de conciliación, quién registró y cuándo.
- **Comprobante de descargue externo**: archivo PDF o imagen ligado al registro de descargue de un gestor externo.
- **Tolerancia del gestor**: porcentaje en el registro de cada gestor.
- **Manifiesto de descargue** (existente, Fase 5): pasa a generarse desde el descargue por totales del recorrido en un gestor de la plataforma.

## Success Criteria *(mandatory)*

### Measurable Outcomes

- **SC-001**: En un descargue con 10 generadores y 2 tratamientos, el conductor registra lo que descarga en menos de 1 minuto, sin marcar residuo por residuo.
- **SC-002**: El 100 % de los descargues cerrados tienen peso recibido por grupo y, en gestores externos, al menos un comprobante.
- **SC-003**: El 100 % de los descargues con diferencia mayor que la tolerancia del gestor quedan marcados como pendientes de conciliación, y ninguno con diferencia igual o menor.
- **SC-004**: La suma de los grupos de un descargue coincide con la suma de lo recogido para esa planta (salvo lo que sigue a bordo por descargue parcial).
- **SC-005**: Cambiar la tolerancia de un gestor no altera ningún descargue ya cerrado.

## Assumptions

- Las cantidades se comparan en kg, usando el peso registrado al recoger (`actual_weight_kg`). Los residuos medidos en otras unidades necesitan su peso en kg.
- Un gestor sin tolerancia configurada usa 0 %.
- La tolerancia aplica en ambos sentidos (recibido mayor o menor que lo cargado).
- El comprobante acepta PDF e imágenes (JPG, PNG, WebP), con el mismo tamaño máximo que los demás archivos del sistema.
- Los gestores de referencia los administra hoy el personal de EcoLink o la organización que los registró; se mantiene ese criterio para su tolerancia.
- No se exige que la Solicitud de Descargue esté aprobada ni que haya cita para descargar, como hoy.
- El proceso de conciliación (discrepancias, disputa, acuerdo), el reparto ("la macro") y los certificados quedan fuera; esta spec solo deja la marca y los datos para ellos.
