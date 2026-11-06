# Feature Specification: Aprobación técnica del Subgestor y estados técnico y comercial independientes

**Feature Branch**: `008-aprobacion-tecnica-comercial`

**Created**: 2026-11-06 (reescrita el mismo día tras hablar el usuario con el equipo comercial)

**Status**: Draft

**Input**: User description: "Lo técnico es lo único que decide si el residuo queda Aprobado y puede usarse en solicitudes de servicio. Lo comercial es opcional, independiente y no afecta el estado del residuo. Si el residuo pasa por un Subgestor, se requieren dos aprobaciones técnicas: la del Gestor y, después, la del Subgestor. Lo comercial lo pueden registrar el Gestor y el Subgestor, cada uno por su lado. Los dos estados (técnico y comercial) deben verse en el residuo."

## Contexto

Verificación hecha el 2026-11-06. Hoy:

- **Dos ejes en la evaluación**: cada evaluación de tratamiento ya tiene un estado técnico y un estado comercial.
- **Camino técnico al Aprobado**: "Aprobar Técnico" deja el residuo **Clasificado**. Luego "Aprobar Residuo", un visto bueno de otra persona del mismo Gestor, lo deja **Aprobado**.
- **El eje comercial no bloquea nada** (decisión del 2026-08-14, que se **mantiene**).
- **En la cadena con Subgestor (spec 006)**: el Gestor asigna el tratamiento y aprueba lo técnico. El Subgestor no tiene ninguna aprobación propia, ni técnica ni comercial, sobre esa evaluación.
- **Evaluación delegada**: cuando el Subgestor registra la evaluación de un Gestor externo, lo técnico queda aprobado al registrarla.

Lo que el equipo comercial pide y hoy falta:
- la aprobación técnica del Subgestor en la cadena;
- un registro comercial del Subgestor;
- que los dos estados se vean en el residuo;
- quitar el paso "Aprobar Residuo".

## Decisiones del usuario (2026-11-06, tras hablar con el equipo comercial)

1. **Solo lo técnico decide el Aprobado.** Con la aprobación técnica el residuo queda **Aprobado** y puede usarse en solicitudes de servicio. Se **elimina** el paso "Aprobar Residuo".
2. **Lo comercial es opcional e independiente.** Se puede registrar desde que hay tratamiento asignado, antes o después de lo técnico, y **no cambia el estado del residuo**.
3. **Con Subgestor se requieren dos aprobaciones técnicas.**
   - Primero la del Gestor, que deja el residuo **Clasificado**.
   - Después se habilita la del Subgestor, que deja el residuo **Aprobado**.
   - Si cualquiera de los dos rechaza, la evaluación deja de ser viable.
4. **Evaluación delegada a un Gestor externo**: al registrarla, el Subgestor ya está dando su aprobación técnica. El residuo queda **Aprobado** con ese registro.
5. **Lo comercial lo registran el Gestor y el Subgestor**, cada uno por su lado:
   - el Gestor, frente a su cliente (el Subgestor, o el Generador si es directo);
   - el Subgestor, frente al Generador.
6. **Los dos estados, técnico y comercial, se ven en el residuo.**

Se mantienen de la primera versión de esta spec:
- el precio unitario es **opcional** para aprobar lo comercial;
- lo técnico se ejecuta con el permiso de **evaluar** y lo comercial con el permiso de **aprobar**, que cada organización asigna a su comercial.

## Decisiones del usuario tras la revisión de seguridad (2026-11-06, T031)

7. **Herencia de un preaprobado vía Subgestor = cadena (A3).** Si el Generador alcanza al Gestor del preaprobado solo a través de un Subgestor (sin vínculo directo activo Generador↔Gestor), la evaluación heredada nace como cadena: `forwarded_by` = ese Subgestor, técnica del Subgestor pendiente (el residuo queda Clasificado) y su comercial en Borrador, con el aviso al Subgestor. Con vínculo directo sigue siendo directa. Si hay varios Subgestores posibles, gana el vínculo Generador↔Subgestor activo más antiguo (criterio definido por el agente backend, a confirmar).
8. **El Generador de una cadena solo ve los requisitos del Gestor (M4).** Recibe los `requires_*` (sí/no); no recibe las notas técnicas del Gestor (tampoco su motivo de rechazo), sus restricciones ni sus notas detalladas. Si rechazó el Subgestor, ve el motivo del Subgestor. En la Actividad, la vuelta a Declarado por un rechazo del Gestor de una cadena se le muestra sin el motivo.
9. **Sin vínculo activo, la cadena se congela (B2).** Las acciones técnicas y comerciales (y la edición de términos) sobre una evaluación de cadena responden 422 si no está activo el vínculo que la sustenta: para el Gestor, Subgestor↔Gestor; para el Subgestor, además Generador↔Subgestor. EcoLink queda exento. Las evaluaciones directas no se congelan, porque pueden existir sin vínculo Generador↔Gestor (p. ej. la evaluación propia de un preaprobado de referencia).
10. **Permisos de evaluar y aprobar en Subgestores.** `treatment_approvals.evaluate` y `treatment_approvals.approve` se pueden asignar también en organizaciones Subgestoras; siguen prohibidos para un Generador puro.

## User Scenarios & Testing *(mandatory)*

### User Story 1 - Generador directo: la aprobación técnica deja el residuo Aprobado (Priority: P1)

Un Generador pide la evaluación a un Gestor y el Gestor asigna el tratamiento. Cuando el Técnico Ambiental del Gestor aprueba lo técnico, el residuo queda Aprobado y ya se puede usar en solicitudes de servicio. No hay un paso adicional.

**Why this priority**: Es el caso más común y elimina un paso que hoy confunde.

**Independent Test**: Asignar un tratamiento, aprobar lo técnico y comprobar que el residuo queda Aprobado y que aparece en el asistente de solicitud de servicio, sin tocar nada comercial.

**Acceptance Scenarios**:

1. **Given** una evaluación directa con tratamiento asignado, **When** el Técnico Ambiental del Gestor aprueba lo técnico, **Then** el residuo queda Aprobado.
2. **Given** ese residuo Aprobado con el estado comercial todavía en Borrador, **When** el Generador crea una solicitud de servicio, **Then** puede incluirlo.
3. **Given** el detalle de la evaluación, **Then** no aparece el botón "Aprobar Residuo".
4. **Given** una evaluación directa, **When** el Técnico rechaza lo técnico, **Then** el residuo vuelve a Declarado si no le queda otro trabajo de evaluación activo (regla vigente).

---

### User Story 2 - Con Subgestor: aprueban el Gestor y luego el Subgestor (Priority: P1)

Un Generador pide la evaluación a un Subgestor, el Subgestor la reenvía a un Gestor y el Gestor asigna el tratamiento.
- Cuando el Gestor aprueba lo técnico, el residuo queda Clasificado y al Subgestor se le habilita su propia aprobación técnica.
- Cuando el Subgestor aprueba, el residuo queda Aprobado.
- Si el Subgestor rechaza, la evaluación deja de ser viable.

**Why this priority**: Es la regla nueva que hoy falta: un residuo no debe quedar Aprobado solo con el visto bueno del Gestor cuando pasó por un Subgestor.

**Independent Test**: Con una cadena Generador → Subgestor → Gestor, comprobar estas tres cosas:
- el Subgestor no puede aprobar antes que el Gestor;
- tras la aprobación del Gestor el residuo queda Clasificado y no aparece en el asistente de solicitud;
- tras la aprobación del Subgestor queda Aprobado y sí aparece.

**Acceptance Scenarios**:

1. **Given** una evaluación reenviada con tratamiento asignado, **When** el Subgestor intenta aprobar lo técnico antes que el Gestor, **Then** el sistema lo rechaza y no le muestra la acción.
2. **Given** esa evaluación, **When** el Gestor aprueba lo técnico, **Then** el residuo queda Clasificado y el Subgestor ve habilitadas "Aprobar Técnico" y "Rechazar Técnico".
3. **Given** el residuo Clasificado, **When** el Generador crea una solicitud de servicio, **Then** el residuo no se ofrece.
4. **Given** el residuo Clasificado, **When** el Subgestor aprueba lo técnico, **Then** el residuo queda Aprobado.
5. **Given** el residuo Clasificado, **When** el Subgestor rechaza lo técnico con un motivo, **Then** la evaluación deja de ser viable y el residuo vuelve a Declarado si no le queda otro trabajo activo.
6. **Given** esa evaluación, **When** un usuario del Gestor intenta dar la aprobación técnica del Subgestor, o un usuario del Subgestor la del Gestor, **Then** el sistema lo rechaza.

---

### User Story 3 - Evaluación delegada a un Gestor externo (Priority: P2)

Cuando el Subgestor registra la evaluación de un Gestor externo, ese registro cuenta como la aprobación técnica del Gestor y del Subgestor, y el residuo queda Aprobado.

**Why this priority**: Camino menos frecuente; hoy deja el residuo Clasificado, esperando un "Aprobar Residuo" que ya no existirá.

**Independent Test**: Registrar una evaluación delegada y comprobar que el residuo queda Aprobado sin más pasos.

**Acceptance Scenarios**:

1. **Given** un residuo en evaluación por un Subgestor, **When** el Subgestor registra la evaluación de un Gestor externo, **Then** las dos aprobaciones técnicas quedan dadas y el residuo queda Aprobado.

---

### User Story 4 - Registro comercial independiente del Gestor y del Subgestor (Priority: P2)

Desde que hay tratamiento asignado, el comercial del Gestor puede cotizar, negociar, aprobar, rechazar o cancelar lo comercial frente a su cliente, y el comercial del Subgestor lo mismo frente al Generador. Puede hacerse antes, durante o después de lo técnico, y nada de eso cambia el estado del residuo. El precio es opcional.

**Why this priority**: Es la mitad comercial del pedido. No bloquea el uso del residuo, por eso es P2.

**Independent Test**: En una cadena con Subgestor:
- registrar la comercial del Subgestor como Aprobada y la del Gestor como En Negociación;
- comprobar que cada uno ve y edita solo la suya y que el residuo no cambia de estado;
- rechazar lo comercial y comprobar que el residuo tampoco cambia.

**Acceptance Scenarios**:

1. **Given** una evaluación directa con tratamiento asignado y lo técnico pendiente, **When** el comercial del Gestor aprueba lo comercial, **Then** queda aprobado y el residuo no cambia de estado.
2. **Given** una evaluación reenviada, **When** el comercial del Subgestor registra su precio y aprueba su comercial, **Then** queda aprobada la comercial del Subgestor y la del Gestor no cambia.
3. **Given** esa evaluación, **When** el Gestor intenta editar la comercial del Subgestor, o al revés, **Then** el sistema lo rechaza.
4. **Given** un residuo Aprobado, **When** se rechaza o cancela cualquiera de las comerciales, **Then** el residuo sigue Aprobado y se puede usar en solicitudes.
5. **Given** una evaluación sin precio, **When** se aprueba lo comercial, **Then** se acepta.

---

### User Story 5 - Los dos estados visibles en el residuo (Priority: P2)

En el detalle y en el listado del residuo, y en el listado de Evaluaciones de Tratamiento, se ven por separado el **estado técnico** y el **estado comercial**. Cada organización ve los que le corresponden:
- **Generador**: ve el estado técnico general (Pendiente, En evaluación del Subgestor, Aprobado, Rechazado) y el comercial de su contraparte (el Subgestor si lo hubo). No ve los datos del Gestor (spec 006).
- **Subgestor**: ve las dos aprobaciones técnicas (la del Gestor y la suya) y las dos comerciales (la del Gestor frente a él y la suya frente al Generador).
- **Gestor**: ve su técnica y su comercial.
- **EcoLink**: ve todo.

**Why this priority**: Pedido explícito del equipo comercial. Además resuelve la confusión que motivó esta spec: ver "En Negociación" con el residuo Aprobado es correcto, porque son dos estados independientes, pero tiene que leerse así.

**Independent Test**: Con una cadena con Subgestor y estados distintos en cada eje, entrar como Generador, Subgestor, Gestor y EcoLink y comprobar lo que ve cada uno.

**Acceptance Scenarios**:

1. **Given** un residuo con evaluación vigente, **When** su dueño abre el detalle, **Then** ve el estado técnico y el comercial por separado, con el nombre de cada uno ("Evaluación técnica", "Evaluación comercial").
2. **Given** una cadena con Subgestor, **When** el Generador mira el residuo, **Then** ve el estado comercial del Subgestor y nunca el del Gestor.
3. **Given** el listado de Evaluaciones de Tratamiento, **Then** muestra el estado técnico y el comercial que le corresponden a la organización que mira.

---

### Edge Cases

- **Residuo con varias evaluaciones**: el detalle del residuo muestra los estados de la evaluación vigente más avanzada (Aprobada, luego Clasificada, luego en revisión) y permite ver las demás desde la pestaña de evaluaciones.
- **El Gestor rechaza después de que el Subgestor aprobó**: no puede ocurrir, porque el Subgestor solo aprueba después del Gestor y el Gestor ya no puede cambiar una técnica en estado final.
- **Herencia desde un preaprobado (spec 004)**: el tratamiento heredado llega con la técnica aprobada. Si la evaluación es directa, el residuo queda Aprobado. Si el preaprobado se usa dentro de una cadena con Subgestor, falta la aprobación técnica del Subgestor y el residuo queda Clasificado.
- **Residuos ya Aprobados antes del cambio**: siguen Aprobados.
- **Residuos Clasificados antes del cambio en una evaluación directa**: quedaron esperando el "Aprobar Residuo" que desaparece. Pasan a Aprobado (ver Assumptions).
- **Residuo en Borrador o Suspendido**: no admite acciones técnicas ni comerciales (regla de spec 006).
- **Personal de EcoLink**: puede ejecutar cualquier aprobación, como hoy.

## Requirements *(mandatory)*

### Functional Requirements

**Eje técnico**

- **FR-001**: En una evaluación **directa**, la aprobación técnica del Gestor deja el residuo **Aprobado**.
- **FR-002**: En una evaluación **con Subgestor** (reenviada), la aprobación técnica del Gestor deja el residuo **Clasificado**. La aprobación técnica del Subgestor lo deja **Aprobado**.
- **FR-003**: La aprobación técnica del Subgestor solo se habilita después de la del Gestor.
- **FR-004**: El rechazo técnico, del Gestor o del Subgestor, deja la evaluación sin viabilidad. El residuo vuelve a Declarado solo si no le queda otro trabajo de evaluación activo (regla vigente). El rechazo del Subgestor exige motivo, igual que el del Gestor.
- **FR-005**: En una evaluación **delegada**, el registro cuenta como las dos aprobaciones técnicas y deja el residuo **Aprobado**.
- **FR-006**: Se elimina el paso "Aprobar Residuo". La única vía a Aprobado es la de FR-001, FR-002 y FR-005.
- **FR-007**: Un residuo se puede usar en una solicitud de servicio solo si está Aprobado y la evaluación elegida tiene todas sus aprobaciones técnicas: la del Gestor y, si hubo Subgestor, también la del Subgestor. Lo comercial no se exige.

**Eje comercial**

- **FR-008**: Cada evaluación tiene un registro comercial del **Gestor**. Si hay Subgestor, además tiene uno del **Subgestor**. Cada registro tiene su estado (Borrador, Cotizado, En Negociación, Aprobado, Rechazado, Cancelado) y sus términos (precio unitario, moneda, unidad de cobro, notas).
- **FR-009**: Cada registro comercial lo gestiona solo su dueño. Se habilita desde que hay tratamiento asignado, en cualquier momento, y el precio es opcional.
- **FR-010**: Ningún cambio comercial modifica el estado del residuo ni su viabilidad.

**Quién ejecuta**

- **FR-011**: Las acciones técnicas requieren el permiso de evaluar, y las comerciales el permiso de aprobar, cada una en la organización dueña de esa aprobación o de ese registro. El personal de EcoLink puede ejecutar cualquiera.

**Visibilidad**

- **FR-012**: El detalle y el listado del residuo, y el listado de Evaluaciones de Tratamiento, muestran el estado técnico y el comercial por separado, según lo que ve cada organización (US5).
- **FR-013**: El Generador nunca ve la aprobación técnica ni el registro comercial del Gestor cuando hubo Subgestor. Su estado técnico se muestra como uno solo, y "En evaluación del Subgestor" cuenta como pendiente.
- **FR-014**: El detalle de la evaluación indica qué aprobación técnica falta, por ejemplo "Falta la aprobación técnica del Subgestor".

**Compatibilidad**

- **FR-015**: Los residuos ya Aprobados no cambian.
- **FR-016**: Al aplicar este cambio, los residuos Clasificados cuya evaluación vigente es directa y tiene la técnica aprobada pasan a Aprobado, porque el paso que los esperaba desaparece. Los que están en una cadena con Subgestor quedan Clasificados, esperando la aprobación del Subgestor.

### Key Entities

- **Evaluación de tratamiento**: se amplía con la aprobación técnica del Subgestor (estado, quién, cuándo, notas) y el registro comercial del Subgestor (estado, quién, cuándo, términos). Los dos solo existen cuando la evaluación pasó por un Subgestor.
- **Estado técnico general del residuo**: Aprobado si todas las aprobaciones técnicas que aplican están dadas; Rechazado si alguna se rechazó; Pendiente en los demás casos.

## Success Criteria *(mandatory)*

### Measurable Outcomes

- **SC-001**: El 100 % de los residuos que pasaron por un Subgestor y quedaron Aprobados después del cambio tienen las dos aprobaciones técnicas.
- **SC-002**: Un residuo directo queda Aprobado con una sola acción técnica, sin un segundo paso.
- **SC-003**: Ningún cambio comercial (aprobar, rechazar, cancelar) cambia el estado de un residuo.
- **SC-004**: En ninguna respuesta que recibe el Generador aparecen la aprobación técnica ni el registro comercial del Gestor de una cadena con Subgestor.
- **SC-005**: Un residuo Clasificado en una cadena con Subgestor no se ofrece en el asistente de solicitud de servicio.

## Assumptions

- **Residuos Clasificados existentes (FR-016)**: se pasan a Aprobado en una sola operación, registrada en el historial del residuo. El usuario no lo pidió de forma explícita; es la consecuencia directa de eliminar el paso final. Si prefiere dejarlos Clasificados, alguien tendría que aprobarlos por EcoLink.
- **El registro comercial del Gestor en una cadena** es su relación con el Subgestor. El Generador no lo ve.
- **Cotizar y Negociar** siguen siendo estados intermedios opcionales.
- **Avisos por correo**: se agrega uno al Subgestor cuando el Gestor aprueba lo técnico y queda pendiente su aprobación. Es el mismo patrón de los correos de la spec 006. Sin él, el Subgestor solo se enteraría entrando a mirar.
- No se crean permisos nuevos.
