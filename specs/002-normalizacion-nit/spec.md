# Feature Specification: Normalización de la identificación de organizaciones (NIT, CC, CE, Pasaporte, Tax ID)

**Feature Branch**: `002-normalizacion-nit`

**Created**: 2026-11-03

**Status**: Draft

**Input**: Hallazgo #11 de la revisión de seguridad de la carga masiva (especialista-seguridad, 2026-11-03): la identificación se compara tal como se escribe, así que `900111222`, `900.111.222` y `900111222-7` cuentan como organizaciones distintas y burlan RN-002. Propuesta aprobada por el usuario el 2026-11-03, con sus decisiones sobre los casos abiertos.

## Contexto

`organizations.tax_id` guarda texto libre (VARCHAR(30)), y la unicidad es compuesta con `tax_id_type` (RN-002: "No podrán existir dos organizaciones con el mismo número de identificación y tipo de documento"). Ni el formulario de organizaciones ni la carga masiva normalizan el valor. En la base local conviven los dos formatos para NIT: 10 de 18 organizaciones con guion y dígito de verificación, el resto sin él.

## User Scenarios & Testing *(mandatory)*

### User Story 1 - Un mismo NIT escrito de distintas formas es la misma organización (Priority: P1)

Quien registra una organización (formulario o carga masiva) puede escribir el NIT con o sin puntos, espacios, guion o dígito de verificación. El sistema lo reconoce como el mismo número y aplica RN-002 sobre él.

**Why this priority**: Es el hueco que permite duplicar organizaciones y crear un Generador "sombra" con la razón social de una empresa ya registrada.

**Independent Test**: Con una organización NIT `900123456`, intentar crear otra con `900.123.456-8` y comprobar que se rechaza como duplicada.

**Acceptance Scenarios**:

1. **Given** existe la organización NIT `900123456`, **When** se intenta crear otra con NIT `900.123.456`, `900123456-8` o ` 900 123 456 `, **Then** se rechaza por RN-002.
2. **Given** se escribe un NIT con dígito de verificación incorrecto (`900123456-1`), **When** se guarda, **Then** se rechaza indicando que el dígito de verificación no corresponde.
3. **Given** se escribe un NIT sin dígito de verificación, **When** se guarda, **Then** se acepta y se guarda solo el número base.
4. **Given** una CC escrita con puntos (`1.127.607.127`), **When** se guarda, **Then** queda como `1127607127`.
5. **Given** la carga masiva trae una fila con un NIT escrito con puntos que corresponde a un Generador existente, **When** se procesa, **Then** se reconoce como ese Generador y solo se vincula.

---

### User Story 2 - La identificación se muestra en formato legible (Priority: P2)

En listados y detalles el NIT se ve con puntos y su dígito de verificación (`900.123.456-8`) y la CC con puntos, aunque se guarden solo los dígitos.

**Why this priority**: Es la forma en que los usuarios reconocen un NIT en Colombia. No afecta la integridad.

**Independent Test**: Ver una organización NIT `900123456` en el listado y en el detalle y comprobar que aparece como `900.123.456-8`.

**Acceptance Scenarios**:

1. **Given** una organización NIT `900123456`, **When** se ve en listado o detalle, **Then** aparece `900.123.456-8`.
2. **Given** una organización CC `1127607127`, **When** se ve, **Then** aparece `1.127.607.127`.
3. **Given** una organización Pasaporte, CE o Tax ID, **When** se ve, **Then** aparece tal como quedó guardada.

---

### User Story 3 - El buscador encuentra el NIT escrito con cualquier formato (Priority: P2)

En el listado de organizaciones, buscar `900.123.456` o `900123456-8` encuentra la organización guardada como `900123456`.

**Independent Test**: Buscar el NIT con puntos y guion y comprobar que aparece la organización.

**Acceptance Scenarios**:

1. **Given** la organización NIT `900123456`, **When** se busca `900.123.456-8`, **Then** aparece en los resultados.

---

### User Story 4 - Migración de las identificaciones existentes (Priority: P1)

Las identificaciones ya guardadas se llevan al formato normalizado, sin perder ni fusionar organizaciones por error.

**Independent Test**: Correr la migración sobre datos con NIT en ambos formatos y comprobar el resultado y el comportamiento ante choques.

**Acceptance Scenarios**:

1. **Given** organizaciones con NIT `900123456-1` y `901.111.111`, **When** corre la migración, **Then** quedan `900123456` y `901111111`, sin validar el dígito de verificación guardado (decisión del usuario, 2026-11-03).
2. **Given** dos organizaciones del mismo tipo que quedarían con el mismo número normalizado, **When** corre la migración, **Then** se detiene sin aplicar ningún cambio y lista los choques para que alguien decida cuál se queda (decisión del usuario, 2026-11-03).
3. **Given** la organización Plataforma con NIT `ECOLINK-PLATFORM`, **When** corre la migración, **Then** queda intacta.

---

### Edge Cases

- **Persona natural con CC y con NIT del mismo número** (`CC 1127607127` y `NIT 1127607127-0`): siguen siendo organizaciones distintas, porque RN-002 se mantiene por número y tipo (decisión del usuario, 2026-11-03). No hay advertencia.
- **NIT con letras o símbolos** distintos de puntos, espacios y guion: se rechaza.
- **NIT de una sola cifra** o vacío tras quitar separadores: se rechaza.
- **El tipo de identificación cambia después de crear la organización**: no aplica. `tax_id` y `tax_id_type` son inmutables tras crear (ya es así en `OrganizationController::update()`).
- **Organización eliminada (soft delete) con el mismo NIT normalizado**: no bloquea, igual que hoy (índice único parcial `WHERE deleted_at IS NULL`).

## Requirements *(mandatory)*

### Functional Requirements

- **FR-001**: El sistema MUST normalizar la identificación antes de validarla y guardarla, según su tipo:
  - **NIT**: se quitan puntos y espacios. El dígito de verificación solo se reconoce cuando viene tras un guion (`900123456-8`). Sin guion, todos los dígitos son el número base, porque `9001234568` podría ser el NIT de 10 dígitos de una persona natural. Se guarda solo el número base, sin dígito de verificación.
  - **CC**: se quitan puntos y espacios. Solo dígitos, hasta 10.
  - **CE**: se quitan puntos y espacios. Solo dígitos, hasta 10.
  - **Pasaporte y Tax ID**: mayúsculas y sin espacios. Letras, números y guiones; los guiones se conservan.
- **FR-002**: Si el usuario escribe el dígito de verificación de un NIT, el sistema MUST comprobarlo con el algoritmo oficial de la DIAN (módulo 11) y rechazar el valor si no coincide. Si no lo escribe, no se exige.
- **FR-003**: RN-002 MUST aplicarse sobre el valor normalizado, en el formulario de organizaciones y en la carga masiva de Generadores.
- **FR-004**: La organización Plataforma (`is_platform_tenant`) MUST quedar fuera de la normalización y la validación de formato. Ninguna otra organización puede usar su identificación (decisión del usuario, 2026-11-03).
- **FR-005**: El buscador de organizaciones MUST encontrar una identificación aunque se escriba con puntos, espacios, guion o dígito de verificación.
- **FR-006**: Listados y detalles MUST mostrar el NIT con puntos y el dígito de verificación calculado, y la CC con puntos. Los demás tipos se muestran tal como se guardaron.
- **FR-007**: Una migración MUST normalizar las identificaciones existentes con las mismas reglas de FR-001, sin validar el dígito de verificación guardado. Si dos organizaciones activas del mismo tipo quedarían con el mismo valor, MUST detenerse sin aplicar cambios y listar los choques.
- **FR-008**: La normalización MUST ser una sola regla compartida por backend (validación y guardado) y frontend (vista previa y formato de presentación), para que ambos lados no diverjan.

### Key Entities

- **Organización** (existente): `tax_id` pasa a guardar el valor normalizado según `tax_id_type`. No se agregan columnas: el dígito de verificación del NIT se calcula, no se guarda.

## Success Criteria *(mandatory)*

### Measurable Outcomes

- **SC-001**: No es posible crear dos organizaciones activas del mismo tipo cuya identificación difiera solo en puntos, espacios, guion o dígito de verificación (0 duplicados en pruebas con todas las variantes).
- **SC-002**: El 100% de los NIT con dígito de verificación mal escrito se rechazan al registrarse.
- **SC-003**: Tras la migración, todas las identificaciones de organizaciones (salvo la Plataforma) cumplen el formato de su tipo.
- **SC-004**: Buscar un NIT en cualquiera de sus formatos encuentra la organización en el primer intento.

## Assumptions

- Los rangos de CE (solo dígitos, hasta 10) y de Pasaporte/Tax ID son conservadores. Si aparece un caso real que no encaje, se ajustan.
- La identificación de los contactos (`people.document_number`, RN-016) queda fuera de alcance; esta funcionalidad cubre solo organizaciones.
- La carga masiva aplica la misma regla (FR-003). Si la especificación 001 (carga en segundo plano) se implementa antes, hereda la normalización cuando esta se implemente, sin cambios adicionales en su diseño.
- Decisiones del usuario (2026-11-03): CC y NIT de persona natural siguen siendo organizaciones distintas; los choques detienen la migración; no se valida el dígito de verificación de lo ya guardado; la organización Plataforma se excluye.
