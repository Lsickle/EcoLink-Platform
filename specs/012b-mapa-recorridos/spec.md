# Feature Specification: Programación de recorridos, segunda entrega: mapa, coordenadas, km reales y "Sugerir orden"

**Feature Branch**: `012b-mapa-recorridos` (se trabaja sobre `main`, como en las specs 004–012)

**Created**: 2026-11-09

**Status**: Draft

**Input**: User description: "Programación de recorridos, segunda entrega (spec 012b): mapa del recorrido, coordenadas de las sedes, km reales por carretera y 'Sugerir orden'", con las decisiones del usuario del 2026-11-09.

## Contexto

Estado del código al 2026-11-09, tras la spec 012 (commit c393dad):

- **Recorrido**: un vehículo con conductor y auxiliar sale de una base, hace recolecciones en orden y descarga en una o varias plantas. El editor permite reordenar las paradas (arrastre, botones y número de posición) y avisa cuando se excede la capacidad en kg y m³, sin bloquear. El tablero del día tiene un carril por vehículo.
- **Kilómetros**: hoy se escriben a mano en cada tramo y en el regreso. Si falta alguno, el total aparece como "parcial".
- **Sedes sin coordenadas**: las sedes solo tienen dirección, municipio y localidad, así que no hay mapa, ni distancias reales, ni forma de optimizar el orden.
- **Quién ve qué**:
  - Programa el Gestor en el flujo directo y el Subgestor en la cadena y en la delegada.
  - El Gestor de la cadena ve el recorrido en solo lectura, filtrado a sus recolecciones y plantas.
  - El Generador no ve la planta en la cadena ni en la delegada (D9/D10).
- **Pantallas viejas**: el Calendario, el Tablero de Despacho y el mapa por localidad conviven con el planificador (FR-033 de la 012).

## Decisiones del usuario (2026-11-09)

1. **Servicios gratuitos detrás de adaptadores intercambiables**: no hay presupuesto ni tarjeta para pruebas. Esta entrega usa servicios externos gratuitos, y cambiar de proveedor en producción no debe obligar a rehacer pantallas ni datos.
   - **Mapa**: teselas de OpenFreeMap. No pide clave y admite uso comercial, pero no tiene garantía de servicio.
   - **Sugerencia de coordenadas**: un buscador público de direcciones con límite de 1 consulta por segundo, apto solo para bajo volumen.
   - **Km reales y optimización**: openrouteservice con clave gratuita y perfil de camión. La matriz de distancias admite hasta 50×50 y la optimización hasta 50 paradas y 3 vehículos por consulta.
   - **La clave**: la registra el usuario y va en la configuración del servidor, nunca en el navegador.
   - **Proveedor de producción**: se decide más adelante entre Mapbox con motor propio, Google o OpenStreetMap autoalojado.
2. **Coordenadas de las sedes**:
   - El sistema sugiere el punto a partir de la dirección y el usuario lo confirma o lo mueve en el mapa. La coordenada válida es la confirmada.
   - Las sedes existentes reciben la sugerencia en lote, respetando el límite del servicio, y quedan "por confirmar".
   - Una sede sin coordenada confirmada no impide programar. Sí queda fuera de los km reales y de la optimización, y el sistema lo indica.
3. **"Sugerir orden"**:
   - Propone el orden que minimiza los km, respetando las ventanas de recogida y la capacidad en kg y m³ del vehículo, con los descargues en las plantas asignadas.
   - Es una propuesta: el usuario la acepta o la descarta, y después puede seguir reordenando a mano.
   - Con más de 50 paradas, o si el servicio no está disponible, el sistema avisa y no la aplica.
4. **Km reales**:
   - Se calculan, con perfil de camión, los km y la duración de cada tramo y del regreso, al guardar, al confirmar o cuando el usuario lo pida.
   - El usuario puede seguir corrigiéndolos a mano, y cada tramo indica si su km es calculado o manual.
5. **Mapa**:
   - En el editor del recorrido: la base, las paradas numeradas en orden, la línea del recorrido y las plantas.
   - En el panel de pendientes: las solicitudes en el mapa y selección en lote por zona.
   - La vista de solo lectura del Gestor de la cadena muestra en el mapa solo lo que hoy ve en la lista.
6. **Degradación**: si un servicio externo falla o no responde, el planificador sigue funcionando sin mapa, sin km calculados o sin optimización, según lo que falle, y lo avisa con claridad.
7. **Se conserva todo lo de la 012**: las reglas, los permisos, la máscara y las pantallas viejas.

## User Scenarios & Testing *(mandatory)*

### User Story 1 - Confirmar la ubicación de una sede (Priority: P1)

Al crear o editar una sede, el sistema sugiere un punto en el mapa a partir de la dirección y el municipio. El usuario lo confirma o arrastra el marcador al lugar correcto y guarda. Desde ese momento la sede tiene una coordenada confirmada.

**Why this priority**: sin coordenadas no hay mapa, km reales ni optimización. Todo lo demás depende de esto.

**Independent Test**: crear una sede con una dirección de Bogotá, ver el punto sugerido, moverlo, guardar y comprobar que queda como "confirmada" con el punto movido.

**Acceptance Scenarios**:

1. **Given** una sede con dirección y municipio, **When** el usuario abre su ubicación, **Then** ve un punto sugerido y el estado "por confirmar".
2. **Given** el punto sugerido, **When** el usuario lo mueve y confirma, **Then** se guarda el punto movido como coordenada confirmada, con quién y cuándo lo confirmó.
3. **Given** una dirección que el buscador no encuentra, **When** el usuario abre la ubicación, **Then** ve el mapa centrado en el municipio y puede marcar el punto a mano.
4. **Given** una sede confirmada, **When** alguien cambia su dirección, **Then** la coordenada vuelve a "por confirmar" con una nueva sugerencia, y la anterior se conserva hasta que se confirme otra.

---

### User Story 2 - Km reales por carretera (Priority: P1)

Al guardar o confirmar un recorrido, o con el botón "Calcular km", el sistema calcula los km y la duración por carretera, con perfil de camión, de cada tramo y del regreso a la base. El usuario ve el total y puede corregir un tramo a mano.

**Why this priority**: es el dato operativo que hoy se escribe a mano, y alimenta costos y reportes.

**Independent Test**: un recorrido con base, 3 recolecciones y 1 descargue, todos con coordenadas confirmadas. Al guardar, cada tramo muestra sus km "calculados" y el total deja de ser "parcial".

**Acceptance Scenarios**:

1. **Given** paradas con coordenadas confirmadas, **When** se guarda el recorrido, **Then** cada tramo y el regreso muestran km y duración calculados.
2. **Given** un tramo calculado, **When** el usuario escribe otro valor, **Then** ese tramo queda "manual" y un recálculo posterior no lo pisa salvo que el usuario lo pida.
3. **Given** una parada sin coordenada confirmada, **When** se calculan los km, **Then** los tramos que la tocan quedan sin calcular, el total se marca "parcial" y se indica qué sede falta confirmar.
4. **Given** el servicio de rutas no disponible, **When** se guarda, **Then** el recorrido se guarda igual, los km existentes no cambian y aparece un aviso.
5. **Given** que se reordenan las paradas, **When** se guarda, **Then** los tramos calculados se recalculan para el nuevo orden y los manuales se conservan.

---

### User Story 3 - Mapa del recorrido en el editor (Priority: P1)

El editor muestra un mapa con la base, las paradas numeradas en el orden actual, con un color o ícono por tipo (recolección o descargue), las plantas y la línea del recorrido. Al reordenar la lista, el mapa se actualiza; al hacer clic en un marcador, se resalta la parada en la lista.

**Why this priority**: armar recorridos de decenas de paradas sin ver dónde quedan es la principal dificultad de la 012.

**Independent Test**: abrir un recorrido con 5 paradas confirmadas, ver los 5 marcadores numerados y la línea; mover la parada 2 a la posición 4 y ver la numeración y la línea actualizadas.

**Acceptance Scenarios**:

1. **Given** un recorrido con paradas confirmadas, **When** se abre el editor, **Then** el mapa muestra la base, las paradas numeradas, las plantas y la línea.
2. **Given** paradas sin coordenada, **When** se abre el editor, **Then** no aparecen en el mapa y la lista las marca "sin ubicación".
3. **Given** el mapa, **When** el usuario hace clic en un marcador, **Then** la parada correspondiente se resalta en la lista, y al revés.
4. **Given** que el servicio de mapas no responde, **When** se abre el editor, **Then** la lista funciona igual y en el lugar del mapa aparece un aviso.

---

### User Story 4 - "Sugerir orden" (Priority: P2)

En un recorrido en Borrador o Confirmado, el usuario pulsa "Sugerir orden". El sistema propone un orden que minimiza los km, respetando las ventanas de recogida, la capacidad en kg y m³ y los descargues asignados. El usuario ve la propuesta, con los km antes y después y los avisos, y la acepta o la descarta.

**Why this priority**: ahorra tiempo y km, pero el recorrido ya se puede armar a mano sin esto.

**Independent Test**: un recorrido de 8 paradas desordenadas, todas confirmadas, y una planta. "Sugerir orden" propone un orden con menos km; al aceptar, la lista queda en ese orden y se puede seguir moviendo a mano.

**Acceptance Scenarios**:

1. **Given** un recorrido con paradas confirmadas, **When** el usuario pide "Sugerir orden", **Then** ve la propuesta con el total de km actual, el propuesto y la diferencia, sin que se aplique todavía.
2. **Given** la propuesta, **When** el usuario la acepta, **Then** las paradas toman ese orden, los km se recalculan y el recorrido queda listo para guardar.
3. **Given** la propuesta, **When** el usuario la descarta, **Then** el orden no cambia.
4. **Given** ventanas o capacidad que no se pueden cumplir todas, **When** se pide la sugerencia, **Then** la propuesta indica qué paradas no cumplen y por qué, y aun así se puede aceptar.
5. **Given** más de 50 paradas, paradas sin coordenada o el servicio no disponible, **When** se pide la sugerencia, **Then** el sistema avisa la causa y no propone nada. Las paradas sin coordenada se pueden excluir de la propuesta y quedan al final, marcadas.
6. **Given** un servicio exclusivo, **When** se pide la sugerencia, **Then** el sistema avisa que no aplica, porque su orden es fijo.

---

### User Story 5 - Pendientes en el mapa y selección por zona (Priority: P2)

En el panel de pendientes, el usuario cambia a la vista de mapa, ve las solicitudes por programar como puntos y selecciona varias dibujando un área o con clic. Luego las agrega a un recorrido nuevo o a uno existente, como ya se hace desde la lista.

**Why this priority**: acelera armar recorridos por zona. La 012 ya permite filtrar por localidad, así que no es imprescindible.

**Independent Test**: con 10 pendientes en dos zonas, seleccionar las 6 de una zona con el área y agregarlas a un recorrido nuevo.

**Acceptance Scenarios**:

1. **Given** pendientes con sede confirmada, **When** se abre la vista de mapa, **Then** cada una aparece como un punto. Las sin ubicación se listan aparte.
2. **Given** el mapa, **When** el usuario dibuja un área, **Then** quedan seleccionadas las pendientes que caen dentro, y puede agregarlas a un recorrido.
3. **Given** los filtros de departamento, municipio y localidad, **When** se aplican, **Then** el mapa muestra solo lo filtrado.

---

### User Story 6 - Sedes por confirmar (Priority: P2)

Las sedes existentes reciben una sugerencia de ubicación en lote. Un listado muestra qué sedes están por confirmar, para que cada organización las revise. El planificador indica qué paradas tienen la sede sin confirmar.

**Why this priority**: sin esto, las sedes que ya existen no aparecen nunca en el mapa ni en los km.

**Independent Test**: lanzar la sugerencia en lote sobre 20 sedes, ver que quedan "por confirmar" con su punto sugerido, y confirmar 3 desde el listado.

**Acceptance Scenarios**:

1. **Given** sedes sin coordenada, **When** se lanza la sugerencia en lote, **Then** cada sede recibe un punto sugerido, o "sin resultado", sin superar el límite del servicio. El proceso puede tardar y avanza en segundo plano.
2. **Given** sedes por confirmar, **When** el usuario autorizado abre el listado, **Then** ve las de su organización con el punto sugerido y puede confirmarlas o corregirlas una a una.
3. **Given** una sugerencia en lote, **When** se completa, **Then** ninguna sede queda "confirmada" sin que una persona lo haya hecho.

---

### Edge Cases

- **Dirección ambigua** (varias coincidencias): se muestra la mejor y el usuario puede elegir otra o mover el punto.
- **Punto fuera de Colombia o lejos del municipio** de la sede: se advierte antes de confirmar.
- **Dos sedes en el mismo punto**: se permite; en el mapa se muestran juntas.
- **Recorrido con planta sin coordenada**: los tramos hacia esa planta quedan sin calcular y "Sugerir orden" la deja en su posición.
- **Cuota diaria del servicio gratuito agotada**: igual que "servicio no disponible"; el aviso dice que se intente más tarde.
- **Respuesta lenta**: el cálculo de km y la sugerencia no deben bloquear el guardado; si tardan, el recorrido se guarda y los km llegan después o quedan pendientes.
- **Recorrido En ruta o Finalizado**: no se ofrece "Sugerir orden". Los km se pueden recalcular solo si el recorrido no está Finalizado.
- **Cambio de proveedor**: las coordenadas confirmadas se conservan y los km ya guardados no cambian.
- **Gestor de la cadena y Generador**: nunca ven en un mapa sedes, paradas ni líneas que no ven hoy en las listas.

## Requirements *(mandatory)*

### Functional Requirements

**Coordenadas de sedes**

- **FR-001**: Cada sede MUST poder tener una coordenada con estado "sin ubicación", "por confirmar" (sugerida) o "confirmada". Se registra quién la confirmó y cuándo.
- **FR-002**: El sistema MUST sugerir un punto a partir de la dirección, el municipio y el departamento de la sede. El usuario MUST poder confirmarlo, moverlo en el mapa o marcarlo a mano.
- **FR-003**: Solo una coordenada confirmada cuenta para km y optimización. Una sugerida se muestra como tal.
- **FR-004**: Cambiar la dirección o el municipio de una sede confirmada MUST devolverla a "por confirmar" con una nueva sugerencia.
- **FR-005**: El sistema MUST poder sugerir en lote las coordenadas de las sedes existentes, en segundo plano y respetando el límite de consultas del servicio. Nunca MUST confirmarlas sin una persona.
- **FR-006** *(decisión del usuario, 2026-11-09)*: Pueden confirmar la ubicación de una sede:
  - la organización dueña de la sede;
  - si la sede es de un Generador, también la organización a la que le toca programar sus recolecciones (FR-013 de la 012): el Gestor en el flujo directo y el Subgestor en la cadena y la delegada. Lo pueden hacer Administrador y Logística, y solo para sedes con solicitudes que esa organización pueda programar.

  Queda registrado quién confirmó y de qué organización. El Generador MUST poder ver y corregir después la ubicación de su sede, y su corrección prevalece. Nadie de la organización que programa puede cambiar la dirección ni ningún otro dato de la sede.
- **FR-007**: El sistema MUST advertir antes de confirmar un punto fuera de Colombia o a más de 50 km del municipio de la sede.

**Km reales**

- **FR-008**: El sistema MUST calcular los km y la duración por carretera, con perfil de camión, de cada tramo del recorrido (base → primera parada → … → última parada) y del regreso a la base, cuando ambos extremos del tramo tienen coordenada confirmada.
- **FR-009**: El cálculo MUST hacerse al guardar y al confirmar, y cuando el usuario lo pida con "Calcular km". Si el servicio no responde, el guardado MUST completarse igual.
- **FR-010**: Cada tramo MUST indicar si su km es calculado o manual. Un km escrito a mano MUST conservarse en los recálculos, salvo que el usuario pida recalcular ese tramo.
- **FR-011**: El total MUST marcarse "parcial" si falta el km de algún tramo, incluido el regreso cuando la base tiene coordenada. MUST indicar qué sede falta confirmar.

**Mapa**

- **FR-012**: El editor del recorrido MUST mostrar un mapa con la base, las paradas numeradas en orden, distintas por tipo, las plantas y la línea del recorrido, sincronizado con la lista: reordenar actualiza el mapa, y hacer clic en un marcador resalta la parada.
- **FR-013**: El panel de pendientes MUST ofrecer una vista de mapa con selección por área y por clic, que respete los filtros existentes, y permitir agregar lo seleccionado a un recorrido nuevo o existente.
- **FR-014**: La vista de solo lectura del Gestor de la cadena MUST mostrar en el mapa solo sus recolecciones y sus plantas, como hoy en la lista. El Generador no tiene mapa del recorrido en esta entrega.
- **FR-015**: Si el servicio de mapas no responde, la pantalla MUST funcionar sin mapa y mostrar un aviso.

**Sugerir orden**

- **FR-016**: En un recorrido en Borrador o Confirmado, "Sugerir orden" MUST proponer un orden que minimice los km, respetando las ventanas de recogida, la capacidad en kg y m³ del vehículo, y que cada recolección se descargue en su planta asignada después de recogerse.
- **FR-017**: La propuesta MUST mostrarse antes de aplicarse, con los km actuales, los propuestos y la diferencia, y las paradas que no cumplen una ventana o la capacidad. El usuario MUST poder aceptarla o descartarla. Una vez aceptada, MUST poder seguir reordenando a mano.
- **FR-018**: Con más de 50 paradas, con un servicio exclusivo o si el servicio no está disponible, el sistema MUST avisar la causa y no proponer. Las paradas sin coordenada confirmada MUST excluirse de la propuesta y quedar al final, marcadas.
- **FR-019**: Aceptar una propuesta en un recorrido Confirmado MUST tratarse como reprogramar, con los mismos avisos y efectos que en la 012 (FR-023).

**Proveedores y degradación**

- **FR-020**: El mapa, la sugerencia de coordenadas, los km y la optimización MUST poder cambiar de proveedor sin cambiar las pantallas ni los datos guardados.
- **FR-021**: Las claves de los servicios externos MUST guardarse solo en la configuración del servidor y nunca enviarse al navegador. Las consultas de km y optimización MUST hacerse desde el servidor.
- **FR-022**: Si un servicio externo falla, agota su cuota o tarda demasiado, el planificador MUST seguir permitiendo armar, guardar, confirmar y ejecutar recorridos, con un aviso que diga qué no está disponible.
- **FR-023**: Se MUST respetar la atribución y las condiciones de uso de cada servicio, como el aviso de OpenStreetMap en el mapa y el límite de consultas del buscador de direcciones.

**Aislamiento**

- **FR-024**: Las reglas de visibilidad de la 012 (FR-015 a FR-018a, D9/D10) MUST aplicarse igual a los mapas, a las coordenadas que se envían al navegador y a la sugerencia de orden.
- **FR-025**: A los servicios externos MUST enviarse solo direcciones de sedes o coordenadas, nunca nombres de organizaciones, de personas ni datos de los residuos.

### Key Entities

- **Ubicación de la sede**: latitud, longitud, estado (sin ubicación / por confirmar / confirmada), origen (sugerida o marcada a mano), quién la confirmó y cuándo, fecha de la última sugerencia.
- **Tramo del recorrido**, en cada parada y en el regreso: km, duración estimada y origen del km (calculado o manual).
- **Propuesta de orden**: no se guarda. Es el resultado temporal de "Sugerir orden": orden propuesto, km antes y después, y paradas que no cumplen.

## Success Criteria *(mandatory)*

### Measurable Outcomes

- **SC-001**: Confirmar la ubicación de una sede con dirección urbana toma menos de 30 segundos.
- **SC-002**: En un recorrido de 20 paradas con sedes confirmadas, los km de todos los tramos aparecen en menos de 10 segundos después de guardar.
- **SC-003**: "Sugerir orden" responde en menos de 15 segundos para 50 paradas. En recorridos de prueba armados a propósito en desorden, la propuesta reduce los km.
- **SC-004**: Con todos los servicios externos caídos, se puede armar, guardar, confirmar y ejecutar un recorrido completo (verificado en pruebas).
- **SC-005**: Ningún Gestor de la cadena ni ningún Generador ve en un mapa una sede o parada que no ve hoy en las listas (verificado en pruebas de aislamiento).
- **SC-006**: Ninguna sede queda "confirmada" sin la acción de una persona.
- **SC-007**: Cambiar de proveedor de mapas o de rutas no exige cambios en las pantallas ni en los datos guardados (verificado al menos con un proveedor de prueba simulado).

## Assumptions

- **Límite de paradas**: la optimización gratuita admite hasta 50 paradas por consulta. Con más, no se sugiere orden en esta entrega. El proveedor de producción deberá cubrir hasta 150.
- **Ventanas de recogida**: son las franjas por parada que ya existen en la 012. Una parada sin franja no tiene restricción horaria.
- **Duración de cada parada**: para la optimización se asume un tiempo fijo de atención por parada (por ejemplo, 20 minutos), ajustable en la configuración.
- **Regreso**: el recorrido vuelve a su base. El km del regreso sigue siendo opcional, como en la 012.
- **Perfil de camión**: en esta entrega se usa sin peso ni medidas del vehículo. Agregarlos queda para el proveedor de producción.
- **Sin mapa para el Generador**: el Generador sigue viendo sus recolecciones en la lista, como en la 012.
- **Privacidad**: las direcciones de sedes son datos de empresas. Aun así, solo se envía dirección, municipio y departamento al buscador, y solo coordenadas al servicio de rutas.
- **Revisión de seguridad**: la integración con servicios externos y el aislamiento en mapas pasan por `especialista-seguridad` antes de cerrar.
- **Fuera de alcance**: navegación paso a paso para el conductor (app móvil), tráfico en tiempo real, rastreo GPS del vehículo y el manifiesto de cargue (spec 013).
