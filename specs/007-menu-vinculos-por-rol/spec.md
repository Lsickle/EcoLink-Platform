# Feature Specification: Menú de vínculos comerciales por rol organizacional

**Feature Branch**: `007-menu-vinculos-por-rol`

**Created**: 2026-11-06

**Status**: Draft

**Input**: User description: "Menú de vínculos comerciales por perspectiva del rol organizacional. El sidebar se arma con los roles organizacionales activos de la organización (no solo el principal) y por tipo de contraparte: Gestores, Generadores, Subgestores, cada lista con columna 'Tipo de vínculo'. El Generador nunca ve con quién trabaja su Subgestor. El personal de EcoLink conserva las tres listas: 'Generadores por Gestor', 'Generadores por Subgestor', 'Gestores/Subgestores Vinculados'."

## Contexto

Verificación hecha el 2026-11-06, antes de esta spec:

- **Hay tres tipos de vínculo comercial**, cada uno con su propia lista en el menú "Organización":
  - Generador ↔ Gestor ("Generadores por Gestor");
  - Generador ↔ Subgestor ("Generadores por Subgestor");
  - Subgestor ↔ Gestor ("Gestores Externos Vinculados").
- **Cada lista ya se limita a los vínculos de la propia organización** para quien no es de EcoLink: muestra solo los vínculos donde su organización es una de las dos partes.
- **Pero mezcla las dos direcciones.** Un Gestor que también es Generador ve en "Generadores por Gestor", revueltos, a sus Generadores clientes y a los Gestores que lo atienden a él.
- **La visibilidad del menú hoy depende solo de permisos**, y los permisos van por rol de usuario (Administrador, Operaciones…), no por tipo de organización. El Administrador de un Generador tiene el permiso de consultar vínculos Subgestor↔Gestor y ve la entrada "Gestores Externos Vinculados" (vacía, porque no es parte de ningún vínculo de ese tipo).
- **Quien registra el vínculo es siempre el proveedor**:
  - el Gestor registra a su Generador cliente;
  - el Subgestor registra a su Generador cliente y al Gestor con el que trabaja.
  - Revocar también es solo del proveedor (o de EcoLink).
- **La organización ya informa todos sus roles activos y cuál es el principal** al usuario que inicia sesión. Una organización puede tener varios roles (p. ej. Gestor y Generador), pero solo uno principal.

## Decisiones del usuario (2026-11-06)

1. El menú se arma con **todos los roles organizacionales activos** de la organización, no solo con el principal. El principal solo ordena las entradas.
2. Cada entrada del menú es el **tipo de organización del otro lado** (Gestores, Generadores, Subgestores) y su lista junta todos los vínculos que aplican.
3. Cada lista lleva una columna **"Tipo de vínculo"** que explica por qué aparece cada organización.
4. El Generador **no ve** la relación Subgestor↔Gestor (con quién trabaja su Subgestor; ver US8 de la spec 006).
5. El personal de EcoLink conserva las tres listas completas, con títulos "Generadores por Gestor", "Generadores por Subgestor" y "Gestores/Subgestores Vinculados".

## User Scenarios & Testing *(mandatory)*

### User Story 1 - Un Generador ve a sus Gestores y Subgestores (Priority: P1)

El usuario de una organización Generadora abre el menú y encuentra **Gestores** y **Subgestores**. En cada una ve solo las organizaciones con las que tiene vínculo comercial vigente o histórico. No ve ninguna entrada con los vínculos de su Subgestor con otros Gestores.

**Why this priority**: Es el caso más común (la mayoría de organizaciones son solo Generadoras) y el que hoy muestra una entrada que no le corresponde.

**Independent Test**: Con un Generador vinculado a un Gestor y a un Subgestor (que a su vez trabaja con otro Gestor), iniciar sesión como su administrador y comprobar que el menú muestra Gestores (con el Gestor) y Subgestores (con el Subgestor), y que el Gestor del Subgestor no aparece en ninguna parte.

**Acceptance Scenarios**:

1. **Given** una organización con solo el rol Generador, **When** su usuario abre el menú Organización, **Then** ve las entradas "Gestores" y "Subgestores" y no ve "Generadores" ni ninguna entrada de vínculos Subgestor↔Gestor.
2. **Given** ese Generador vinculado al Gestor G1, **When** abre "Gestores", **Then** ve a G1 con el tipo de vínculo que indica que él es Generador cliente de G1.
3. **Given** ese Generador vinculado al Subgestor S1, y S1 vinculado al Gestor G2, **When** abre "Gestores" o "Subgestores", **Then** ve a S1 en Subgestores y nunca ve a G2.
4. **Given** el usuario del Generador, **When** entra directamente a la dirección de una lista que no le corresponde (p. ej. la de vínculos Subgestor↔Gestor), **Then** no ve vínculos de otras organizaciones.
5. **Given** el usuario del Generador en "Gestores" o "Subgestores", **Then** no ve botón para registrar ni revocar vínculos (esos los hace el proveedor).

---

### User Story 2 - Un Gestor ve a sus Generadores y Subgestores (Priority: P1)

El usuario de una organización Gestora encuentra **Generadores** (sus Generadores clientes) y **Subgestores** (los Subgestores que trabajan con él). Desde "Generadores" puede registrar un Generador cliente y revocar el vínculo, igual que hoy.

**Why this priority**: Es la otra perspectiva principal y hoy usa títulos pensados desde la plataforma ("Generadores por Gestor", "Gestores Externos Vinculados").

**Independent Test**: Con un Gestor que tiene dos Generadores clientes y un Subgestor vinculado, comprobar que "Generadores" muestra los dos clientes, "Subgestores" muestra al Subgestor, y que registrar un Generador nuevo desde "Generadores" lo agrega a la lista.

**Acceptance Scenarios**:

1. **Given** una organización con solo el rol Gestor, **When** su usuario abre el menú, **Then** ve "Generadores" y "Subgestores" y no ve "Gestores".
2. **Given** el Gestor en "Generadores", **Then** ve solo los Generadores que son sus clientes, con su tipo de vínculo.
3. **Given** el Gestor en "Subgestores", **Then** ve solo los Subgestores vinculados con él, con su tipo de vínculo.
4. **Given** el usuario del Gestor con permiso de registrar Generadores, **When** registra un Generador cliente desde "Generadores", **Then** el vínculo se crea con su organización como Gestor y aparece en la lista.
5. **Given** el usuario del Gestor con permiso de revocar, **When** revoca un vínculo con un Generador cliente, **Then** queda inactivo, igual que hoy.
6. **Given** el Gestor en "Subgestores", **Then** no ve botón para registrar ni revocar (esos vínculos los registra el Subgestor).

---

### User Story 3 - Un Subgestor ve a sus Generadores y Gestores (Priority: P1)

El usuario de una organización Subgestora encuentra **Generadores** (sus Generadores clientes) y **Gestores** (los Gestores con los que trabaja, incluidos los externos que él registró). Desde ambas puede registrar y revocar vínculos, igual que hoy. El reenvío de solicitudes de evaluación (spec 006) sigue ofreciendo los mismos Gestores.

**Why this priority**: Completa las tres perspectivas; el Subgestor es el puente entre las otras dos y el más afectado por el reenvío de la spec 006.

**Independent Test**: Con un Subgestor que tiene un Generador cliente, un Gestor que opera en la plataforma y un Gestor externo, comprobar las dos listas, registrar un Gestor nuevo desde "Gestores" y reenviar una solicitud de evaluación a un Gestor de la lista.

**Acceptance Scenarios**:

1. **Given** una organización con solo el rol Subgestor, **When** su usuario abre el menú, **Then** ve "Generadores" y "Gestores" y no ve "Subgestores".
2. **Given** el Subgestor en "Gestores", **Then** ve los Gestores vinculados, distinguiendo los externos (no operan en la plataforma) como hoy.
3. **Given** el usuario del Subgestor con permiso, **When** registra un Gestor desde "Gestores" o un Generador cliente desde "Generadores", **Then** el vínculo se crea con su organización como Subgestor.
4. **Given** una solicitud de evaluación recibida por el Subgestor, **When** la reenvía, **Then** la lista de Gestores disponibles es la misma que antes de este cambio.

---

### User Story 4 - Organización con varios roles (Priority: P2)

Una organización que es Gestor y también Generador ve las entradas de ambos roles sin duplicados: **Generadores** (sus clientes), **Subgestores** (los que le traen trabajo como Gestor y los que la atienden como Generador) y **Gestores** (los que la atienden a ella como Generador, para declarar residuos y pedir servicios). La columna "Tipo de vínculo" aclara cada fila.

**Why this priority**: Es el caso que motivó la decisión de usar todos los roles. Es menos frecuente que los de un solo rol.

**Independent Test**: Con una organización Gestor+Generador que tiene un Generador cliente, un Gestor que la atiende y un Subgestor en cada dirección, comprobar que aparecen las tres entradas, cada organización en la lista correcta, y que el tipo de vínculo distingue las dos filas de Subgestores.

**Acceptance Scenarios**:

1. **Given** una organización con roles Gestor (principal) y Generador, **When** su usuario abre el menú, **Then** ve "Generadores", "Subgestores" y "Gestores", en ese orden, cada una una sola vez.
2. **Given** esa organización atendida por el Gestor G1, **When** abre "Gestores", **Then** ve a G1 con el tipo de vínculo "Usted es su Generador cliente" (o equivalente).
3. **Given** esa organización con un Subgestor S1 que le trae trabajo y un Subgestor S2 que la atiende como Generador, **When** abre "Subgestores", **Then** ve a S1 y S2 cada uno con su propio tipo de vínculo.
4. **Given** la misma organización vinculada con otra en dos direcciones (p. ej. es Generador cliente de G1 y G1 es Generador cliente suyo), **When** abre las listas, **Then** cada vínculo aparece como una fila distinta, en la lista que corresponde a cada dirección.
5. **Given** una organización con roles Gestor y Subgestor, **When** registra un Generador cliente desde "Generadores", **Then** el sistema le pide indicar si lo registra como Gestor o como Subgestor.
6. **Given** una organización cuyo rol principal es Generador y que además es Gestor, **When** abre el menú, **Then** ve las mismas tres entradas, con "Gestores" primero.

---

### User Story 5 - Personal de EcoLink (Priority: P3)

El personal de EcoLink conserva las tres listas completas, con los títulos "Generadores por Gestor", "Generadores por Subgestor" y "Gestores/Subgestores Vinculados".

**Why this priority**: Solo cambia un título; el resto ya funciona.

**Independent Test**: Iniciar sesión como personal de EcoLink y comprobar los tres títulos y que cada lista muestra vínculos de todas las organizaciones.

**Acceptance Scenarios**:

1. **Given** un usuario de EcoLink, **When** abre el menú, **Then** ve "Generadores por Gestor", "Generadores por Subgestor" y "Gestores/Subgestores Vinculados", y no ve las entradas por perspectiva.
2. **Given** ese usuario en cualquiera de las tres listas, **Then** ve los vínculos de todas las organizaciones y puede registrar y revocar como hoy.

---

### Edge Cases

- **Organización sin roles organizacionales activos** (o con solo rol Transportador): no ve ninguna de las entradas de vínculos.
- **Rol organizacional inactivo**: no cuenta. Si la organización deja de ser Gestor, deja de ver las entradas que solo le daba ese rol.
- **Usuario sin el permiso de lectura** del tipo de vínculo: aunque su organización tenga el rol, esa parte de la lista no se le muestra. Si no tiene permiso para ninguna de las fuentes de una entrada, la entrada no aparece.
- **Lista que junta dos fuentes y el usuario solo tiene permiso para una**: ve solo las filas de la fuente permitida.
- **Vínculos inactivos (revocados)**: se muestran como hoy, con su estado, y se pueden filtrar a "solo activos" donde hoy se puede.
- **Acceso directo por URL** a una lista que el menú no le muestra: no expone vínculos ajenos. Para una organización no-EcoLink, cualquier lista devuelve como máximo los vínculos donde su organización es parte, filtrados a las direcciones que le corresponden.
- **Detalle de organización** y **reenvío de solicitudes de evaluación**, que hoy consultan estas mismas listas, no cambian de comportamiento.
- **Carga Masiva de Generadores**: solo aparece si la organización es Gestor o Subgestor (y el usuario tiene el permiso de registrar), porque registra Generadores clientes.

## Requirements *(mandatory)*

### Functional Requirements

**Visibilidad del menú (organizaciones no-EcoLink)**

- **FR-001**: El menú de vínculos se arma con los roles organizacionales **activos** de la organización del usuario, no solo con el principal.
- **FR-002**: La entrada **Gestores** aparece si la organización es Generador o Subgestor.
- **FR-003**: La entrada **Generadores** aparece si la organización es Gestor o Subgestor.
- **FR-004**: La entrada **Subgestores** aparece si la organización es Generador o Gestor.
- **FR-005**: Además del rol, cada entrada exige que el usuario tenga permiso de lectura de al menos uno de los tipos de vínculo que la alimentan.
- **FR-006**: Las entradas se ordenan según el rol principal:
  - Generador: Gestores, Subgestores, Generadores.
  - Gestor: Generadores, Subgestores, Gestores.
  - Subgestor: Generadores, Gestores, Subgestores.
- **FR-007**: Las entradas actuales "Generadores por Gestor", "Generadores por Subgestor" y "Gestores Externos Vinculados" no aparecen para organizaciones no-EcoLink.
- **FR-008**: "Carga Masiva de Generadores" aparece solo si la organización es Gestor o Subgestor, además del permiso que ya exige.

**Contenido de cada lista**

- **FR-009**: **Gestores** muestra:
  - los vínculos Generador↔Gestor donde la organización es el Generador;
  - los vínculos Subgestor↔Gestor donde la organización es el Subgestor.
- **FR-010**: **Generadores** muestra:
  - los vínculos Generador↔Gestor donde la organización es el Gestor;
  - los vínculos Generador↔Subgestor donde la organización es el Subgestor.
- **FR-011**: **Subgestores** muestra:
  - los vínculos Generador↔Subgestor donde la organización es el Generador;
  - los vínculos Subgestor↔Gestor donde la organización es el Gestor.
- **FR-012**: Cada fuente solo se incluye si la organización tiene el rol que la habilita. Por ejemplo, los vínculos Subgestor↔Gestor donde la organización es el Subgestor solo se incluyen si es Subgestor.
- **FR-013**: Cada fila muestra la organización contraparte, el **Tipo de vínculo**, la fecha de registro y el estado. Textos del tipo de vínculo:
  - en Gestores: "Usted es su Generador cliente" / "Usted es su Subgestor";
  - en Generadores: "Su Generador cliente (como Gestor)" / "Su Generador cliente (como Subgestor)";
  - en Subgestores: "Usted es su Generador cliente" / "Trabaja con usted (usted es su Gestor)".
  - El texto exacto puede ajustarse en la implementación siempre que distinga las dos fuentes.
- **FR-014**: En "Gestores", los Gestores externos (que no operan en la plataforma) se distinguen como hoy.
- **FR-015**: Una organización no-EcoLink nunca recibe, por ninguna de estas listas, vínculos en los que no es parte. Un Generador nunca recibe vínculos Subgestor↔Gestor.

**Acciones**

- **FR-016**: Registrar y revocar siguen las reglas actuales: solo el proveedor del vínculo o EcoLink, con los permisos actuales.
  - En **Generadores**: registrar Generador cliente (como Gestor o como Subgestor).
  - En **Gestores**: registrar Gestor (solo como Subgestor).
  - En **Subgestores**: ninguna acción de registro.
- **FR-017**: El botón de revocar aparece solo en las filas donde la organización del usuario es el proveedor del vínculo y el usuario tiene el permiso de revocar ese tipo.
- **FR-018**: Si la organización puede registrar Generadores clientes con más de un rol (Gestor y Subgestor), el diálogo de registro le pide elegir con cuál.

**Personal de EcoLink**

- **FR-019**: El personal de EcoLink ve "Generadores por Gestor", "Generadores por Subgestor" y "Gestores/Subgestores Vinculados" (antes "Gestores Externos Vinculados"), con el contenido y las acciones actuales.

**Sin regresiones**

- **FR-020**: El detalle de organización y el reenvío de solicitudes de evaluación (spec 006) siguen obteniendo los mismos vínculos que antes.

### Key Entities

- **Vínculo comercial**: relación vigente o histórica entre dos organizaciones. Tiene tres tipos (Generador↔Gestor, Generador↔Subgestor, Subgestor↔Gestor), un proveedor (Gestor o Subgestor) y un cliente. No cambia en esta spec.
- **Rol organizacional**: tipo de una organización (Generador, Gestor, Subgestor, Transportador). Una organización puede tener varios activos y uno principal. Esta spec lo usa para decidir qué entradas del menú y qué fuentes de cada lista aplican.
- **Perspectiva**: la vista de una lista desde la organización del usuario. Une hasta dos fuentes de vínculos y etiqueta cada fila con su tipo de vínculo.

## Success Criteria *(mandatory)*

### Measurable Outcomes

- **SC-001**: Un Generador, un Gestor y un Subgestor de un solo rol ven exactamente dos entradas de vínculos cada uno, con los nombres de esta spec. Ninguno ve una entrada vacía por no participar de ese tipo de vínculo.
- **SC-002**: Una organización Gestor+Generador ve tres entradas, sin duplicados, y encuentra a los Gestores que la atienden en un clic desde el menú.
- **SC-003**: En ninguna respuesta que recibe un usuario de una organización Generadora aparece un vínculo Subgestor↔Gestor (verificable revisando todas las respuestas de las listas).
- **SC-004**: El 100 % de las acciones que existen hoy (registrar, revocar, carga masiva, reenvío de solicitudes) sigue funcionando para los mismos usuarios.
- **SC-005**: El personal de EcoLink ve las tres listas completas y el título nuevo "Gestores/Subgestores Vinculados".

## Assumptions

- El rol Transportador no participa de estos vínculos y no da entradas de menú.
- Las listas por perspectiva conservan la paginación y el filtro "solo activos" que ya tienen las listas actuales.
- El registro de vínculos no cambia de reglas: el proveedor registra, el cliente solo consulta. Por eso un Generador no ve botón de registrar en "Gestores" ni en "Subgestores".
- No cambian los permisos ni el sembrado de roles. La visibilidad nueva combina el rol organizacional con los permisos existentes.
- Las direcciones actuales de las tres listas de EcoLink se mantienen. Las entradas por perspectiva pueden tener direcciones propias.
- La US8 de la spec 006 (ocultar al Generador con quién trabaja su Subgestor en el catálogo de preaprobados y en la herencia de aprobaciones) sigue siendo trabajo aparte. Esta spec solo cubre las listas de vínculos.
