# Feature Specification: Distribución de pesos de descargue

**Feature Branch**: `main` (sin rama propia, como las specs 004–019)

**Created**: 2026-11-23

**Status**: Draft

**Input**: User description: "Distribución de pesos de descargue entre generadores/sedes y residuos, antesala del certificado (CU-073.8). Después de conciliar, cuando intermedia un Subgestor se reparte el peso recibido entre los distintos generadores, con una plantilla de Excel en forma de matriz: filas generador/sede y columnas tratamiento/residuo. Decisiones del usuario del 2026-11-23 (no reabrir)."

## Contexto

La spec 015 registra cada **descargue** en planta agrupado por **tratamiento + gestor**. Cada grupo guarda sus **líneas**: una por residuo programado, con su generador, su sede y el peso con que se cargó. Ese peso puede faltar. La planta pesa el **total del grupo**, no cada línea. La spec 019 concilia ese total cuando la diferencia supera la tolerancia del gestor y deja una **cantidad acordada** por grupo.

Falta un paso antes del certificado: saber **cuánto de ese total corresponde a cada generador, sede y residuo**. Cuando un **Subgestor** recoge en varios generadores y descarga todo junto, solo él sabe cómo repartirlo. Esta funcionalidad le da una **matriz por descargue** para hacerlo, en pantalla o con una plantilla de Excel, y la deja fija al confirmarla. Cuando no hay Subgestor, el sistema reparte solo, en proporción a lo cargado.

El resultado es la **base de la cantidad certificable** de cada generador/sede/residuo. La generación del certificado queda fuera de esta spec.

**Relación con la documentación**: ningún CU describe esta distribución. Lo más cercano es CU-074, la conciliación masiva: un asistente por residuo, con un "Analista de Conciliación" genérico, sobre el modelo de conciliación por residuo que la spec 019 reemplazó por la conciliación por grupo. El DDL de `esquema-bd` deja `conciliation_items`, una fila por residuo colgada de una conciliación, "para la distribución". No encaja, porque los grupos dentro de la tolerancia no tienen conciliación. Ver "Trazabilidad y desvíos aprobados".

## Clarifications

### Session 2026-11-23

1. Q: ¿Qué total se reparte en cada grupo? → A: Si el grupo estaba **fuera de tolerancia**, la **cantidad acordada** en la conciliación; el grupo no se distribuye hasta que la conciliación esté Acordada. Si estaba **dentro de tolerancia**, el **peso de báscula** de planta.
2. Q: ¿Quién distribuye? → A: **El Subgestor**, cuando intermedia uno. **Sin Subgestor** (un generador que se transporta a sí mismo, o el gestor que recoge), **el sistema reparte automáticamente** en proporción al peso cargado y deja la distribución confirmada.
3. Q: ¿Cómo viene la plantilla de Excel? → A: **Pre-llenada**:
   - solo con las filas y columnas que tienen carga real;
   - con las celdas sin carga bloqueadas;
   - con una **sugerencia proporcional** al peso cargado.
4. Q: ¿Solo Excel? → A: **Excel y pantalla.** La matriz se ve y se edita en la web; el Excel es para cargas grandes y llena la misma matriz.
5. Q: ¿Qué abarca una matriz? → A: **Un descargue**, con columnas de todos sus grupos. Se puede distribuir cuando **todos** sus grupos tienen base.
6. Q: ¿Qué tan exacta debe ser la suma? → A: **Exacta al gramo.** Las celdas de cada grupo suman su base con 3 decimales en kg. Si no cuadra, se rechaza **todo**, indicando la diferencia por grupo.
7. Q: ¿Se puede corregir al confirmar? → A: **No.** La matriz es **borrador** mientras se edita y queda **inmutable al confirmarla**, porque es la base del certificado.
8. Q: ¿Los generadores la ven o reciben aviso? → A: **Por ahora no.** La ven el **Subgestor**, el **gestor receptor** y el **staff** de EcoLink, que solo consulta. El generador verá su parte en el certificado.
9. Q: ¿Y los residuos que se cargaron sin peso? → A: Sus celdas quedan **editables, con sugerencia de 0 kg**. Solo se bloquean las celdas que no corresponden a ninguna carga.
10. Q: ¿Qué se reparte en un descargue parcial? → A: **Solo la base de este descargue**, entre todas las líneas del grupo. El remanente se reparte en el descargue siguiente, con su propia matriz.
11. Q: ¿Qué pasa si después la cantidad tratada no coincide con la distribuida (RN-128 / RTX-004)? → A: Se decide en la **spec de certificados**, no aquí.
12. Q: Sin Subgestor, ¿qué pasa si alguna línea se cargó sin peso? → A: **No queda pendiente.** La distribución reparte los pesos del **manifiesto de descargue** (lo que firmó la planta o el gestor) hacia los residuos de los **manifiestos de cargue** de cada generador. El reparto automático sigue: las líneas sin peso cargado reciben 0 kg (corrección del usuario, 2026-11-23).
13. Q: ¿Hay tarjeta en el Inicio o avisos? → A: **No hay tarjeta en el Inicio.** Hay bandeja, y un **aviso** a la organización que debe distribuir (por ejemplo, el Subgestor) cuando tiene un descargue pendiente de distribución.
14. Q: ¿Qué pasa si un generador/sede tiene dos líneas del mismo residuo en el mismo grupo? → A: **Se suman** en una sola celda.
15. Para qué sirve el resultado: lo distribuido por línea es lo que usará el certificado. Cada generador recibe un certificado que corresponde al **servicio que solicitó**.
16. Q: ¿Cómo se gobierna el estado? → A: Con el **motor de workflow** (D-WF-06): Borrador → Confirmada, igual que la conciliación.
17. Q: ¿Qué permisos usa? → A: **Permisos propios** de distribución, de consulta y de gestión, para Administrador, Operaciones y Logística.
18. Q: ¿Se aceptan fórmulas en la plantilla? → A: Sí. Se toma **el valor que guardó la hoja de cálculo**, sin calcular nada en el servidor; una fórmula sin valor guardado es un error de esa celda.
19. Q: ¿Y un transportador sin rol de Subgestor que recoge en varios generadores? → A: **Reparto automático.** Solo distribuye a mano una organización con el rol de negocio **Subgestor** activo.
20. Q: ¿Qué pasa si falla la preparación de la distribución al cerrar el descargue o al acordar la conciliación? → A: **El cierre y el acuerdo quedan hechos igual.** La distribución se prepara **después**, no en el mismo momento. Si falla, se puede **solicitar de nuevo** más tarde. El Subgestor distribuye en la página o con la plantilla de Excel, que la aplicación le entrega **pre-llenada** con los datos del descargue (usuario, 2026-11-23).
21. Q: ¿Se puede corregir una distribución confirmada? → A: **Sí, anulándola** (usuario, 2026-11-24, a partir de la revisión de seguridad):
   - la **anula la transportadora**, con Administrador, Operaciones o Logística y un permiso propio de anulación; el staff solo consulta;
   - se exige un **motivo**, que queda guardado en la distribución anulada (que no se puede modificar) y en la línea de tiempo; la auditoría registra la anulación sin copiar el texto del motivo, por si trae datos personales (como en la spec 019);
   - la anulada se **conserva tal cual** para trazabilidad, y se prepara una **nueva** para el mismo descargue con el **modo vigente** (Subgestor → Por distribuir con la sugerencia; si no, automática y confirmada);
   - se puede anular mientras no exista un **certificado** emitido con esa base; la spec de certificados agregará ese bloqueo.
22. Q: ¿Quién ve el estado de la distribución en las pantallas del descargue y de la conciliación? → A: **Solo las partes de la distribución y el staff.** Quien ve la recepción sin ser parte (tripulación, quien ve el recorrido) no recibe nada de la distribución (usuario, 2026-11-24).
23. Q: ¿La receptora ve los nombres de las personas de la transportadora en la línea de tiempo? → A: **Sí, nombres completos**, en todos los eventos (usuario, 2026-11-24).

## User Scenarios & Testing *(mandatory)*

### User Story 1 - Distribuir en pantalla el peso de un descargue (Priority: P1)

Un usuario de Logística de un Subgestor abre un descargue que ya tiene base en todos sus grupos. Ve una matriz:
- **filas**: generador / sede;
- **columnas**: tratamiento · gestor / residuo, agrupadas por grupo;
- **celdas**: los kg asignados.

Cada grupo muestra su base, la suma actual de sus celdas y la diferencia. La matriz arranca con la sugerencia proporcional. El usuario ajusta celdas y guarda como borrador las veces que quiera. Cuando todos los grupos cuadran al gramo, la confirma y queda fija.

**Why this priority**: es el núcleo de la funcionalidad. Sin ella no hay base por generador para el certificado.

**Independent Test**:
1. Con un descargue de un Subgestor con dos grupos y tres generadores, abrir la matriz: aparecen la sugerencia proporcional y las celdas sin carga bloqueadas.
2. Cambiar celdas y guardar borrador: se puede volver a abrir con los mismos valores.
3. Intentar confirmar con un grupo descuadrado: se rechaza con la diferencia.
4. Cuadrar y confirmar: queda confirmada y ya no se puede editar.

**Acceptance Scenarios**:

1. **Given** un descargue cerrado de un Subgestor cuyos grupos tienen base, **When** un usuario autorizado del Subgestor abre la distribución, **Then** ve la matriz con:
   - solo las filas (generador/sede) y columnas (residuo dentro de cada grupo) que tienen carga;
   - las celdas sin carga bloqueadas;
   - cada celda con carga pre-llenada con la sugerencia proporcional, cuya suma por grupo es exactamente su base.
2. **Given** la matriz abierta, **When** el usuario cambia celdas y guarda, **Then** queda un **borrador** con esos valores, aunque algún grupo no cuadre, y cada grupo muestra su base, su suma y la diferencia.
3. **Given** un borrador donde algún grupo no suma su base, **When** el usuario intenta confirmar, **Then** se rechaza toda la confirmación y se indica cada grupo descuadrado con su diferencia en kg (de más o de menos).
4. **Given** un borrador donde todos los grupos cuadran al gramo y ninguna celda es negativa, **When** el usuario confirma, **Then** la distribución queda **Confirmada**, con fecha y usuario, y ya no admite cambios por ningún medio.
5. **Given** un residuo del grupo que se cargó sin peso, **When** se abre la matriz, **Then** su celda está habilitada con sugerencia 0 kg y el usuario puede asignarle peso.
6. **Given** un descargue con un grupo fuera de tolerancia cuya conciliación no está Acordada, **When** el Subgestor busca distribuirlo, **Then** el descargue aparece "Esperando conciliación" y no permite abrir la matriz para editar.

---

### User Story 2 - Distribuir con la plantilla de Excel (Priority: P1)

Con muchos generadores, el Subgestor descarga una plantilla de Excel del descargue. Tiene la misma matriz y la misma sugerencia, con las celdas sin carga bloqueadas. La llena fuera de línea y la carga. Si es válida, sus valores reemplazan el borrador y el usuario revisa en pantalla antes de confirmar. Si no, ve los errores con su fila y columna.

**Why this priority**: es el pedido explícito del usuario para los recorridos con muchos generadores, donde editar celda por celda en pantalla no escala.

**Independent Test**:
1. Descargar la plantilla de un descargue y cargarla sin cambios: el borrador queda igual a la sugerencia.
2. Cargar una con valores cambiados: el borrador toma esos valores.
3. Cargar una con un texto en una celda, un negativo y un valor en una celda bloqueada: se rechaza con los tres errores ubicados.

**Acceptance Scenarios**:

1. **Given** un descargue distribuible, **When** el usuario descarga la plantilla, **Then** recibe un archivo de Excel con:
   - una fila por generador/sede y una columna por residuo de cada grupo, con encabezados que identifican tratamiento, gestor y residuo;
   - la base de cada grupo;
   - la sugerencia proporcional en cada celda con carga;
   - las celdas sin carga bloqueadas;
   - una referencia al descargue, para reconocerlo al cargarla.
2. **Given** una plantilla llena y válida, **When** el usuario la carga, **Then** sus valores **reemplazan por completo** el borrador. La matriz en pantalla los muestra con el cuadre por grupo y nada queda confirmado hasta que el usuario confirme.
3. **Given** una plantilla con errores (texto o número inválido, negativo, valor en una celda bloqueada, más de 3 decimales, filas o columnas agregadas o quitadas), **When** el usuario la carga, **Then** se rechaza **entera**, el borrador no cambia y se listan todos los errores con fila, columna y motivo.
4. **Given** una plantilla de **otro descargue**, o generada antes de que cambiara la estructura o la base del descargue, **When** el usuario la carga, **Then** se rechaza indicando que debe descargar una plantilla nueva.
5. **Given** una plantilla válida cuyos grupos no cuadran, **When** el usuario la carga, **Then** se acepta como borrador (el cuadre se exige al confirmar) y la pantalla señala los grupos descuadrados.
6. **Given** una distribución ya confirmada, **When** alguien intenta cargar una plantilla, **Then** se rechaza: la distribución es inmutable.

---

### User Story 3 - Distribución automática sin Subgestor (Priority: P1)

Cuando la organización que transportó no es un Subgestor intermediario (un generador que lleva sus propios residuos, o el gestor que recoge y descarga en su planta), el sistema reparte la base de cada grupo en proporción al peso cargado y deja la distribución confirmada sin intervención humana. Lo hace en cuanto todos los grupos tienen base.

**Why this priority**: sin esto, los descargues sin Subgestor no tendrían base por generador para el certificado.

**Independent Test**: cerrar un descargue de un generador en autotransporte, con todos sus grupos dentro de tolerancia. La distribución queda Confirmada al instante, con el reparto proporcional y sin que nadie la toque.

**Acceptance Scenarios**:

1. **Given** un descargue sin Subgestor cuyos grupos quedan todos dentro de tolerancia, **When** se cierra la recepción, **Then** su distribución queda **Confirmada automáticamente** con el reparto proporcional de cada grupo, que suma exactamente su base.
2. **Given** un descargue sin Subgestor con un grupo fuera de tolerancia, **When** su conciliación pasa a Acordada (y los demás grupos ya tienen base), **Then** la distribución se confirma automáticamente con la cantidad acordada como base de ese grupo.
3. **Given** una distribución automática, **When** cualquier usuario la consulta, **Then** se ve marcada como "Automática" y ningún usuario la puede editar.
4. **Given** un descargue sin Subgestor en el que alguna línea se cargó sin peso, **When** todos sus grupos tienen base, **Then** el sistema lo reparte igual y lo confirma: las líneas sin peso cargado reciben 0 kg y el resto se reparte en proporción (Clarification 12).
5. **Given** un descargue sin Subgestor con un grupo en el que **ninguna** línea tiene peso cargado, **When** el sistema lo distribuye, **Then** reparte la base de ese grupo en **partes iguales** entre sus líneas, al gramo y por el método del mayor resto, y lo confirma.

---

### User Story 4 - Ver qué descargues están por distribuir (Priority: P2)

Un usuario del Subgestor entra a una bandeja con tres pestañas:
- **Por distribuir**: tienen base y no tienen borrador;
- **En borrador**;
- **Confirmadas**.

En otra sección, aparte, ve los descargues **esperando conciliación**. El gestor receptor y el staff ven las mismas distribuciones de las que son parte, solo para consultar.

**Why this priority**: sin bandeja, el Subgestor tiene que ir descargue por descargue para saber qué le falta. Va después de las historias que producen la distribución.

**Independent Test**: con un descargue en cada situación, cada uno aparece en su pestaña. Un usuario de otra organización no ve ninguno.

**Acceptance Scenarios**:

1. **Given** descargues de un Subgestor en distintas situaciones, **When** un usuario del Subgestor abre la bandeja, **Then** cada uno aparece en su pestaña, con:
   - fecha;
   - recorrido;
   - planta receptora;
   - número de grupos y de generadores;
   - total a distribuir;
   - estado.
2. **Given** un usuario del gestor receptor de un descargue en modo plataforma, **When** abre la bandeja, **Then** ve esas distribuciones solo para consultar, sin acciones de edición, plantilla ni confirmación.
3. **Given** un usuario del staff, **When** abre la bandeja o una distribución, **Then** puede consultar todo, pero no editar, cargar ni confirmar.
4. **Given** un usuario de una organización que no es ni transportadora ni receptora del descargue, **When** pide la distribución por enlace directo, **Then** recibe la misma respuesta de "no encontrado" que para un descargue inexistente.
5. **Given** una distribución confirmada, **When** un usuario autorizado la consulta, **Then** ve la matriz final, quién y cuándo la confirmó (o "Automática") y la línea de tiempo: borradores guardados, plantillas cargadas y confirmación.

---

### User Story 5 - Anular una distribución confirmada (Priority: P2)

Un usuario autorizado de la transportadora detecta que una distribución confirmada quedó mal (un error de digitación, o un reparto automático que debió hacerlo el Subgestor). La anula indicando el motivo. La anulada se conserva para consulta y el descargue vuelve a prepararse con el modo vigente.

**Why this priority**: sin anulación, un error al confirmar queda para siempre en la base del certificado.

**Independent Test**: confirmar una distribución, anularla con motivo: queda "Anulada" con quién, cuándo y por qué; aparece una nueva para el mismo descargue (en Por distribuir o automática y confirmada); la anulada sigue consultable y enlaza a la nueva.

**Acceptance Scenarios**:

1. **Given** una distribución confirmada, **When** un usuario de la transportadora con permiso de anular la anula con un motivo, **Then** queda **Anulada** con fecha, usuario y motivo, sus cantidades no cambian, y se prepara una nueva distribución del mismo descargue con el modo vigente.
2. **Given** una anulación sin motivo, **When** se envía, **Then** se rechaza.
3. **Given** una distribución en borrador o ya anulada, **When** alguien intenta anularla, **Then** se rechaza.
4. **Given** un usuario del staff, de la receptora o sin el permiso, **When** intenta anular, **Then** se rechaza; para una organización ajena, la respuesta es la de "no encontrado".
5. **Given** una distribución anulada, **When** un usuario autorizado la consulta, **Then** la ve en solo lectura, marcada "Anulada", con el motivo y un enlace a la distribución que la reemplazó.

### Edge Cases

- **Descargue parcial**: la base de un grupo en este descargue se reparte entre todas sus líneas, y el remanente que siguió en el vehículo se distribuye en el siguiente descargue, con su propia matriz. La sugerencia usa el peso cargado de cada línea como peso de la proporción.
- **Varias líneas en una celda**: un mismo generador/sede puede tener dos líneas del mismo residuo en el mismo grupo (dos ítems de solicitud distintos). Se **suman** en una sola celda (Clarification 14). Como el certificado corresponde a cada servicio solicitado (Clarification 15), al guardar el sistema reparte la celda entre esas líneas en proporción a su peso cargado, sumando exacto al gramo. Si ninguna tiene peso, el reparto es en partes iguales.
- **Cambio de la base después de abrir el borrador**: si cambia la base de un grupo, la distribución vuelve a "Por distribuir" y el borrador anterior se descarta, quedando registrado en la línea de tiempo. Ocurre, por ejemplo, si la conciliación se acuerda después y la matriz se había abierto solo para consultar.
- **Falla la preparación**: el descargue ya cerrado y la conciliación ya acordada no se revierten. El descargue aparece en "Por distribuir" sin distribución preparada, con la opción **Solicitar distribución** para reintentarlo (Clarification 20).
- **Concurrencia**: si dos usuarios editan el mismo borrador, gana el primero en guardar. El segundo recibe un aviso de que el borrador cambió y debe recargar. Lo mismo pasa con dos confirmaciones simultáneas.
- **Grupo con base 0 kg** (por ejemplo, conciliado a 0): todas sus celdas deben ser 0 para confirmar.
- **Descargue externo**, sin gestor en la plataforma: distribuye el Subgestor si lo hay, y solo lo ven la transportadora y el staff, igual que la conciliación externa (spec 019, H2).
- **Plantilla con fórmulas**: se toma el valor que la hoja de cálculo guardó en el archivo, sin calcularlo (Clarification 18); si no trae valor guardado, es un error de la celda. Las celdas que quedan vacías cuentan como error si tienen carga.
- **Generador en autotransporte**: en la distribución automática el generador es la organización transportadora, así que la ve como parte. Esto no contradice la decisión 8, que se refiere a los generadores atendidos por un Subgestor.

## Requirements *(mandatory)*

### Functional Requirements

**Base y disponibilidad**

- **FR-001**: La base de cada grupo debe ser:
  - la **cantidad acordada** de su conciliación, si el grupo requería conciliación;
  - el **peso de báscula** del grupo, si estaba dentro de tolerancia.
- **FR-002**: Un descargue solo se puede distribuir cuando su recepción está **cerrada** y **todos** sus grupos tienen base. Con algún grupo esperando conciliación Acordada, el descargue debe mostrarse "Esperando conciliación".
- **FR-003**: El sistema debe distinguir dos modos:
  - **Con Subgestor**: la organización transportadora tiene el rol de negocio **Subgestor** activo, no es la receptora y no es el generador de todas las líneas. Distribuye ella.
  - **Automático**: cualquier otro caso (generador en autotransporte, gestor que recoge, transportador sin rol de Subgestor). Distribuye el sistema (Clarification 19).
- **FR-004**: Debe haber **una sola distribución vigente por descargue** (las anuladas se conservan aparte, FR-025).

**Matriz**

- **FR-005**: La matriz de un descargue debe tener:
  - una **fila por generador/sede** que aparece en alguna línea de sus grupos;
  - una **columna por residuo dentro de cada grupo**, agrupadas por tratamiento · gestor;
  - una celda habilitada por cada combinación con carga y bloqueadas las demás;
  - por cada grupo: base, suma actual y diferencia.
- **FR-006**: La **sugerencia** de cada grupo debe repartir su base en proporción al peso cargado de cada línea, en gramos y por el método del mayor resto, de modo que sume exactamente la base. Las líneas sin peso cargado reciben 0. Si ninguna línea del grupo tiene peso cargado, la sugerencia reparte la base en partes iguales entre sus líneas, por el mismo método.
- **FR-007**: Las celdas deben aceptar cantidades en kg, no negativas, con hasta 3 decimales.

**Borrador y confirmación (con Subgestor)**

- **FR-008**: Los usuarios autorizados del Subgestor deben poder **guardar un borrador** cuantas veces quieran, aunque no cuadre. El borrador conserva los valores entre sesiones.
- **FR-009**: Para **confirmar**, cada grupo debe sumar exactamente su base al gramo y ninguna celda puede ser negativa ni estar vacía. Si algo falla, se rechaza **todo**, indicando cada grupo descuadrado y su diferencia.
- **FR-010**: Una distribución confirmada es **inmutable**: no se edita, no se reemplaza con plantilla y no se borra (RN-CNC-015, RN-158). La única acción posible sobre ella es **anularla** (FR-025), que no cambia sus valores.
- **FR-011**: Si cambia la base de un grupo antes de confirmar, el borrador se descarta, queda registro en la línea de tiempo y la matriz se vuelve a ofrecer con la nueva sugerencia.
- **FR-012**: Ante dos acciones simultáneas sobre la misma distribución (guardar o confirmar), gana la primera. La segunda se rechaza con un aviso de que la distribución cambió.

**Plantilla de Excel**

- **FR-013**: La plantilla descargable debe tener:
  - la misma estructura que la matriz (FR-005);
  - las sugerencias, o los valores del borrador si ya existe uno;
  - las celdas sin carga bloqueadas;
  - la base de cada grupo;
  - una identificación del descargue y de su versión de estructura y bases.
- **FR-014**: Una plantilla cargada se valida **entera** antes de aplicarse. Se rechaza si:
  - pertenece a otro descargue o a una versión anterior;
  - agrega o quita filas o columnas;
  - pone valores en celdas bloqueadas;
  - tiene valores no numéricos, negativos, con más de 3 decimales, o vacíos en celdas con carga.
- **FR-015**: Si la plantilla es válida, **reemplaza por completo** el borrador. Si no, el borrador no cambia y el usuario recibe la lista de errores con fila, columna y motivo.

**Distribución automática (sin Subgestor)**

- **FR-016**: En cuanto un descargue sin Subgestor tiene base en todos sus grupos, el sistema crea su distribución con la sugerencia proporcional (FR-006) y la deja **Confirmada**, marcada como automática. Las líneas sin peso cargado reciben 0 kg. En un grupo en el que ninguna línea tiene peso, la base se reparte en partes iguales entre sus líneas (Clarification 12).

**Visibilidad, permisos y auditoría**

- **FR-017**: Pueden ver una distribución:
  - la organización **transportadora**;
  - la organización **receptora**, solo en modo plataforma;
  - el **staff** de EcoLink.

  Para cualquier otro usuario, el descargue y su distribución deben responder igual que uno inexistente. Por ahora los generadores atendidos por un Subgestor no la ven.
- **FR-018**: Solo los roles **Administrador, Operaciones y Logística** del Subgestor pueden guardar, cargar plantillas y confirmar. La receptora y el staff solo consultan.
- **FR-019**: Debe quedar en la **auditoría** y en la **línea de tiempo**, con usuario, organización y fecha:
  - el guardado de un borrador;
  - la carga de una plantilla (válida o rechazada, con el número de errores);
  - el descarte por cambio de base;
  - la confirmación;
  - la distribución automática (RN-CNC-025).
- **FR-020**: La bandeja debe listar los descargues del usuario en "Por distribuir", "En borrador" y "Confirmadas", y aparte los que están "Esperando conciliación", con los datos de US4.
- **FR-020b**: Cuando un descargue con Subgestor pasa a "Por distribuir", sus usuarios autorizados reciben un **aviso** con enlace al descargue en la bandeja. No se avisa a los generadores (Clarification 8) ni hay tarjeta en el Inicio (Clarification 13).

**Integración**

- **FR-021**: La distribución no modifica el MDE, la recepción, el peso de báscula ni la conciliación.
- **FR-022**: La cantidad confirmada por línea (generador, sede, residuo) debe quedar disponible como la **base certificable** para la spec de certificados.
- **FR-024**: La distribución se prepara **después** del cierre del descargue o del acuerdo de la conciliación, fuera de esa operación. Un fallo al prepararla no revierte el cierre ni el acuerdo. Los usuarios autorizados de la transportadora deben poder **solicitar la distribución** de nuevo para un descargue que tiene base y todavía no tiene distribución (Clarification 20).
- **FR-025**: Los usuarios de la transportadora con el permiso de anulación deben poder **anular** una distribución **confirmada**, con un motivo obligatorio. La anulada conserva sus valores y queda consultable. Al anular, el descargue vuelve a prepararse con el modo vigente (FR-003, FR-024), y la nueva distribución pasa a ser la base certificable (FR-022). La anulación queda en la auditoría y en la línea de tiempo (Clarification 21).
- **FR-026**: El estado de la distribución en las pantallas del descargue y de la conciliación solo se muestra a las partes de la distribución (FR-017) y al staff (Clarification 22).
- **FR-023**: Las pantallas del descargue (spec 015) y de la conciliación (spec 019) deben mostrar el estado de la distribución (Esperando conciliación, Por distribuir, Borrador, Confirmada o Automática) y enlazarla para quien tenga permiso de verla.

### Key Entities *(include if feature involves data)*

- **Distribución de descargue**: una por descargue. Lleva:
  - el modo (con Subgestor o automática);
  - el estado (Borrador o Confirmada);
  - quién y cuándo confirmó;
  - una versión, para detectar cambios concurrentes y plantillas viejas.
- **Celda / línea distribuida**: la cantidad en kg asignada a cada línea de un grupo del descargue (generador + sede + residuo, dentro de un tratamiento · gestor). Es la base certificable al confirmar.
- **Base del grupo**: la cantidad acordada o el peso de báscula, según FR-001. Se calcula y se conserva junto con la distribución confirmada para que quede trazable.
- **Carga de plantilla**: un registro de cada archivo cargado (quién, cuándo, resultado y errores), para la línea de tiempo y la auditoría.

## Trazabilidad y desvíos aprobados

| Fuente | Qué dice la documentación | Qué hace esta spec |
|---|---|---|
| CU-073.8, RN-CNC-010/011/014 | La conciliación acordada habilita el certificado (`allows_certificate_generation`) | Lo que deja lista la base certificable es la **distribución confirmada**. Habilitar el certificado se decide en su spec |
| RN-CNC-009 | Solo se acuerda si todos los ítems tienen cantidad | Igual: para confirmar, todas las celdas con carga deben tener valor (FR-009) |
| RN-CNC-012, RN-127 | La cantidad acordada es la base de la certificada | La base certificable pasa a ser la cantidad **distribuida** por línea (FR-022) |
| RN-CNC-013 frente a RN-128 / RTX-004 | Inconsistencia pendiente entre cantidad certificada y cantidad tratada | **Sigue abierta**, para la spec de certificados (Clarification 11) |
| RN-CNC-015, RN-158 | Lo acordado es inmutable | Igual: la distribución confirmada es inmutable (FR-010) |
| RN-CNC-019 | Una conciliación por descargue y contraparte | Una distribución por descargue (FR-004) |
| RN-CNC-020/021 [PENDIENTE] | Catálogo de métodos y formato de plantilla sin definir | Método fijo: sugerencia proporcional editable. Plantilla en forma de matriz (Clarifications 3 y 5) |
| RN-CNC-022, CU-074.5 | Validar lo cargado en bloque antes de confirmar | Igual, con rechazo total (FR-014/015) |
| CU-074.6 FA-01, CU-074.7 FA-02 | Excluir filas y procesamiento parcial | **No**: se rechaza todo si algo no cuadra (Clarification 6) |
| RN-CNC-023 | Solo habilita lo acordado sin discrepancia pendiente | Un grupo sin conciliación Acordada no se distribuye (FR-002) |
| RN-CNC-024 | Previsualizar certificados | Fuera de alcance |
| RN-CNC-025 | Toda operación es auditable | FR-019 |
| RN-RCP-067 (CU-070.4) | El desglose por residuo no puede superar el neto | Criterio más estricto: suma **exacta** a la base (Clarification 6) |
| CU-074 (actor "Analista de Conciliación", permisos `conciliation.*`) | Actor genérico | Actúa el Subgestor con Administrador, Operaciones y Logística (Clarification 2). Los nombres de permiso se revisan contra el Catálogo de Permisos en el plan |
| `esquema-bd`: `conciliation_items` | Una fila por residuo colgada de una conciliación | **No se usa**: entidad nueva colgada de las líneas del descargue, porque los grupos dentro de tolerancia no tienen conciliación. Se registra en `esquema-bd` al cerrar |

## Success Criteria *(mandatory)*

### Measurable Outcomes

- **SC-001**: En el 100 % de las distribuciones confirmadas, la suma de las celdas de cada grupo es exactamente su base, al gramo.
- **SC-002**: Un Subgestor distribuye en pantalla un descargue de hasta 10 generadores y 2 grupos en menos de 5 minutos, partiendo de la sugerencia.
- **SC-003**: Una plantilla de hasta 200 generadores/sedes se carga y valida, mostrando el resultado o la lista completa de errores, en menos de 30 segundos.
- **SC-004**: El 100 % de los descargues sin Subgestor queda con su distribución confirmada automáticamente sin intervención humana, en cuanto tiene base en todos sus grupos.
- **SC-007**: Cuando un descargue con Subgestor queda por distribuir, el Subgestor recibe el aviso en menos de 5 minutos.
- **SC-005**: Ningún usuario ajeno a la transportadora, la receptora (modo plataforma) o el staff puede ver ni deducir la existencia de una distribución.
- **SC-006**: Después de confirmar, la distribución, el MDE, la recepción, el peso de báscula y la conciliación permanecen idénticos ante cualquier intento de cambio.

## Assumptions

- Las cantidades se expresan en **kg**, como en las specs 015 y 019.
- El **permiso** de distribución se asigna a Administrador, Operaciones y Logística de todas las organizaciones. Que una organización actúe como Subgestor en un descargue se deduce de ese descargue, no del rol.
- **No hay tarjeta en el Inicio** (Clarification 13). El aviso de FR-020b es un **correo** a los usuarios con permiso del Subgestor, enviado después de guardar los cambios con el mismo mecanismo de la spec 019, más la bandeja. Una spec posterior construirá un **sistema de notificaciones** con bandeja propia: el frontend consultará al backend las notificaciones pendientes de cada usuario, filtradas por roles y permisos (RBAC). Por eso el aviso de esta spec se modela como un evento de notificación dirigido por permiso, para que ese sistema lo recoja sin rediseñar nada.
- La plantilla es un archivo de Excel (.xlsx). Otros formatos (CSV) no se aceptan.
- La validación de la plantilla es inmediata, no en segundo plano. El tamaño de una matriz por descargue (decenas a pocos cientos de filas) no lo justifica, a diferencia de las cargas masivas de las specs 001 y 018.
- Los descargues cerrados **antes** de esta funcionalidad se pueden distribuir igual si cumplen FR-002. Los que no tienen Subgestor se distribuyen automáticamente al desplegar, o la primera vez que se consultan (lo define el plan).
- La conciliación masiva (CU-074), los certificados, la previsualización de certificados y el trabajo offline quedan **fuera** de esta spec.
