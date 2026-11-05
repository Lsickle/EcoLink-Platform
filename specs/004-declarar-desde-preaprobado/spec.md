# Feature Specification: Declarar un residuo a partir de un residuo preaprobado

**Feature Branch**: `004-declarar-desde-preaprobado`

**Created**: 2026-11-04

**Status**: Draft

**Input**: User description: "Declarar un residuo a partir de un residuo preaprobado. Decisiones del usuario (2026-11-03): (1) visibilidad solo con relación comercial activa, directa o a través del Subgestor, aplicada también a la sugerencia pasiva existente; (2) el asistente se llena con los datos del preaprobado, la clasificación (corrientes Y/A, códigos UN, peligrosidad) queda fija y el resto es editable; (3) al declarar se crea automáticamente la solicitud de evaluación con el tratamiento del preaprobado (corregido 2026-11-04: hereda la aprobación técnica, ver Contexto); (4) se mantiene la sugerencia pasiva para 'Residuo Nuevo' con la misma regla de visibilidad. El residuo creado es del Generador y conserva referencia a su preaprobado de origen."

## Contexto

Un **residuo preaprobado** lo publica una organización Gestor. Describe un residuo tipo con su clasificación (corrientes Y/A, códigos UN, características de peligrosidad) y un tratamiento de una de sus sedes, que queda aprobado técnicamente desde que se crea. El 2026-11-03 su formulario se alineó con el de la declaración precisamente para que sirva de base a los Generadores.

Hoy ese propósito no se cumple:

- En el paso 1 del asistente de declaración, la opción **"Residuo Preaprobado"** está deshabilitada con el rótulo "Próximamente".
- Existe una **sugerencia pasiva** ("Tratamiento Preaprobado Detectado"). Al escribir la primera corriente o el primer código UN de un residuo nuevo, propone los preaprobados que coinciden. Esta sugerencia **no filtra por relación comercial**: un Generador puede ver preaprobados, con su organización, tratamiento y sede, de cualquier Gestor de la plataforma, aunque no tenga ningún vínculo con él. Es una exposición de información entre organizaciones que esta funcionalidad cierra.
- **Usar la sugerencia hereda la aprobación técnica.** Así funciona desde la Fase 3 (2026-08-18). La nueva solicitud toma la aprobación técnica del Gestor, sin que el Gestor vuelva a confirmarla, y el residuo pasa a **Clasificado**, a la espera solo de la aprobación final. Es el comportamiento que se conserva (usuario, 2026-11-04).
- **Defecto: la herencia ocurre en Borrador.** Se aplica en el momento de usar la sugerencia, con el residuo todavía en Borrador dentro del asistente. Así, el residuo salta de Borrador a Clasificado sin pasar por las validaciones de la declaración (cantidad, sede, ficha de seguridad), y después el botón Declarar falla, porque solo se declara un residuo en Borrador.
- **Textos incorrectos.** El mensaje del asistente y la ayuda del listado de preaprobados dicen que el Gestor debe confirmar la solicitud, y eso no es cierto.

Corrección acordada (2026-11-04): en los dos caminos, usar un preaprobado y usar la sugerencia, la herencia ocurre **al declarar**, después de las validaciones de la declaración.

## User Scenarios & Testing *(mandatory)*

### User Story 1 - Solo se ven preaprobados de Gestores con relación comercial activa (Priority: P1)

Cuando se declara un residuo para un Generador, sea el propio Generador, un Subgestor o Gestor que declara a su nombre, o el personal de EcoLink, solo se ofrecen los residuos preaprobados de Gestores con los que ese Generador tiene una relación comercial activa. La relación puede ser directa (Generador–Gestor) o a través de un Subgestor: el Generador tiene relación activa con un Subgestor, y ese Subgestor la tiene con el Gestor. Esto vale igual para el catálogo de la opción "Residuo Preaprobado" y para la sugerencia pasiva.

**Why this priority**: Cierra una exposición real de datos entre organizaciones que existe hoy. Además es requisito de las otras dos historias, porque nada debe ofrecerse fuera de esta regla.

**Independent Test**: Con dos Gestores que publican preaprobados de la misma corriente, y un Generador vinculado solo al primero, se comprueba que la sugerencia pasiva y el catálogo solo muestran los del primero.

**Acceptance Scenarios**:

1. **Given** un Generador con relación activa directa con el Gestor A y ninguna con el Gestor B, **When** se buscan preaprobados para un residuo suyo, **Then** solo aparecen los del Gestor A.
2. **Given** un Generador con relación activa con un Subgestor, que a su vez tiene relación activa con el Gestor C, **When** se buscan preaprobados, **Then** aparecen los del Gestor C.
3. **Given** el caso anterior pero con la relación Subgestor–Gestor C inactiva, **When** se buscan preaprobados, **Then** no aparecen los del Gestor C.
4. **Given** una relación Generador–Gestor que existió y fue desactivada, **When** se buscan preaprobados, **Then** no aparecen los de ese Gestor.
5. **Given** un Subgestor, un Gestor o el personal de EcoLink que declara a nombre de un Generador, **When** se buscan preaprobados, **Then** se aplica la regla con las relaciones **de ese Generador**, no las de quien declara.
6. **Given** un preaprobado inactivo, o sin un tratamiento técnicamente aprobado y activo, **When** se buscan preaprobados, **Then** no aparece.
7. **Given** un usuario que intenta usar un preaprobado no visible para ese Generador (por ejemplo, pidiéndolo directamente por su identificador), **When** lo intenta, **Then** se le niega sin revelar si el preaprobado existe.

---

### User Story 2 - Declarar a partir de un preaprobado (Priority: P1)

En el paso 1 del asistente, el usuario elige la opción "Residuo Preaprobado", ahora habilitada. Ve el catálogo de preaprobados visibles para ese Generador, con nombre, Gestor que lo ofrece, clasificación y tratamiento con su sede. Puede buscar por nombre. Al elegir uno, el asistente se llena con nombre, descripción, categoría, estado físico, unidad de medida, frecuencia de generación, corrientes Y/A, códigos UN y características de peligrosidad del preaprobado.

La clasificación (corrientes Y/A, códigos UN y características de peligrosidad) queda **fija**, porque la validez del tratamiento preaprobado depende de ella. El resto de los datos heredados se puede editar. También se hereda la ficha de seguridad (SDS) del preaprobado, si el Gestor la adjuntó. El usuario completa lo propio de su residuo: sede, cantidad y fotografías. Si el preaprobado no trae ficha y el residuo es peligroso, el usuario debe adjuntarla, regla vigente desde el 2026-11-03. Antes de declarar puede reemplazar la ficha heredada por la suya.

Al declarar, y solo después de pasar las validaciones de la declaración, se crea automáticamente la solicitud de evaluación con el tratamiento de sede del preaprobado. La solicitud hereda la aprobación técnica que el Gestor ya dio sobre el preaprobado, con lo comercial en borrador, y el residuo queda **Clasificado**. Nunca llega solo a Aprobado: la aprobación final sigue siendo un acto humano. El residuo creado pertenece al Generador, no es un preaprobado, y guarda la referencia al preaprobado del que salió.

**Why this priority**: Es el objetivo de los preaprobados según el usuario: que el Generador declare más rápido y con una clasificación ya validada por el Gestor.

**Independent Test**: Con un Generador vinculado a un Gestor que publica un preaprobado peligroso con ficha de seguridad, se elige el preaprobado, se cambia el nombre, se completan sede y cantidad sin adjuntar ficha, y se declara. Se comprueba que el residuo queda declarado con la clasificación del preaprobado, que existe una solicitud de evaluación con su tratamiento y la aprobación técnica heredada, que el residuo quedó Clasificado y que referencia al preaprobado.

**Acceptance Scenarios**:

1. **Given** el paso 1 del asistente, **When** el usuario lo abre, **Then** la opción "Residuo Preaprobado" está habilitada y ya no dice "Próximamente".
2. **Given** un Generador sin ningún preaprobado visible, **When** elige "Residuo Preaprobado", **Then** ve un mensaje que explica que no hay preaprobados de sus Gestores vinculados y puede volver a "Residuo Nuevo".
3. **Given** un preaprobado elegido, **When** el asistente avanza, **Then** nombre, descripción, categoría, estado físico, unidad, frecuencia, corrientes, códigos UN y características de peligrosidad aparecen con los valores del preaprobado.
4. **Given** un residuo armado desde un preaprobado, **When** el usuario intenta agregar o quitar una corriente, un código UN o una característica de peligrosidad, **Then** no puede, y el asistente explica que la clasificación viene del preaprobado.
5. **Given** un residuo armado desde un preaprobado, **When** el usuario cambia nombre, descripción, categoría, estado físico, unidad o frecuencia, **Then** el cambio se conserva al declarar.
6. **Given** un preaprobado peligroso que trae ficha de seguridad, **When** el usuario lo elige, **Then** el residuo queda con esa ficha y se puede declarar sin adjuntar otra; antes de declarar el usuario puede reemplazarla por la suya.
7. **Given** un preaprobado peligroso (con corriente Y/A o característica de peligrosidad) sin ficha de seguridad, **When** el usuario intenta declarar sin adjuntar una, **Then** no puede hasta adjuntarla.
8. **Given** un residuo armado desde un preaprobado y completo, **When** se declara, **Then** se crea una solicitud de evaluación del tratamiento de sede del preaprobado con la aprobación técnica heredada (quién y cuándo aprobó salen del preaprobado, no de quien declara) y lo comercial en borrador; el residuo queda Clasificado y no Aprobado.
9. **Given** un residuo declarado desde un preaprobado, **When** se consulta, **Then** se puede saber de qué preaprobado salió.
10. **Given** un residuo armado desde un preaprobado, **When** se intenta cambiar su clasificación por cualquier otro medio (por ejemplo, una petición que no pasa por el asistente) antes de declararlo, **Then** el sistema la rechaza; la regla no depende solo de la pantalla.
11. **Given** un usuario que eligió un preaprobado y luego decide no usarlo, **When** cambia a "Residuo Nuevo" antes de declarar, **Then** puede hacerlo; la clasificación deja de estar fija y no se crea la solicitud automática.

---

### User Story 3 - Ficha de seguridad del preaprobado y su ajuste posterior (Priority: P2)

El Gestor puede adjuntar una ficha de seguridad (SDS) al crear o editar un residuo preaprobado. Hoy el preaprobado no la admite. Esa ficha la heredan los residuos que se declaran a partir de él (Historia 2).

Después de declarar, el Generador puede reemplazar la ficha de su residuo desde la edición del residuo, mientras el residuo no esté Aprobado (aprobación final). Desde Aprobado, o si está Suspendido, la ficha queda fija, igual que el resto del residuo, que en esos estados solo puede editar EcoLink (decisión del usuario, 2026-11-04).

**Why this priority**: Le ahorra al Generador conseguir una ficha que el Gestor ya tiene para el residuo tipo. La ventana de ajuste le permite corregirla con la de su producto real antes de que el Gestor la evalúe.

**Independent Test**: El Gestor adjunta una ficha al preaprobado y el Generador declara desde él; el residuo queda con esa ficha. Con el residuo Clasificado, el Generador la reemplaza desde la edición. Una vez el residuo recibe la aprobación final, ya no puede reemplazarla.

**Acceptance Scenarios**:

1. **Given** el formulario de creación o edición de un preaprobado, **When** el Gestor adjunta una ficha de seguridad, **Then** queda guardada con el preaprobado y se ve en su detalle.
2. **Given** un residuo declarado (Declarado, En Revisión o Clasificado), **When** el Generador edita el residuo, **Then** puede reemplazar la ficha de seguridad.
3. **Given** un residuo Aprobado o Suspendido, **When** el Generador edita el residuo, **Then** no puede reemplazar la ficha de seguridad y el sistema le explica por qué.
4. **Given** un residuo peligroso, **When** el Generador intenta quitar la ficha sin poner otra, **Then** no puede, porque la ficha sigue siendo obligatoria.
5. **Given** que el Generador reemplazó la ficha heredada, **When** se consulta el preaprobado, **Then** su ficha no cambió; el reemplazo solo afecta al residuo del Generador.
6. **Given** que el Gestor cambia o quita la ficha del preaprobado, **When** se consulta un residuo ya declarado desde él, **Then** el residuo conserva la ficha que tenía.

---

### User Story 4 - Sugerencia pasiva para residuos nuevos (Priority: P2)

Cuando el usuario declara con "Residuo Nuevo" y escribe corrientes o códigos UN que coinciden con un preaprobado, la sugerencia "Tratamiento Preaprobado Detectado" sigue apareciendo como hoy, pero solo con preaprobados visibles según la regla de la Historia 1. Usarla ya no aplica nada en el momento: deja elegido ese tratamiento, y la solicitud con la aprobación técnica heredada se crea **al declarar**, con las mismas validaciones y el mismo resultado que en la Historia 2. A diferencia de la Historia 2, la clasificación del residuo sigue editable; si al declarar el residuo ya no coincide con el preaprobado, no se hereda nada. También se corrigen los textos que dicen que el Gestor debe confirmar la solicitud.

**Why this priority**: Ya existe y funciona. El cambio es aplicarle la regla de visibilidad, que se valida con la Historia 1, y confirmar que convive con la nueva opción.

**Independent Test**: Declarar un residuo nuevo con una corriente que coincide con preaprobados de un Gestor vinculado y de otro no vinculado. Se comprueba que solo se sugiere el del vinculado, que usarlo no cambia el estado del residuo en Borrador y que, al declarar, se crea la solicitud con la aprobación técnica heredada y el residuo queda Clasificado.

**Acceptance Scenarios**:

1. **Given** un residuo nuevo con una corriente que coincide con preaprobados de un Gestor vinculado y de uno no vinculado, **When** aparece la sugerencia, **Then** solo incluye el del vinculado.
2. **Given** la sugerencia con un preaprobado visible, **When** el usuario la usa, **Then** el residuo sigue en Borrador, el asistente muestra el tratamiento elegido y la clasificación sigue editable.
2b. **Given** un residuo nuevo con un tratamiento sugerido elegido, **When** se declara y pasa las validaciones, **Then** se crea la solicitud con la aprobación técnica heredada y el residuo queda Clasificado.
2c. **Given** un residuo nuevo con un tratamiento sugerido elegido y le faltan datos de la declaración (por ejemplo la ficha de un peligroso), **When** se intenta declarar, **Then** no se declara ni se hereda nada.
2d. **Given** un residuo nuevo con un tratamiento sugerido elegido, al que luego se le cambió la clasificación de modo que ya no comparte corriente ni código UN con el preaprobado, **When** se declara, **Then** se declara sin heredar el tratamiento y el usuario recibe un aviso.
3. **Given** un residuo armado desde un preaprobado (Historia 2), **When** avanza el asistente, **Then** no se muestra la sugerencia pasiva, porque el tratamiento ya viene del preaprobado.

---

### Edge Cases

- **El preaprobado deja de estar disponible antes de declarar**: el Gestor lo inactiva, se inactiva su tratamiento o se desactiva la relación comercial. Al declarar, la disponibilidad se verifica de nuevo. Si ya no es visible, el residuo se declara de todos modos, sin la solicitud automática, y el usuario recibe un aviso de que el tratamiento preaprobado ya no está disponible. La clasificación ya heredada se conserva.
- **El Gestor edita el preaprobado después de que el residuo se armó a partir de él**: el residuo del Generador conserva los datos que heredó en su momento. No se sincroniza.
- **Ya existe una solicitud del mismo tratamiento para ese residuo** (por ejemplo, porque se usó la sugerencia pasiva antes de cambiar de opción): no se crea una segunda solicitud duplicada.
- **El usuario elige un preaprobado y luego otro distinto antes de declarar**: los datos y la clasificación se reemplazan por los del nuevo preaprobado, y la referencia de origen apunta al último elegido.
- **El Generador declara para una organización propia que también es Gestor del preaprobado**: no aplica. Un preaprobado de la misma organización del Generador no se ofrece, porque la regla exige una relación comercial con otra organización.
- **Un catálogo heredado (categoría, unidad, estado físico, frecuencia) está inactivo cuando el Generador lo usa**: el campo queda vacío y el usuario lo completa, igual que en un residuo nuevo. La clasificación heredada (corrientes, UN, peligrosidad) no cambia.
- **Varios Gestores vinculados publican preaprobados parecidos**: todos aparecen en el catálogo, cada uno identificado con el Gestor que lo ofrece.

## Requirements *(mandatory)*

### Functional Requirements

**Visibilidad (Historia 1)**

- **FR-001**: El sistema MUST ofrecer a un Generador solo los preaprobados de organizaciones Gestor con las que ese Generador tiene una relación comercial activa, directa, o a través de un Subgestor con el que tenga relación activa y que a su vez tenga relación activa con ese Gestor.
- **FR-002**: La regla de FR-001 MUST aplicarse a la organización Generadora dueña del residuo, sin importar quién declare: el propio Generador, un Subgestor o Gestor a su nombre, o el personal de EcoLink.
- **FR-003**: La regla de FR-001 MUST aplicarse por igual al catálogo de la opción "Residuo Preaprobado", a la sugerencia pasiva y a toda acción que use un preaprobado (armar el residuo, usar la sugerencia, crear la solicitud automática).
- **FR-004**: El sistema MUST ofrecer solo preaprobados activos que tengan al menos un tratamiento técnicamente aprobado y activo.
- **FR-005**: Ante un intento de usar un preaprobado no visible para ese Generador, el sistema MUST negarlo con la misma respuesta que daría si el preaprobado no existiera.

**Declarar desde un preaprobado (Historia 2)**

- **FR-006**: El asistente de declaración MUST habilitar la opción "Residuo Preaprobado" en el paso 1, con un catálogo de los preaprobados visibles que muestre nombre, Gestor que lo ofrece, corrientes Y/A y códigos UN, y tratamiento con su sede, y que permita buscar por nombre.
- **FR-007**: Al elegir un preaprobado, el sistema MUST llenar el residuo con nombre, descripción, categoría, estado físico, unidad de medida, frecuencia de generación, corrientes Y/A, códigos UN y características de peligrosidad del preaprobado.
- **FR-008**: El sistema MUST impedir agregar o quitar corrientes Y/A, códigos UN o características de peligrosidad en un residuo armado desde un preaprobado, tanto en el asistente como en cualquier otra vía de modificación, mientras conserve el preaprobado como origen.
- **FR-009**: El sistema MUST permitir editar nombre, descripción, categoría, estado físico, unidad y frecuencia heredados.
- **FR-010**: El sistema MUST exigir al residuo armado desde un preaprobado los mismos requisitos de declaración que a un residuo nuevo. Esto incluye sede, cantidad y la ficha de seguridad cuando el residuo es peligroso. La ficha heredada del preaprobado cumple ese requisito.
- **FR-010b**: Al elegir un preaprobado con ficha de seguridad, el sistema MUST darle al residuo del Generador su propia copia de esa ficha, sin enlazarla al archivo del preaprobado, para que los cambios en uno no afecten al otro. Antes de declarar, el usuario MUST poder reemplazarla.
- **FR-011**: Al declarar un residuo armado desde un preaprobado todavía visible, y solo después de pasar todas las validaciones de la declaración, el sistema MUST crear automáticamente una solicitud de evaluación con el tratamiento de sede de ese preaprobado. La solicitud hereda la aprobación técnica del preaprobado, con quién y cuándo se aprobó tomados del origen, y deja el eje comercial en borrador. El residuo MUST quedar Clasificado y MUST NOT pasar a Aprobado sin la aprobación final humana (comportamiento de la Fase 3, 2026-08-18, confirmado de nuevo el 2026-11-04).
- **FR-012**: El sistema MUST no crear una solicitud duplicada si el residuo ya tiene una para ese mismo tratamiento.
- **FR-013**: Si al declarar el preaprobado de origen ya no es visible (FR-001/FR-004), el sistema MUST declarar el residuo sin crear la solicitud automática y MUST avisar al usuario que el tratamiento preaprobado ya no está disponible.
- **FR-014**: El residuo creado MUST pertenecer al Generador como un residuo ordinario, no como preaprobado, y MUST conservar la referencia al preaprobado de origen, consultable después de declarado.
- **FR-015**: El usuario MUST poder cambiar a "Residuo Nuevo" o elegir otro preaprobado antes de declarar. Al cambiar a "Residuo Nuevo", el residuo deja de tener origen y la clasificación vuelve a ser editable. Al elegir otro, los datos heredados y el origen se reemplazan.
- **FR-016**: Cambios posteriores del Gestor sobre el preaprobado MUST NOT modificar los residuos ya armados a partir de él.

**Ficha de seguridad (Historia 3)**

- **FR-016b**: El Gestor MUST poder adjuntar, reemplazar o quitar una ficha de seguridad al crear o editar un residuo preaprobado. En el preaprobado la ficha es opcional y sigue las mismas reglas de tipo y tamaño que la ficha de un residuo declarado.
- **FR-016c**: El Generador MUST poder reemplazar la ficha de seguridad de su residuo declarado desde la edición del residuo mientras el residuo no esté Aprobado ni Suspendido. En esos dos estados, el sistema MUST rechazar el reemplazo por cualquier vía, no solo en la pantalla, salvo para el personal de EcoLink, igual que el resto de la edición.
- **FR-016d**: En un residuo peligroso, el sistema MUST impedir quitar la ficha de seguridad sin reemplazarla.
- **FR-016e**: El reemplazo de la ficha MUST quedar registrado en la auditoría. La ficha anterior se conserva como inactiva y no se borra.

**Sugerencia pasiva (Historia 4)**

- **FR-017**: La sugerencia pasiva para residuos nuevos MUST mostrarse solo con los preaprobados visibles según FR-001/FR-004.
- **FR-017b**: Usar la sugerencia MUST NOT cambiar el estado del residuo ni crear la solicitud en ese momento. Solo deja elegido el tratamiento. La solicitud con la aprobación técnica heredada MUST crearse al declarar, igual que en FR-011, siempre que el residuo siga compartiendo al menos una corriente Y/A o un código UN con el preaprobado y este siga visible. Si no se cumple, se declara sin heredar y se avisa al usuario.
- **FR-017c**: El mensaje del asistente al usar la sugerencia y la ayuda del encabezado "Tratamiento" del listado de preaprobados MUST describir el comportamiento real: la aprobación técnica se hereda al declarar, el residuo queda Clasificado y falta la aprobación final. Ninguno de los dos debe decir que el Gestor tiene que confirmar la solicitud.
- **FR-018**: La sugerencia pasiva MUST NOT mostrarse para un residuo armado desde un preaprobado.

**Trazabilidad y seguridad**

- **FR-019**: La creación del residuo desde un preaprobado y la solicitud automática MUST quedar registradas en la auditoría con el preaprobado de origen y el usuario que declaró.
- **FR-020**: El cambio de visibilidad MUST pasar por una revisión de seguridad explícita antes de cerrarse, porque toca el aislamiento entre organizaciones (constitución, regla transversal 6 de CLAUDE.md).

### Key Entities

- **Residuo preaprobado**: residuo tipo publicado por un Gestor, con clasificación y al menos un tratamiento de sede aprobado técnicamente. Con esta funcionalidad puede llevar, de forma opcional, una ficha de seguridad.
- **Residuo del Generador**: residuo ordinario de la organización Generadora. Con esta funcionalidad puede tener un **preaprobado de origen**, que fija su clasificación mientras exista ese origen.
- **Relación comercial**: vínculo activo entre Generador y Gestor, entre Generador y Subgestor, o entre Subgestor y Gestor. Determina qué preaprobados ve un Generador.
- **Solicitud de evaluación de tratamiento**: evaluación de un tratamiento de sede para un residuo, con un eje técnico y uno comercial. Se crea automáticamente al declarar desde un preaprobado.

## Success Criteria *(mandatory)*

### Measurable Outcomes

- **SC-001**: En ningún caso un Generador ve o usa un preaprobado de un Gestor sin relación comercial activa con él. Lo verifican pruebas que cubren relación directa, vía Subgestor, relaciones inactivas, declaración a nombre de otro y acceso directo por identificador.
- **SC-002**: Declarar un residuo desde un preaprobado requiere completar solo sede, cantidad, fotografías y, si aplica, ficha de seguridad. El usuario no vuelve a escribir ninguna clasificación.
- **SC-003**: El 100 % de los residuos declarados desde un preaprobado todavía disponible quedan Clasificados, con la aprobación técnica heredada y sin pasos adicionales del usuario ni del Gestor. Ninguno queda Clasificado sin haber pasado las validaciones de la declaración.
- **SC-004**: El 0 % de los residuos declarados desde un preaprobado tienen una clasificación distinta de la del preaprobado en el momento de elegirlo.
- **SC-005**: El 100 % de los residuos declarados desde un preaprobado permiten saber de qué preaprobado salieron.
- **SC-006**: Un residuo declarado desde un preaprobado que trae ficha de seguridad no le pide ficha al Generador, y ninguna ficha se puede reemplazar en un residuo Aprobado o Suspendido, salvo por el personal de EcoLink.

## Assumptions

- La regla de visibilidad usa las tres relaciones comerciales ya existentes (Generador–Gestor, Generador–Subgestor y Subgestor–Gestor) con su marca de activa. No se crean nuevos tipos de relación.
- El personal de EcoLink, al declarar a nombre de un Generador, ve solo lo que vería ese Generador (FR-002). No tiene una vista ampliada de todos los preaprobados en este flujo.
- La pantalla y el listado propios de preaprobados del Gestor, y su visibilidad para el personal de EcoLink, no cambian, salvo que el formulario y el detalle del preaprobado incorporan la ficha de seguridad (Historia 3).
- "Fija" significa que no se pueden agregar ni quitar corrientes, códigos UN ni características de peligrosidad. El nivel de peligrosidad que se deriva de ellas sigue calculándose como hoy.
- Las fotografías no se heredan del preaprobado. La ficha de seguridad sí se hereda (decisión del usuario, 2026-11-04), y el Generador puede ajustarla hasta la aprobación final.
- La ventana de ajuste de la ficha es la única edición posterior a la declaración que agrega esta funcionalidad. El resto de la edición de un residuo declarado sigue las reglas vigentes.
- La solicitud automática copia del preaprobado lo mismo que hoy copia "usar" la sugerencia pasiva, incluida la aprobación técnica heredada. Como los preaprobados ya no llevan términos comerciales (decisión del 2026-11-03), lo comercial queda en borrador.
- Que el Gestor haya aprobado técnicamente el preaprobado con su ficha de seguridad no impide que el Generador la reemplace mientras el residuo esté Clasificado. Lo decidió el usuario a sabiendas el 2026-11-04: la aprobación final es el control humano que queda.
- Si el preaprobado tiene más de un tratamiento técnicamente aprobado y activo, el catálogo lo muestra una vez por tratamiento, y la solicitud automática usa el tratamiento elegido.
- La carga masiva de residuos (spec 003) no incorpora preaprobados en esta funcionalidad.
- La app móvil queda fuera de alcance. Aplica solo al asistente web.
