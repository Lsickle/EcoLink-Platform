# Feature Specification: Diseño de áreas de almacenamiento por sede

**Feature Branch**: `main` (sin rama propia)

**Created**: 2026-11-28

**Status**: Draft

**Input**: User description: "Configuración de áreas de almacenamiento por sede de gestor o subgestor, desde un lienzo: pisos, áreas rectangulares divisibles con líneas arrastrables y cotas, formas no rectangulares, medidas en metros y capacidad máxima con alertas. Primera de dos specs; la segunda es el inventario (meter, sacar, trasladar y buscar residuos)."

## Contexto

Entre la recepción en planta (spec 015) y el tratamiento (spec 025), los residuos pueden quedar almacenados. Hoy la plataforma no sabe dónde: no hay áreas físicas ni capacidad.

Esta spec permite **diseñar** las áreas de almacenamiento de cada sede de un gestor o subgestor:
- pisos;
- áreas rectangulares que se dividen en espacios más pequeños con líneas arrastrables;
- áreas de forma libre (polígono) o elípticas;
- medidas en metros, capacidad máxima y umbrales de alerta por espacio.

El **inventario** (ingresar, sacar, trasladar y buscar residuos) es la spec 027; esta spec deja el diseño listo para ella.

Prototipo aprobado por el usuario: https://claude.ai/artifact/5QCEBMkiQyTvhV2zeLzNop

## Clarifications

### Session 2026-11-28

1. Q: ¿Qué forma tienen las áreas? → A: **Enfoque híbrido**: rectangular divisible con líneas verticales u horizontales; forma libre (polígono sobre cuadrícula de 1 m); elipse o círculo. Las formas libres y las elipses no se dividen en esta spec.
2. Q: ¿Cómo se dibuja? → A: **Lienzo en SVG sin librerías nuevas**, como el prototipo.
3. Q: ¿Qué precisión tienen las medidas? → A: **Múltiplos de 1 m** (largo, ancho, alto, posición de las líneas y de los vértices).
4. Q: ¿Qué se pide al crear un área? → A: Nombre, medidas, alto (o profundidad), **capacidad máxima** con su unidad y **umbrales de alerta**: amarilla desde 70 % y roja desde 90 % por defecto, editables.
5. Q: ¿Los umbrales son por área o por espacio? → A: **Por espacio**; al dividir, los dos espacios heredan los del espacio original.
6. Q: ¿Se mezclan kg y litros? → A: **No**: cada espacio mide su capacidad en una sola unidad, kg o litros.
7. Q: ¿Se puede rediseñar con residuos dentro? → A: **No**: un espacio con residuos no se divide, no se une con otro, no se achica, no se le cambia la unidad ni se elimina.
8. Q: ¿Quién diseña? → A: El **Administrador de la organización** dueña de la sede y el **staff de EcoLink**.
9. Q: ¿Dónde se diseña? → A: En una **página aparte** del detalle de la sede, a pantalla completa, con pisos a la izquierda, lienzo al centro y propiedades a la derecha.
10. Q: Decisiones de inventario (para la spec 027): exceder la capacidad **bloquea**; el almacenamiento **no es obligatorio** antes de tratar; se guardan **cantidades parciales**; operan **Operaciones y Administrador**; en un espacio en litros se registran los **litros al ingresar** (los kg se descuentan del residuo).

## User Scenarios & Testing *(mandatory)*

### User Story 1 - Crear pisos y áreas rectangulares divisibles (Priority: P1)

El Administrador del gestor abre la sede → "Áreas de almacenamiento". Crea "Piso 1", crea el área "Bodega RESPEL" de 20 × 12 m, alto 5 m, capacidad 20.000 kg, y la divide con una línea vertical que arrastra hasta los 8 m. Por fuera ve las cotas (8 | 12 y el total de 20 m).

**Why this priority**: es el caso más común y la base del inventario.

**Independent Test**: crear un piso y un área de 20 × 12 m, dividirla en dos y mover la línea: las cotas y las medidas de cada espacio cambian, y al recargar todo sigue igual.

**Acceptance Scenarios**:

1. **Given** una sede del gestor, **When** el administrador crea un piso, **Then** aparece en la lista de pisos con su nombre.
2. **Given** un piso, **When** crea un área rectangular, **Then** debe dar nombre, largo, ancho, alto, capacidad, unidad y umbrales, con medidas en metros enteros.
3. **Given** un espacio de al menos 2 m en una dirección, **When** elige "Dividir" y hace clic dentro, **Then** aparece una línea en ese punto, ajustada a 1 m, y el espacio queda en dos que heredan alto, unidad y umbrales, con la capacidad repartida.
4. **Given** una línea divisoria, **When** la arrastra, **Then** se mueve de metro en metro, sin dejar ningún espacio de menos de 1 m ni cruzar otras líneas, y las cotas se actualizan.
5. **Given** dos espacios separados por una línea, **When** quita la línea, **Then** se unen en uno.
6. **Given** un área con divisiones, **When** reduce el largo o el ancho por debajo de una línea interna, **Then** se rechaza indicando el mínimo.

---

### User Story 2 - Áreas de forma libre y elípticas (Priority: P1)

El administrador crea "Patio de contenedores" como forma libre y arrastra sus vértices sobre la cuadrícula; crea "Piscina de lodos" como elipse de 12 × 8 m, profundidad 2 m, capacidad 120.000 litros.

**Why this priority**: hay plantas con espacios que no son rectangulares.

**Independent Test**: crear una forma libre, agregar un vértice y moverlo: la superficie y la medida de cada lado se recalculan. Crear una elipse: muestra sus dos diámetros y la superficie.

**Acceptance Scenarios**:

1. **Given** una forma libre, **When** arrastra un vértice, **Then** se ajusta a 1 m y se recalculan la superficie y la longitud de cada lado.
2. **Given** una forma libre, **When** agrega un vértice en la mitad de un lado o quita uno, **Then** se actualiza; nunca quedan menos de 3 vértices ni lados que se crucen.
3. **Given** una elipse, **When** cambia sus diámetros, **Then** se actualizan las cotas, la superficie y el volumen.

---

### User Story 3 - Capacidad y alertas por espacio (Priority: P1)

Cada espacio tiene capacidad máxima en kg o en litros y umbrales de alerta amarilla y roja, que se ven en el diseño y luego usa el inventario.

**Why this priority**: sin capacidad el inventario no puede bloquear ni alertar.

**Independent Test**: editar la capacidad y los umbrales de un espacio y comprobar las validaciones.

**Acceptance Scenarios**:

1. **Given** un espacio, **When** edita su capacidad, unidad o umbrales, **Then** se guardan; la amarilla debe ser menor que la roja y la roja como máximo 100 %.
2. **Given** un espacio, **When** lo selecciona, **Then** ve largo × ancho, alto, superficie, volumen, capacidad y umbrales.

---

### User Story 4 - Bloqueo de rediseño y acceso (Priority: P2)

Un espacio con residuos almacenados (spec 027) no se puede cambiar de forma que los afecte. Solo el Administrador de la organización y el staff de EcoLink diseñan; el resto ve el diseño en solo lectura.

**Why this priority**: protege la consistencia con el inventario y la seguridad.

**Independent Test**: con un espacio que tiene residuos, intentar dividirlo, quitar su línea, eliminarlo o cambiarle la unidad → se rechaza. Un usuario de Operaciones abre la página y no puede editar.

**Acceptance Scenarios**:

1. **Given** un espacio con residuos, **When** intenta dividirlo, unirlo, achicarlo, cambiar su unidad, bajar su capacidad por debajo de lo almacenado o eliminarlo, **Then** se rechaza con el motivo.
2. **Given** un usuario de Operaciones o Técnico ambiental de la organización, **When** abre la página, **Then** ve el diseño en solo lectura.
3. **Given** un usuario de otra organización, **When** intenta ver las áreas, **Then** responde como inexistente.

---

### Edge Cases

- **Edición simultánea**: dos administradores editan la misma sede → gana el primer guardado; el segundo recibe aviso y recarga.
- **Sede sin pisos**: la página invita a crear el primero.
- **Piso con áreas**: no se elimina hasta quitar sus áreas.
- **Áreas superpuestas** en el mismo piso: se permiten (pueden ser niveles de estantería), pero se marcan visualmente.
- **Sede inactiva**: su diseño queda en solo lectura.
- **Pantallas pequeñas**: el diseño es para escritorio o portátil; en celular se ve en solo lectura.

## Requirements *(mandatory)*

### Functional Requirements

**Estructura**

- **FR-001**: Cada sede de una organización gestora o subgestora tiene **pisos** (nombre y orden) y cada piso tiene **áreas**.
- **FR-002**: Un área es **rectangular divisible**, **forma libre** (polígono de 3 o más vértices sin lados cruzados) o **elipse**, ubicada en el piso con coordenadas en metros enteros.
- **FR-003**: Un área rectangular se divide en **espacios** con líneas verticales u horizontales, cada una dentro del espacio que corta, en metros enteros, sin espacios de menos de 1 m. Las formas libres y las elipses son un solo espacio.
- **FR-004**: Cada espacio tiene nombre, alto (o profundidad), **capacidad máxima** mayor que 0, **unidad** (kg o litros, nunca ambas) y **umbrales** amarillo y rojo en porcentaje (amarillo < rojo ≤ 100; 70 y 90 por defecto).
- **FR-005**: Al dividir, los dos espacios heredan alto, unidad y umbrales; la capacidad se reparte en proporción a la superficie y es editable.

**Lienzo**

- **FR-006**: Página aparte a pantalla completa: pisos a la izquierda, lienzo al centro con cuadrícula de 1 m y zoom, propiedades a la derecha.
- **FR-007**: Las líneas, los vértices y las áreas se **arrastran** ajustándose a 1 m; las **cotas** se muestran por fuera (cadena de medidas y total en las rectangulares, lado por lado en las formas libres, diámetros en las elipses).
- **FR-008**: Se muestran superficie (m²) y volumen (m³) de cada espacio.

**Reglas**

- **FR-009**: Un espacio con residuos almacenados (spec 027) no se divide, no se une, no se achica, no cambia de unidad, no baja su capacidad por debajo de lo almacenado y no se elimina, ni su área ni su piso.
- **FR-010**: El diseño se guarda con **control de versión**: un guardado sobre una versión vieja se rechaza (409) sin perder el trabajo del otro usuario.
- **FR-011**: Cada cambio queda en la auditoría.

**Acceso**

- **FR-012**: Diseñan el **Administrador de la organización dueña de la sede** y el **staff de EcoLink**. Operaciones, Técnico ambiental y los demás usuarios de la organización ven el diseño en solo lectura. Para otras organizaciones, responde como inexistente.
- **FR-013**: La página se abre desde el detalle de la sede ("Áreas de almacenamiento") y desde el menú, solo para sedes de organizaciones gestoras o subgestoras.

### Key Entities *(include if feature involves data)*

- **Piso**: sede, nombre, orden.
- **Área**: piso, nombre, forma (rectangular, libre, elipse), posición y medidas o vértices.
- **Espacio**: parte de un área donde se almacena; medidas, alto, capacidad, unidad y umbrales. Para rectangulares, el árbol de divisiones.

## Trazabilidad con el canon

| Canon | Qué dice | Qué hace esta spec |
|---|---|---|
| D-TRT (2026-07-10), `branch_locations` | Canvas configurable de áreas por sucursal con coordenadas y footprint | Se reutiliza `branch_locations` como espacio, con pisos y forma |
| `waste_storage_placements` | Ledger de estancias de residuos en áreas | Spec 027 |
| CU-075–077 (provisionales) | Sin spec ni wireframes | Esta spec y la 027 los cubren; prototipo aprobado |
| CLAUDE.md: react-konva "recomendado" | Editor de canvas 2D | **SVG sin librería** (Clarification 2) |

## Success Criteria *(mandatory)*

### Measurable Outcomes

- **SC-001**: Un administrador diseña una bodega de 3 espacios con capacidades en menos de 5 minutos.
- **SC-002**: Las cotas y medidas coinciden al metro con lo dibujado en el 100 % de los casos probados.
- **SC-003**: Ningún cambio de diseño afecta a un espacio con residuos (0 casos en pruebas).
- **SC-004**: El lienzo responde sin retraso perceptible con 50 espacios por piso.

## Assumptions

- Las sedes elegibles son las de organizaciones con rol de negocio gestor o subgestor (las que reciben residuos).
- Los pisos se ordenan manualmente; no hay altura de piso.
- **Fuera de alcance**: inventario (spec 027), dividir formas libres, plano de fondo importado, compatibilidad química entre espacios, app móvil.
