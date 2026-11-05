# Feature Specification: Residuos por sede mediante exclusiones

**Feature Branch**: `005-residuos-por-sede`

**Created**: 2026-11-05

**Status**: Draft

**Input**: User description: "Residuos por sede mediante exclusiones (spec 005). Decisiones del usuario (2026-11-05): (1) Un residuo pertenece a la organización y aplica por defecto a TODAS sus sedes; la aprobación de tratamiento ya es por organización y se mantiene así. (2) La relación sede↔residuo se modela como EXCLUSIONES. (3) Toda sede nueva hereda automáticamente todos los residuos de la organización, incluso los cargados por Excel para una sola sede. (4) La gestión vive en el detalle de la sede, pestaña 'Residuos'. (5) Solo el administrador de la organización modifica las exclusiones; el personal de EcoLink también. (6) Las exclusiones restringen las solicitudes de servicio. (7) Se quita 'Sede Generadora' del wizard de declaración. (8) Carga masiva por Excel: sede opcional; sin sede = todas las sedes; con sede = solo esa sede."

## Contexto

Verificación hecha el 2026-11-05, antes de esta spec:

- **El residuo ya es de la organización, no de una sede.** En el modelo de datos, la sede del residuo es opcional y la organización es obligatoria. Las especificaciones del módulo de residuos (CU-010 a CU-013) no mencionan sede.
- **La aprobación de tratamiento ya es para toda la organización.** Une el residuo con un tratamiento de una sede del Gestor; no guarda ninguna sede del Generador.
- **Las solicitudes de servicio no miran la sede del residuo.** Al armar una solicitud se ofrecen todos los residuos aprobados de la organización, sin importar la Sede Solicitante. La sede sí es obligatoria en la solicitud (**RN-056**: "Toda solicitud deberá pertenecer a una sucursal").
- **"Sede Generadora" es obligatoria solo en la pantalla.** El asistente de declaración la marca con `*` y bloquea el envío sin ella; el backend no la exige al declarar. Viene del primer asistente, sin una regla de negocio que la respalde.
- **La carga masiva por Excel (spec 003) sí la exige por fila**, porque copió los obligatorios del asistente (FR-003 y FR-011 de esa spec).

Lo que falta es poder decir que un residuo **no** se genera en alguna sede. Hoy un residuo tiene una sede o ninguna, nunca una lista.

## User Scenarios & Testing *(mandatory)*

### User Story 1 - Excluir un residuo de una sede desde el detalle de la sede (Priority: P1)

El administrador de una organización abre el detalle de una de sus sedes y entra a la pestaña **Residuos**. Ve todos los residuos de la organización, cada uno marcado como "Aplica" o "Excluido" en esa sede. Puede excluir un residuo que no se genera ahí y volver a incluirlo después. El personal de EcoLink puede hacer lo mismo en la sede de cualquier organización.

**Why this priority**: Es la pieza nueva que hace útil el resto. Sin forma de excluir, "toda la organización" sería la única opción.

**Independent Test**: Con una organización de dos sedes y tres residuos, excluir uno de la sede A y comprobar que en la pestaña de A aparece como Excluido y en la de B como Aplica. Luego volver a incluirlo y comprobar que en A vuelve a Aplica.

**Acceptance Scenarios**:

1. **Given** un administrador de la organización en el detalle de su sede A, **When** abre la pestaña Residuos, **Then** ve todos los residuos de la organización con su estado en esa sede (Aplica/Excluido).
2. **Given** un residuo que aplica en la sede A, **When** el administrador lo excluye, **Then** queda Excluido en A y sigue aplicando en las demás sedes.
3. **Given** un residuo excluido de la sede A, **When** el administrador lo vuelve a incluir, **Then** queda Aplica en A.
4. **Given** un usuario de la organización sin rol de administrador, **When** abre la pestaña Residuos, **Then** ve el estado de cada residuo pero no puede excluir ni incluir.
5. **Given** un usuario del personal de EcoLink, **When** abre la sede de cualquier organización, **Then** puede excluir e incluir residuos igual que su administrador.
6. **Given** un administrador de otra organización, **When** intenta excluir un residuo en una sede ajena, **Then** el sistema lo rechaza.

---

### User Story 2 - La solicitud de servicio solo ofrece los residuos de la sede (Priority: P1)

Al crear o editar una solicitud de servicio, una vez elegida la Sede Solicitante, solo se pueden agregar residuos aprobados que **no** estén excluidos de esa sede. Si alguien intenta guardar un ítem con un residuo excluido de la sede de la solicitud (por ejemplo, desde otra pantalla o con datos viejos), el sistema lo rechaza indicando el residuo.

**Why this priority**: Es lo que le da efecto a la exclusión. Una exclusión que no restringe las solicitudes sería solo informativa, y el usuario la quiere restrictiva.

**Independent Test**: Con un residuo aprobado excluido de la sede A, crear una solicitud con Sede Solicitante A y comprobar que el residuo no se ofrece. Con Sede Solicitante B, comprobar que sí.

**Acceptance Scenarios**:

1. **Given** un residuo aprobado excluido de la sede A, **When** se arma una solicitud con Sede Solicitante A, **Then** el residuo no aparece entre los que se pueden agregar.
2. **Given** el mismo residuo, **When** la Sede Solicitante es B, **Then** el residuo sí aparece.
3. **Given** un intento de guardar una solicitud de la sede A con un ítem de un residuo excluido de A, **When** se envía, **Then** el sistema lo rechaza indicando qué residuo está excluido de la sede.
4. **Given** una solicitud en borrador con un ítem de un residuo que aplica en la sede A, **When** el usuario cambia la Sede Solicitante a C, donde ese residuo está excluido, **Then** el sistema avisa qué ítems no aplican en la nueva sede y no permite enviar la solicitud mientras sigan ahí.

---

### User Story 3 - Declarar un residuo sin elegir sede (Priority: P2)

El asistente de declaración ya no pregunta "Sede Generadora". El residuo se declara para toda la organización y queda aplicando en todas sus sedes. La lista de verificación y el resumen del asistente dejan de mencionar la sede.

**Why this priority**: Es el problema que originó esta spec. Va después de P1 porque, sin exclusiones, quitar el campo dejaría al usuario sin forma de expresar "no aplica en esta sede".

**Independent Test**: Declarar un residuo completo sin ningún campo de sede y comprobar que se declara y que aparece como Aplica en todas las sedes de la organización.

**Acceptance Scenarios**:

1. **Given** el asistente de declaración, **When** el usuario recorre los tres pasos, **Then** no hay campo de sede ni ítem de sede en las listas de verificación ni en el resumen.
2. **Given** un residuo declarado desde el asistente, **When** se abre la pestaña Residuos de cualquier sede de la organización, **Then** aparece como Aplica.
3. **Given** un residuo declarado a partir de un preaprobado (spec 004), **When** se declara, **Then** también queda aplicando en todas las sedes.

---

### User Story 4 - Carga masiva con sede opcional (Priority: P2)

En la plantilla Excel de carga masiva de residuos, la columna de sede deja de ser obligatoria. Una fila sin sede crea un residuo que aplica en todas las sedes de la organización. Una fila con sede crea un residuo que aplica solo en esa sede: queda excluido de las demás sedes activas que la organización tenga en ese momento.

**Why this priority**: Mantiene la carga masiva coherente con la declaración y conserva un uso real: cargar de una vez los residuos propios de una sede.

**Independent Test**: Con una organización de tres sedes, subir un archivo con una fila sin sede y otra con la sede A. Comprobar que el primer residuo aplica en las tres y el segundo solo en A.

**Acceptance Scenarios**:

1. **Given** la plantilla descargada, **When** se abre el encabezado de sede, **Then** no lleva `*` rojo y su nota explica que vacío significa todas las sedes y que indicar una deja el residuo solo para esa sede.
2. **Given** una fila válida sin sede, **When** se sube el archivo, **Then** se crea un residuo que aplica en todas las sedes de la organización.
3. **Given** una fila válida con la sede A, en una organización con sedes activas A, B y C, **When** se sube el archivo, **Then** se crea un residuo que aplica en A y queda excluido de B y C.
4. **Given** una fila con una sede que no existe o no está activa en la organización, **When** se sube el archivo, **Then** la fila se rechaza indicando el valor no reconocido (sin cambio respecto a la spec 003).

---

### User Story 5 - Una sede nueva recibe todos los residuos (Priority: P3)

Cuando la organización crea una sede nueva, todos sus residuos aplican ahí automáticamente, incluidos los que se cargaron por Excel para una sola sede. Si alguno no se genera en la nueva sede, el administrador lo excluye a mano.

**Why this priority**: Es consecuencia directa del modelo de exclusiones y no exige pantalla nueva, pero hay que verificarlo de forma explícita.

**Independent Test**: Crear una sede nueva en una organización con residuos (algunos limitados a una sola sede) y comprobar que en la pestaña Residuos de la nueva sede todos aparecen como Aplica.

**Acceptance Scenarios**:

1. **Given** una organización con residuos, algunos excluidos de varias sedes, **When** se crea una sede nueva, **Then** todos los residuos aplican en la nueva sede.
2. **Given** la sede nueva, **When** se arma una solicitud con ella como Sede Solicitante, **Then** se ofrecen todos los residuos aprobados de la organización.

---

### User Story 6 - Gestionar las sucursales desde el detalle del residuo (Priority: P2)

Agregada el 2026-11-05, a pedido del usuario. En el detalle de un residuo de Generador hay una pestaña **Sucursales** con todas las sedes de la organización y el estado del residuo en cada una (Aplica/Excluido). Es la vista inversa de la pestaña Residuos de la sede. Quien puede administrar sedes excluye o vuelve a incluir el residuo en cada sucursal. Junto al título de la pestaña, un ícono "?" explica cómo funciona: al declararse, el residuo queda habilitado en todas las sedes, y se pueden excluir las sedes donde no se genera.

**Why this priority**: Quien está revisando un residuo necesita ver y ajustar dónde aplica sin recorrer sede por sede.

**Independent Test**: En el detalle de un residuo de una organización con 3 sedes, excluirlo de una y comprobar que la pestaña Residuos de esa sede lo muestra Excluido.

**Acceptance Scenarios**:

1. **Given** un residuo de Generador, **When** se abre la pestaña Sucursales, **Then** se listan todas las sedes de su organización con Aplica/Excluido.
2. **Given** un usuario con `branches.update`, **When** excluye el residuo de una sede desde esta pestaña, **Then** queda Excluido en esa sede (mismo efecto y auditoría que desde la sede).
3. **Given** un usuario sin `branches.update`, **When** abre la pestaña, **Then** ve los estados sin botones.
4. **Given** un usuario sin `branches.read`, **When** abre el detalle del residuo, **Then** no ve la pestaña.
5. **Given** un residuo preaprobado del catálogo del Gestor o una plantilla, **When** se abre su detalle, **Then** no hay pestaña Sucursales.
6. **Given** la pestaña, **When** el usuario pasa el cursor o hace foco en el ícono "?", **Then** ve la explicación del funcionamiento.

---

### Edge Cases

- **Residuo excluido de todas las sedes**: se permite. La pestaña Residuos de cada sede lo muestra como Excluido, y el residuo no se puede pedir en ninguna solicitud hasta que se vuelva a incluir en alguna sede.
- **Solicitudes ya enviadas o en curso**: excluir un residuo no modifica solicitudes que ya salieron de borrador. La restricción aplica al crear y editar solicitudes en borrador.
- **Sede inactivada y reactivada**: conserva sus exclusiones. Mientras está inactiva no se puede elegir como Sede Solicitante, así que sus exclusiones no tienen efecto.
- **Residuo inactivo o en borrador**: aparece en la pestaña Residuos con su estado, y se puede excluir o incluir igual. En solicitudes solo se ofrecen residuos aprobados, como hoy.
- **Carga masiva en una organización con una sola sede**: indicar esa sede o dejarla vacía produce el mismo resultado.
- **Residuos preaprobados del Gestor** (catálogo publicado por el Gestor, no residuos del Generador): fuera de alcance; no aparecen en la pestaña Residuos ni se excluyen por sede.
- **Residuos existentes con una sede guardada**: hoy hay residuos con "Sede Generadora" guardada (32 de 84 en la base local). Pasan a aplicar en toda la organización y el dato viejo se ignora (usuario, 2026-11-05). Si alguno no aplica en alguna sede, el administrador lo excluye a mano.

## Requirements *(mandatory)*

### Functional Requirements

**Modelo de aplicación**

- **FR-001**: Un residuo de una organización MUST aplicar en todas las sedes de esa organización, salvo en las sedes donde esté excluido de forma explícita.
- **FR-002**: El sistema MUST guardar, por cada par sede–residuo excluido, quién lo excluyó y cuándo.
- **FR-003**: Una sede nueva MUST quedar sin exclusiones, de modo que todos los residuos de la organización apliquen en ella desde su creación.
- **FR-004**: Una exclusión MUST relacionar solo una sede y un residuo de la misma organización.
- **FR-005**: La aprobación de tratamiento de un residuo MUST seguir siendo para toda la organización; las exclusiones no la modifican.

**Gestión desde el detalle de la sede**

- **FR-006**: El detalle de la sede MUST tener una pestaña **Residuos** que liste todos los residuos de la organización, cada uno con su estado en esa sede (Aplica/Excluido), con búsqueda por nombre o código.
- **FR-007**: Los usuarios que administran la organización y el personal de EcoLink MUST poder excluir un residuo de la sede y volver a incluirlo.
- **FR-008**: Los demás usuarios con acceso al detalle de la sede y permiso para consultar residuos (`wastes.read`, decisión del usuario 2026-11-05) MUST ver la pestaña sin poder modificarla; sin ese permiso, la pestaña no aparece.
- **FR-009**: El sistema MUST rechazar cualquier intento de excluir o incluir un residuo en una sede de otra organización, salvo para el personal de EcoLink.
- **FR-010**: Cada exclusión e inclusión MUST quedar registrada en la auditoría de la sede.

**Solicitudes de servicio**

- **FR-011**: Al armar una solicitud de servicio, la lista de residuos que se pueden agregar MUST contener solo residuos aprobados no excluidos de la Sede Solicitante.
- **FR-012**: Al guardar o enviar una solicitud, el sistema MUST rechazar cualquier ítem cuyo residuo esté excluido de la Sede Solicitante, indicando qué residuo es.
- **FR-013**: Si en una solicitud en borrador se cambia la Sede Solicitante, el sistema MUST señalar los ítems cuyo residuo está excluido de la nueva sede y MUST impedir el envío mientras sigan en la solicitud.
- **FR-014**: Las solicitudes que ya no están en borrador MUST conservarse tal como están aunque cambien las exclusiones.

**Asistente de declaración**

- **FR-015**: El asistente de declaración MUST dejar de mostrar y pedir la Sede Generadora, en todos sus pasos, listas de verificación y resumen.
- **FR-016**: Un residuo declarado desde el asistente, incluido el que parte de un preaprobado, MUST aplicar en todas las sedes de la organización.

**Carga masiva por Excel** (modifica FR-003 y FR-011 de la spec 003)

- **FR-017**: La columna de sede de la plantilla MUST ser opcional: sin `*` rojo, con una nota que explique el efecto de dejarla vacía o diligenciarla.
- **FR-018**: Una fila sin sede MUST crear un residuo que aplica en todas las sedes de la organización.
- **FR-019**: Una fila con sede MUST crear un residuo que aplica solo en esa sede, excluyéndolo de las demás sedes activas de la organización en el momento de la carga.
- **FR-020**: Una sede indicada que no exista o no esté activa en la organización MUST seguir rechazando la fila, como en la spec 003.

**Residuos existentes**

- **FR-021**: Los residuos que ya existen sin sede guardada MUST aplicar en todas las sedes de su organización.
- **FR-022**: Los residuos que ya existen con una sede guardada MUST aplicar en todas las sedes de su organización; la sede guardada se ignora y no genera exclusiones (usuario, 2026-11-05).

**Detalle del residuo** (US6, 2026-11-05)

- **FR-023**: El detalle de un residuo de Generador MUST tener una pestaña **Sucursales** con todas las sedes de su organización y el estado del residuo en cada una, visible para usuarios de la organización del residuo con `branches.read` y para el personal de EcoLink; nunca para la contraparte comercial (Gestor/Subgestor) que puede ver el residuo (decisión 2026-11-05).
- **FR-024**: Desde esa pestaña, quien tiene `branches.update` sobre las sedes de la organización (y el personal de EcoLink) MUST poder excluir e incluir el residuo, con la misma validación y auditoría que FR-007 a FR-010.
- **FR-025**: La pestaña MUST mostrar un ícono de ayuda "?" que explique que el residuo queda habilitado en todas las sedes al declararse y que se pueden excluir las sedes donde no se genera.

### Key Entities *(include if feature involves data)*

- **Exclusión de residuo en sede**: indica que un residuo de la organización no se genera en una de sus sedes. Relaciona una sede y un residuo de la misma organización, con quién la registró y cuándo. Su ausencia significa que el residuo aplica en esa sede.
- **Residuo** (existente): pertenece a una organización. Deja de usarse su "Sede Generadora" como dato de captura.
- **Sede** (existente): gana la pestaña Residuos en su detalle.
- **Solicitud de servicio** (existente): su Sede Solicitante determina qué residuos se pueden agregar.

## Success Criteria *(mandatory)*

### Measurable Outcomes

- **SC-001**: Un residuo se declara de principio a fin sin elegir ninguna sede, y aplica en el 100 % de las sedes de su organización.
- **SC-002**: Un administrador excluye un residuo de una sede en menos de 30 segundos desde el detalle de la sede.
- **SC-003**: En el 100 % de los casos de prueba, un residuo excluido de una sede no puede quedar en una solicitud enviada desde esa sede.
- **SC-004**: Una sede nueva muestra el 100 % de los residuos de la organización como Aplica, sin pasos adicionales.
- **SC-005**: En una carga masiva, cada fila con sede produce un residuo que aplica solo en esa sede, y cada fila sin sede uno que aplica en todas.

## Assumptions

- "Administrador de la organización" = los usuarios con permiso para modificar las sedes de su organización (el mismo que hoy permite editar una sede). El plan confirmará si basta ese permiso o hace falta uno propio, revisando primero el Catálogo de Permisos para no repetir el gap de nomenclatura conocido.
- La pestaña Residuos muestra los residuos del Generador (no los preaprobados publicados por un Gestor), en cualquier estado.
- El campo "Sede Generadora" del residuo deja de capturarse y de usarse; el plan decide si el dato se elimina del modelo o solo queda sin uso.
- La carga masiva excluye solo las sedes **activas** en el momento de la carga; una sede inactiva no recibe exclusión y, por FR-003, si se reactiva, el residuo aplica en ella.
- El catálogo de residuos no cambia en esta spec. El detalle del residuo gana la pestaña Sucursales (US6, agregada el 2026-11-05).
- La app móvil no está en alcance.

## Clarifications

### Session 2026-11-05

- Q: ¿Qué pasa con los residuos existentes que ya tienen "Sede Generadora" guardada? → A: Opción B: pasan a aplicar en toda la organización y el dato viejo se ignora; no se generan exclusiones.
