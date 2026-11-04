# Feature Specification: Carga masiva de residuos con plantilla Excel

**Feature Branch**: `003-carga-masiva-residuos-excel`

**Created**: 2026-11-03

**Status**: Draft

**Input**: User description: "Carga masiva de residuos con plantilla Excel (.xlsx), replicando lo hecho en la carga masiva de generadores (commits ce0d4bd, 0ddcb8a, 045e5bb). Decisiones del usuario (2026-11-03): (1) solo .xlsx, con plantilla descargable y las mismas salvaguardas de lectura segura que la de generadores; (2) obligatorios = los que exige la declaración: nombre, sede, categoría, cantidad, unidad, frecuencia y al menos una corriente Y/A o un código UN; el residuo sigue en Borrador; encabezados obligatorios con * rojo y nota de Excel en cada encabezado; (3) catálogos de un solo valor en listas desplegables con nombres; peligrosidad, corrientes y códigos UN escritos a mano separados por ';'; (4) plantilla armada para una organización, con sus sedes en lista desplegable; el frontend permite descargar la plantilla y subir el .xlsx."

## Contexto

La Carga Masiva de Residuos (autoservicio de Generador/Subgestor/Gestor, o a nombre de un Generador con relación activa — confirmado por el usuario 2026-08-11) recibe hoy un archivo CSV. Cada fila crea un residuo en Borrador y solo exige el nombre. Las columnas de catálogo y la sede se escriben como códigos (`KG`, `MONTHLY`, `SP01`…), que el usuario debe conocer o buscar aparte.

La Carga Masiva de Generadores pasó por el mismo problema y se resolvió (2026-11-02/03) con una plantilla Excel que trae listas desplegables generadas desde los catálogos, encabezados obligatorios con `*` rojo y notas por columna, y una lectura del archivo endurecida tras una revisión de seguridad. Esta funcionalidad lleva esas mismas correcciones a la carga de residuos.

Además, la carga de residuos dejaba crear residuos casi vacíos que luego no se podían declarar sin completarlos uno a uno en el asistente. Por decisión del usuario, la carga exigirá los mismos datos que la declaración.

## User Scenarios & Testing *(mandatory)*

### User Story 1 - Descargar una plantilla Excel lista para la organización (Priority: P1)

Un usuario autorizado a cargar residuos (de un Generador, Subgestor o Gestor, o personal de EcoLink) elige para qué organización va a cargar —la propia o un Generador vinculado— y descarga la plantilla. La plantilla trae una hoja de captura con los encabezados en orden; los obligatorios llevan un `*` rojo y cada encabezado tiene una nota que explica cómo diligenciarlo. Las columnas de sede, categoría de residuo, estado físico, unidad de medida y frecuencia de generación ofrecen listas desplegables con nombres reales: las sedes activas de esa organización y los valores activos de cada catálogo.

**Why this priority**: Sin plantilla no hay carga posible. Es lo que elimina los códigos que el usuario debía conocer de memoria.

**Independent Test**: Descargar la plantilla para una organización con sedes y comprobar que la hoja de captura tiene los encabezados esperados, los obligatorios marcados, una nota por encabezado y listas desplegables con las sedes de esa organización y los catálogos activos.

**Acceptance Scenarios**:

1. **Given** un usuario autorizado de un Generador, **When** descarga la plantilla, **Then** recibe un archivo Excel cuya lista de sedes contiene solo las sedes activas de su organización.
2. **Given** un usuario de un Subgestor o Gestor que carga a nombre de un Generador vinculado, **When** elige ese Generador y descarga la plantilla, **Then** la lista de sedes contiene las sedes activas de ese Generador.
3. **Given** un usuario que intenta descargar la plantilla para un Generador con el que no tiene relación activa, **When** la pide, **Then** se le niega, igual que se le negaría la carga.
4. **Given** la plantilla descargada, **When** el usuario abre el encabezado, **Then** nombre, sede, categoría, cantidad, unidad, frecuencia, corrientes Y/A y códigos UN llevan `*` rojo y todos los encabezados tienen su nota.
5. **Given** un catálogo con valores inactivos o eliminados, **When** se genera la plantilla, **Then** esos valores no aparecen en las listas.

---

### User Story 2 - Subir el Excel diligenciado y obtener residuos completos (Priority: P1)

El usuario diligencia la plantilla y la sube. Cada fila crea un residuo en Borrador para la organización elegida, ya con todos los datos que exige la declaración. El resultado muestra cuántos residuos se crearon y, para cada fila rechazada, su número y el motivo.

**Why this priority**: Es el objetivo de la carga. Un residuo creado por carga masiva debe poder declararse sin volver a editarlo.

**Independent Test**: Subir una plantilla con una fila completa y otra a la que le falta la categoría, y comprobar que se crea un residuo en Borrador con todos sus datos y que la segunda fila se reporta con su número y el campo faltante.

**Acceptance Scenarios**:

1. **Given** una fila con nombre, sede, categoría, cantidad, unidad, frecuencia y al menos una corriente Y/A o un código UN válidos, **When** se sube el archivo, **Then** se crea un residuo en Borrador con esos datos y sus clasificaciones.
2. **Given** una fila sin alguno de los campos obligatorios, **When** se sube el archivo, **Then** esa fila no crea nada y el resultado indica su número de fila y qué falta; las demás filas se procesan.
3. **Given** una fila sin corrientes Y/A y sin códigos UN, **When** se sube el archivo, **Then** se rechaza indicando que se requiere al menos uno de los dos.
4. **Given** valores de catálogo escritos con distinta capitalización o sin tildes ("kilogramo", "Metro Cubico"), **When** se sube el archivo, **Then** se reconocen igual que el valor del catálogo.
5. **Given** una sede, categoría, unidad, frecuencia o estado físico que no existe o no está activo, **When** se sube el archivo, **Then** la fila se rechaza indicando el valor no reconocido.
6. **Given** varias características de peligrosidad, corrientes Y/A o códigos UN en una celda separados por `;`, **When** se sube el archivo, **Then** el residuo queda con todos ellos; si alguno no existe o no es accesible, la fila se rechaza indicándolo.
7. **Given** encabezados con el `*` de obligatorio, **When** se sube el archivo, **Then** la carga reconoce las columnas igual que sin el `*`.

---

### User Story 3 - Rechazo seguro de archivos inválidos o maliciosos (Priority: P1)

Un archivo que no es un Excel válido, que no trae la hoja de captura, que supera los límites o que intenta agotar los recursos del servidor se rechaza sin procesar filas y con un mensaje claro.

**Why this priority**: El archivo lo sube el usuario y se procesa en el servidor. La revisión de seguridad de la carga de generadores encontró riesgos concretos (fórmulas, archivos comprimidos gigantes, celdas en columnas lejanas) que aplican igual aquí.

**Independent Test**: Subir un CSV, un Excel sin la hoja de captura, un Excel con fórmulas, un Excel que se infla al descomprimirse y uno con una celda en una columna muy lejana, y comprobar el rechazo o el tratamiento seguro de cada uno.

**Acceptance Scenarios**:

1. **Given** un archivo que no es `.xlsx` (por ejemplo, el CSV anterior), **When** se sube, **Then** se rechaza indicando que se debe usar la plantilla Excel.
2. **Given** un Excel sin la hoja de captura de la plantilla, **When** se sube, **Then** se rechaza indicando que se descargue la plantilla y se use esa hoja.
3. **Given** una celda con una fórmula, **When** se sube, **Then** se lee como texto, no se calcula, y no se acepta como valor válido.
4. **Given** un archivo cuyo contenido descomprimido supera el tope permitido, **When** se sube, **Then** se rechaza sin abrirlo por completo.
5. **Given** más filas de datos que el tope por archivo, **When** se sube, **Then** se procesan hasta el tope y el resultado indica que el resto no se procesó.
6. **Given** datos en columnas fuera de las de la plantilla, **When** se sube, **Then** se ignoran y no afectan el consumo de recursos.

---

### User Story 4 - Pantalla de carga con la nueva plantilla (Priority: P2)

La pantalla de Carga Masiva de Residuos deja elegir la organización (la propia o un Generador vinculado, y la organización en cuyo nombre actúa cuando es personal de EcoLink), descargar la plantilla para esa organización y subir el Excel. Deja de ofrecer la plantilla CSV y la tabla de códigos.

**Why this priority**: Es la cara visible del cambio, pero depende de que la plantilla y la carga ya funcionen.

**Independent Test**: En la pantalla, elegir un Generador vinculado, descargar la plantilla, subir un archivo y ver el resultado por fila.

**Acceptance Scenarios**:

1. **Given** la pantalla de carga, **When** el usuario elige a nombre de quién carga, **Then** el botón de descarga entrega la plantilla de esa organización.
2. **Given** la pantalla de carga, **When** el usuario intenta subir un archivo que no es `.xlsx`, **Then** el selector de archivos no lo ofrece y, si llega igual, se muestra el error del servidor.
3. **Given** un resultado con filas rechazadas, **When** termina la carga, **Then** la pantalla muestra cada fila rechazada con su número y motivo.

### Edge Cases

- **Plantilla de una organización sin sedes activas**: la plantilla se descarga, pero la lista de sedes queda vacía y su nota indica que primero se debe crear una sede; cualquier fila se rechaza por sede faltante.
- **Plantilla descargada para una organización y subida para otra**: la carga valida cada sede contra la organización elegida al subir; una sede de otra organización se rechaza como no reconocida.
- **Valores pegados en vez de elegidos de la lista**: pegar se salta la validación de Excel; la carga vuelve a validar cada valor contra el catálogo activo, así que las listas son una ayuda, no una garantía.
- **Catálogo con nombres repetidos**: si dos valores activos de un mismo catálogo tienen el mismo nombre al ignorar mayúsculas y tildes, la carga no debe elegir uno al azar; rechaza la fila indicando la ambigüedad.
- **Código de residuo repetido**: si la fila trae un código de residuo que ya existe en la organización, la fila se rechaza con su número (comportamiento actual).
- **Cantidad no numérica o negativa**: la fila se rechaza indicando el valor.
- **Fila completamente vacía entre filas con datos**: se ignora, sin contarla como error.
- **Archivo con solo la fila de encabezados**: se informa que no hay filas para procesar.
- **Generador vinculado cuya relación se desactiva entre la descarga y la subida**: la carga se niega con la misma regla de autorización de hoy.

## Requirements *(mandatory)*

### Functional Requirements

**Plantilla**

- **FR-001**: El sistema MUST ofrecer la descarga de una plantilla Excel de carga masiva de residuos para una organización concreta, con la misma autorización que la carga: la propia organización, un Generador con relación activa, o la organización indicada por personal de EcoLink.
- **FR-002**: La plantilla MUST tener una hoja de captura cuyos encabezados son las columnas de la carga, en un orden fijo.
- **FR-003**: Los encabezados de los campos obligatorios (nombre, sede, categoría de residuo, cantidad, unidad de medida, frecuencia de generación, corrientes Y/A y códigos UN) MUST llevar un `*` rojo; los opcionales no llevan marca.
- **FR-004**: Cada encabezado MUST llevar una nota de Excel que explique cómo diligenciar la columna, incluido el formato esperado y, para corrientes Y/A y códigos UN, que basta con diligenciar una de las dos y que varios valores se separan con `;`.
- **FR-005**: Las columnas de sede, categoría de residuo, estado físico, unidad de medida y frecuencia de generación MUST ofrecer listas desplegables con los nombres de los valores activos; la de sede, con las sedes activas de la organización para la que se generó la plantilla.
- **FR-006**: Los catálogos de las listas MUST ir en hojas que el usuario no pueda mostrar desde el menú de Excel.
- **FR-007**: Las listas desplegables MUST cubrir todas las filas hasta el tope de filas de la carga, y no más.

**Carga**

- **FR-008**: La carga MUST aceptar solo archivos `.xlsx` y rechazar cualquier otro formato, incluido el CSV anterior, con un mensaje que indique usar la plantilla.
- **FR-009**: La carga MUST leer el archivo con las salvaguardas de la carga de generadores: lector Excel explícito, tope de contenido descomprimido verificado antes de abrirlo, lectura solo de la hoja de captura, solo valores, sin calcular fórmulas, solo las columnas de la plantilla y tope de filas por archivo.
- **FR-010**: La carga MUST reconocer los encabezados con o sin el `*` de obligatorio.
- **FR-011**: Cada fila MUST exigir nombre, sede, categoría de residuo, cantidad, unidad de medida, frecuencia de generación y al menos una corriente Y/A o un código UN; una fila que no los cumpla MUST rechazarse indicando su número de fila y qué falta.
- **FR-012**: La carga MUST resolver sede, categoría de residuo, estado físico, unidad de medida y frecuencia de generación por nombre, sin distinguir mayúsculas ni tildes, solo contra valores activos; un valor no reconocido o ambiguo MUST rechazar la fila indicándolo.
- **FR-013**: La sede MUST resolverse solo entre las sedes de la organización para la que se carga.
- **FR-014**: Características de peligrosidad, corrientes Y/A y códigos UN MUST aceptar varios valores separados por `;`, con las mismas reglas de acceso de hoy (corrientes y códigos UN accesibles para la organización).
- **FR-015**: Cada residuo creado MUST quedar en Borrador, con la misma trazabilidad de creación que hoy (creado por, clasificaciones con su origen y fecha).
- **FR-016**: Una fila rechazada MUST NOT dejar datos a medias: o se crea el residuo completo con sus clasificaciones, o no se crea nada para esa fila.
- **FR-017**: El resultado MUST informar cuántos residuos se crearon, los residuos creados y, por cada fila rechazada, su número y motivo.
- **FR-018**: La carga MUST conservar las protecciones actuales de autorización y de límite de cargas.

**Pantalla**

- **FR-019**: La pantalla de Carga Masiva de Residuos MUST permitir elegir la organización, descargar la plantilla para ella y subir el `.xlsx`; MUST dejar de ofrecer la plantilla CSV y la tabla de códigos de catálogo.

### Key Entities

- **Plantilla de carga de residuos**: archivo Excel generado para una organización. Contiene la hoja de captura con los encabezados (obligatorios marcados, una nota por columna) y hojas ocultas con las sedes activas de esa organización y los valores activos de los catálogos de un solo valor.
- **Fila de carga**: una fila de la hoja de captura; corresponde a un residuo. Se identifica por su número de fila en el Excel para reportar errores.
- **Residuo (Borrador)**: el residuo creado por cada fila válida, con sede, categoría, cantidad, unidad, frecuencia, estado físico opcional, características de peligrosidad y clasificaciones (corrientes Y/A, códigos UN).
- **Resultado de la carga**: total creado, lista de residuos creados y lista de errores por número de fila.

## Success Criteria *(mandatory)*

### Measurable Outcomes

- **SC-001**: El 100 % de los residuos creados por carga masiva cumplen los requisitos de la declaración y pueden declararse sin editarlos.
- **SC-002**: Un usuario puede diligenciar la sede y los catálogos de un solo valor sin escribir ni conocer ningún código, eligiendo de listas.
- **SC-003**: Toda fila rechazada se reporta con su número de fila y un motivo comprensible para un usuario no técnico.
- **SC-004**: Ningún archivo malicioso de los casos conocidos (fórmulas, archivo comprimido inflado, columnas lejanas, exceso de filas) consume recursos más allá de los topes ni ejecuta contenido.
- **SC-005**: Una carga del tope de filas se procesa dentro del tiempo de espera del entorno actual.

## Assumptions

- **Tope de filas**: se usa el mismo tope que la carga de generadores (1000 filas de datos por archivo, decisión del usuario 2026-11-03 para esa carga). Hoy la carga de residuos admite 10.000; se reduce para mantener la carga dentro de los tiempos de espera y por consistencia. Ajustable si el usuario decide otro.
- **Corrientes Y/A y códigos UN**: ambos encabezados llevan `*` porque la fila exige al menos uno; la nota aclara que basta con uno de los dos.
- **Opcionales**: código de residuo (si se omite lo propone el sistema, RN-047), estado físico, características de peligrosidad, descripción, referencia interna, observaciones operativas. Peso promedio y fecha de generación se retiraron de la plantilla y de la carga (decisión del usuario, 2026-11-03): todavía no está claro para qué servirían.
- **Tipo de residuo y estado operativo**: se siguen asignando los valores por defecto de hoy (operativo y activo); no son columnas de la plantilla.
- **Peligrosidad, corrientes Y/A y códigos UN** se siguen escribiendo por código, como hoy, porque admiten varios valores por celda.
- **Fotografías y ficha de seguridad**: un Excel no transporta archivos; se siguen subiendo aparte desde el residuo. La carga exige los datos de la declaración, no sus adjuntos.
- **Procesamiento síncrono**: la carga se procesa mientras el usuario espera, como hoy. El procesamiento en segundo plano se trata en la spec 001 para generadores y queda fuera de esta.
- **Dependencia**: reutiliza la librería de lectura y escritura de Excel ya incorporada para la carga de generadores; no se agregan dependencias nuevas.
