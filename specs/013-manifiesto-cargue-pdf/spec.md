# Feature Specification: Manifiesto de cargue en PDF firmado por el Generador

**Feature Branch**: `013-manifiesto-cargue-pdf` (se trabaja sobre `main`, como en las specs 004–012b)

**Created**: 2026-11-10

**Status**: Draft

**Input**: User description: "Manifiesto de cargue en PDF firmado por el Generador (spec 013). Cierra el flujo de la Solicitud de Cargue (specs 011 y 012)", con las decisiones del usuario del 2026-11-10.

## Contexto

Estado verificado en el código el 2026-11-10:

- **Manifiesto de cargue**: hay uno por recolección, es decir, por cada programación que lleva los residuos de un Generador en una sede. Sus estados son Borrador → Generado → Parcialmente firmado → Firmado → En tránsito, y además Cancelado. Hoy se crea a mano desde el detalle de la programación, con las cantidades **programadas**.
- **Firma**: hoy es solo una marca de fecha. Un usuario pulsa "Firmar" en nombre del firmante, sin dibujo, documento ni otra evidencia.
- **PDF y correo**: el manifiesto tiene un espacio para el PDF que no se usa. No existe generación de PDF en el proyecto, ni correos con archivos adjuntos.
- **Cantidades reales**: la ejecución web del recorrido (spec 012) las registra al marcar "Recogido", pero no llegan al manifiesto. Además, el recorrido puede marcar "Descargado" sin manifiesto.
- **Documentación**: no define un formato oficial del PDF ni cita una norma (CU-031.10 lo marca como pendiente). Aplican:
  - casos de uso CU-031.10, CU-031.11, CU-032.3, CU-032.5, CU-032.6, CU-032.10 y CU-034.12;
  - reglas locales RN-MAN-012 a RN-MAN-022;
  - reglas globales RN-180 y RN-192 a RN-196.

## Decisiones del usuario (2026-11-10)

1. **Firma en pantalla**: se firma en la web, desde el celular o la tablet del conductor o de Logística.
   - El encargado del Generador firma con el dedo y registra su nombre y su documento. El conductor también firma.
   - De cada firma quedan: la imagen, la fecha y hora del servidor, el usuario que la registró y una huella del PDF.
   - La app móvil y el trabajo sin conexión quedan fuera de esta spec.
2. **Un manifiesto por recolección** (un Generador en una sede), no por recorrido, para que cada Generador vea solo lo suyo.
3. **Cantidades reales**: al marcar "Recogido" con las cantidades reales, el sistema genera el manifiesto con esas cantidades y se firma en ese momento. Si después se corrigen las cantidades, el manifiesto firmado se anula, se conserva y se genera uno nuevo para firmar (RN-195).
4. **Bloqueo**: una recolección se puede marcar "Recogido" sin firma, pero sus residuos no se pueden marcar "Descargado" en planta sin el manifiesto firmado (RN-193).
5. **Correo**: cuando el manifiesto queda firmado, el PDF se envía como adjunto al encargado que firmó y a Logística y Administrador del Generador. Queda registrado a quién se envió y cuándo (RN-180, RN-MAN-021).
6. **Retención**: 5 años desde la firma. Al vencer, el sistema no lo borra: lo marca como vencido para que una persona decida. Los manifiestos anulados también se conservan (RN-MAN-022).
7. **Plantilla del PDF**: propuesta estándar, ajustable cuando haya un formato oficial. Contiene:
   - encabezado EcoLink 360 con el número del manifiesto;
   - Generador y sede;
   - transportador, vehículo y conductor;
   - planta de destino, oculta en la cadena y en la delegada (D9/D10);
   - residuos con su clasificación, cantidad real y unidad;
   - fecha y hora;
   - firmas del encargado y del conductor;
   - huella del documento.

## User Scenarios & Testing *(mandatory)*

### User Story 1 - Firmar el manifiesto al recoger (Priority: P1)

En la sede del Generador, el conductor marca la recolección como "Recogido" con las cantidades reales. El sistema genera el manifiesto con esas cantidades y lo muestra en la pantalla para firmar. El encargado del Generador revisa los residuos y las cantidades, escribe o elige su nombre y documento, y firma con el dedo. Después firma el conductor. El manifiesto queda "Firmado" y su PDF incluye las dos firmas.

**Why this priority**: es el núcleo de la spec. Sin manifiesto firmado no hay transporte (RN-193).

**Independent Test**: en un recorrido En ruta, marcar una recolección "Recogido" con 120 kg. Ver el manifiesto generado con 120 kg, firmar como encargado y como conductor, y comprobar que queda "Firmado" con el PDF que trae ambas firmas y la huella.

**Acceptance Scenarios**:

1. **Given** un recorrido En ruta, **When** se marca una recolección "Recogido" con sus cantidades reales, **Then** se genera su manifiesto con esas cantidades, en estado "Generado", listo para firmar.
2. **Given** un manifiesto Generado, **When** el encargado firma en pantalla con su nombre y documento, **Then** queda "Parcialmente firmado" y se guarda la imagen de su firma, la fecha y hora del servidor y el usuario que la registró.
3. **Given** que falta la firma del conductor, **When** el conductor firma, **Then** el manifiesto queda "Firmado" y el PDF final queda guardado con su huella y ya no cambia.
4. **Given** una firma vacía (sin trazo) o sin nombre o documento, **When** se intenta guardar, **Then** el sistema la rechaza y explica qué falta.
5. **Given** un manifiesto Firmado, **When** cualquiera lo descarga después, **Then** obtiene exactamente el mismo PDF, con la misma huella.

---

### User Story 2 - Descargar en planta solo con manifiesto firmado (Priority: P1)

En la planta, Logística marca el descargue. Si alguna recolección de ese descargue no tiene manifiesto firmado, el sistema no lo permite y dice cuál falta.

**Why this priority**: "No hay transporte sin firma" (RN-193). Sin esta regla, la firma sería opcional.

**Independent Test**: un descargue con dos recolecciones, una con manifiesto firmado y otra sin firmar. "Descargado" se rechaza y señala la que falta; al firmarla, se permite.

**Acceptance Scenarios**:

1. **Given** una recolección "Recogido" sin manifiesto firmado, **When** se intenta marcar "Descargado" el descargue que la incluye, **Then** se rechaza indicando qué recolección falta firmar.
2. **Given** todas las recolecciones del descargue con manifiesto firmado, **When** se marca "Descargado", **Then** se permite, como en la spec 012.
3. **Given** una recolección marcada "No recogido", **When** se descarga, **Then** no se le exige manifiesto, porque no se transportó nada.

---

### User Story 3 - Correo con el PDF firmado (Priority: P1)

Cuando el manifiesto queda firmado, el encargado que firmó y los usuarios de Logística y Administrador del Generador reciben un correo con el PDF adjunto. En el detalle del manifiesto se ve a quién se envió y cuándo.

**Why this priority**: es la copia que la normativa espera que tenga el Generador, y deja evidencia de la entrega (RN-180).

**Independent Test**: firmar un manifiesto y ver en el buzón de pruebas el correo con el PDF adjunto. En el detalle debe aparecer la lista de destinatarios con fecha y hora.

**Acceptance Scenarios**:

1. **Given** un manifiesto que acaba de quedar Firmado, **When** se envían los correos, **Then** cada destinatario recibe uno con el PDF adjunto y los datos básicos (número, Generador, sede y fecha).
2. **Given** que el encargado no tiene correo registrado, **When** se envían los correos, **Then** se envía a los demás destinatarios y el detalle indica "sin correo" para el encargado.
3. **Given** un correo que falla al enviarse, **When** se reintenta y vuelve a fallar, **Then** el detalle lo marca como fallido y se puede reenviar a mano.
4. **Given** el detalle del manifiesto, **When** un usuario autorizado pulsa "Reenviar", **Then** se vuelve a enviar y queda registrado.

---

### User Story 4 - Corregir cantidades después de firmar (Priority: P2)

Después de firmado, Logística detecta un error en una cantidad real y la corrige en la recolección. El manifiesto firmado queda "Anulado", con la causa, y se conserva. El sistema genera un manifiesto nuevo con las cantidades corregidas, que hay que volver a firmar.

**Why this priority**: modificar un documento firmado lo invalida (RN-195). Es poco frecuente, pero tiene que ser seguro.

**Independent Test**: firmar un manifiesto con 120 kg y corregir a 115 kg. El primero queda "Anulado" con su PDF intacto, y aparece otro "Generado" con 115 kg.

**Acceptance Scenarios**:

1. **Given** un manifiesto Firmado, **When** se corrigen las cantidades reales de su recolección, **Then** el sistema pide confirmación y explica que el manifiesto se anulará y habrá que firmar uno nuevo.
2. **Given** la confirmación, **When** se guarda la corrección, **Then** el manifiesto anterior queda "Anulado" con motivo, fecha y usuario, conserva su PDF, y se genera uno nuevo en "Generado".
3. **Given** el manifiesto nuevo sin firmar, **When** se intenta descargar en planta, **Then** se aplica el bloqueo de la US2.
4. **Given** un manifiesto anulado, **When** se consulta, **Then** se ve con su PDF original, marcado "Anulado", y con un enlace al que lo reemplazó.

---

### User Story 5 - Consultar y descargar el manifiesto (Priority: P2)

Desde el detalle de la recolección, del recorrido o de la lista de manifiestos, quien puede verlo abre el manifiesto, ve su estado, sus firmas y su historial de envíos, y descarga el PDF.

**Why this priority**: es la consulta del día a día y la evidencia ante una auditoría (CU-034.12).

**Independent Test**: como Generador, abrir el manifiesto de su recolección y descargar el PDF. Como Generador de otra sede del mismo recorrido, comprobar que no puede verlo.

**Acceptance Scenarios**:

1. **Given** un manifiesto, **When** lo abre un usuario autorizado, **Then** ve el estado, los residuos, las cantidades, las firmas con su fecha, los envíos y el botón para descargar el PDF.
2. **Given** un Generador, **When** abre la lista de manifiestos, **Then** ve solo los de sus recolecciones.
3. **Given** un Generador de la cadena o de la delegada, **When** abre su manifiesto o su PDF, **Then** no ve el nombre ni la dirección de la planta (D9/D10).
4. **Given** otro Generador del mismo recorrido, **When** intenta abrir un manifiesto ajeno, **Then** no tiene acceso.

---

### User Story 6 - Vencimiento de la conservación (Priority: P3)

Cada manifiesto tiene una fecha de conservación: 5 años desde la firma. Al pasar esa fecha, el manifiesto aparece como "Conservación vencida", pero no se borra. Un usuario de EcoLink puede listar los vencidos para decidir qué hacer con ellos.

**Why this priority**: es una obligación de largo plazo que no afecta la operación diaria.

**Independent Test**: un manifiesto con fecha de firma de hace más de 5 años debe aparecer como vencido y seguir siendo descargable.

**Acceptance Scenarios**:

1. **Given** un manifiesto firmado, **When** se consulta, **Then** muestra su fecha de fin de conservación, la de firma más 5 años.
2. **Given** que esa fecha ya pasó, **When** se consulta, **Then** aparece "Conservación vencida" y el PDF sigue disponible.
3. **Given** el listado de manifiestos vencidos, **When** lo abre el personal de EcoLink, **Then** ve todos los vencidos sin que nada se haya borrado.

---

### Edge Cases

- **Recolección parcial**: si solo se recoge una parte de los residuos, el manifiesto lleva solo lo recogido, con sus cantidades reales.
- **Un residuo con cantidad real 0**: no aparece en el manifiesto. Si ningún residuo tiene cantidad, la recolección es "No recogido" y no tiene manifiesto.
- **Se cancela el recorrido con manifiestos firmados**: los manifiestos quedan anulados y se conservan.
- **Firma interrumpida**: si se cierra la pantalla después de la firma del encargado, el manifiesto queda "Parcialmente firmado" y se puede retomar para la firma del conductor.
- **Encargado no registrado como contacto del Generador**: ver FR-006.
- **Programaciones sin recorrido**, del flujo viejo: conservan la creación manual del manifiesto que existe hoy, ahora con PDF y firma en pantalla (FR-033 de la 012).
- **El conductor no es usuario del sistema**: la firma del conductor la registra en pantalla el usuario de Logística o el propio conductor, y queda anotado quién la registró.
- **El encargado no está en la sede**: un usuario del Generador con permiso de firmar firma como encargado desde su cuenta (firma remota, FR-020); después el conductor firma en sitio.
- **Dos personas firmando el mismo manifiesto al mismo tiempo**: la segunda recibe un aviso de que el manifiesto cambió.

## Requirements *(mandatory)*

### Functional Requirements

**Generación**

- **FR-001**: Al marcar una recolección de un recorrido como "Recogido", el sistema MUST generar su manifiesto de cargue con las cantidades reales de cada residuo recogido.
- **FR-002**: El manifiesto MUST ser uno por recolección (un Generador en una sede) y MUST contener solo los residuos de esa recolección.
- **FR-003**: Las programaciones sin recorrido MUST conservar la creación manual de hoy, ahora con las mismas reglas de PDF, firma y correo.

**Firma**

- **FR-004**: El manifiesto MUST poder firmarse en la pantalla de un navegador, tanto en celular como en tablet o computador. La firma se dibuja a mano.
- **FR-005**: El manifiesto necesita dos firmas, en este orden: primero el encargado del Generador y después el conductor.
- **FR-006**: De cada firma MUST quedar registrado:
  - la imagen del trazo;
  - el nombre y el documento de identidad de quien firma;
  - la fecha y hora del servidor;
  - el usuario que la registró.

  *(Decisión del usuario, 2026-11-10)* El encargado se elige de los contactos registrados del Generador. Si quien está en la sede no está registrado, se escriben su nombre y documento en ese momento, y la firma queda marcada como "no registrado como contacto". En ese caso no se crea un contacto nuevo.
- **FR-007**: El sistema MUST rechazar una firma sin trazo, sin nombre o sin documento.
- **FR-008**: Al completar las dos firmas, el sistema MUST producir el PDF final con las firmas y calcular su huella. Ese PDF MUST ser inmutable (RN-MAN-019).

**Contenido del PDF**

- **FR-009**: El PDF MUST contener:
  - el encabezado EcoLink 360 y el número del manifiesto;
  - el Generador y la sede de recolección;
  - el transportador, el vehículo (placa) y el conductor;
  - la planta de destino, salvo en la cadena y la delegada (FR-018);
  - cada residuo con su clasificación (corriente y peligrosidad cuando aplique), su cantidad real y su unidad;
  - la fecha y hora de la recolección;
  - las dos firmas con nombre, documento, fecha y hora;
  - la huella del documento.
- **FR-010**: La plantilla MUST poder cambiarse más adelante sin cambiar los datos ya guardados. Los PDF ya firmados no se regeneran.

**Corrección y anulación**

- **FR-011**: Corregir las cantidades reales de una recolección con manifiesto Firmado MUST anular ese manifiesto, que se conserva con su PDF, motivo, fecha y usuario, y MUST generar uno nuevo para firmar (RN-195). Antes de anular, el sistema MUST pedir confirmación.
- **FR-012**: Cancelar un recorrido o una recolección que tiene manifiestos MUST anularlos y conservarlos (RN-MAN-022, RN-196).
- **FR-013**: Un manifiesto anulado MUST mostrar el manifiesto que lo reemplazó, si existe.

**Bloqueo**

- **FR-014**: Un descargue MUST NOT poder marcarse "Descargado" mientras alguna de sus recolecciones "Recogido" no tenga su manifiesto Firmado (RN-193). El aviso MUST indicar qué recolecciones faltan.
- **FR-015**: Marcar "Recogido" MUST seguir siendo posible sin firma.

**Envío por correo**

- **FR-016**: Al quedar Firmado, el sistema MUST enviar el PDF adjunto al encargado que firmó, si tiene correo, y a los usuarios activos de Logística y Administrador del Generador.
- **FR-017**: El sistema MUST registrar cada envío: destinatario, fecha y hora, y resultado (enviado, fallido o sin correo). Un usuario autorizado MUST poder reenviarlo (RN-180, RN-MAN-021).

**Acceso**

- **FR-018**: El Generador MUST ver solo los manifiestos de sus recolecciones. En la cadena y la delegada, el PDF y la pantalla del Generador MUST NOT mostrar el nombre ni la dirección de la planta (D9/D10).
- **FR-019**: Pueden ver un manifiesto y su PDF:
  - el transportador, que es la organización que programa;
  - el Generador dueño de la recolección;
  - la planta receptora de su descargue;
  - el personal de EcoLink.

  El Gestor de la cadena solo lo ve si la 012 ya le permite ver esa recolección. Ningún otro Generador puede verlo.
- **FR-020**: Registrar las firmas MUST estar permitido así:
  - **en sitio**: los usuarios de la organización que programa que pueden ejecutar el recorrido (Logística y Administrador, como en la 012) registran la firma del encargado y la del conductor;
  - **remota**: un usuario del Generador con permiso de firmar MAY firmar como encargado desde su propia cuenta, con el mismo pad (trazo, nombre y documento). El nombre y el documento vienen precargados con la persona del usuario y puede ajustarlos. La firma MUST quedar marcada como remota, con el usuario que la registró;
  - el **conductor** firma solo en sitio, registrado por el transportador. un usuario del Generador MUST NOT poder registrar la firma del conductor;
  - el orden (encargado y después conductor) y el control de concurrencia no cambian.

  *(Decisión del usuario, 2026-11-10, P9 del plan)* Se mantiene la firma remota del Generador además de la firma en sitio.

**Conservación**

- **FR-021**: Cada manifiesto firmado MUST tener una fecha de fin de conservación igual a la fecha de firma más 5 años. Al pasar esa fecha MUST mostrarse como "Conservación vencida" y MUST NOT borrarse automáticamente.
- **FR-022**: El personal de EcoLink MUST poder listar los manifiestos con conservación vencida.

### Key Entities

- **Manifiesto de cargue**: número, recolección, Generador, sede, transportador, vehículo, conductor, estado, fecha de generación, PDF final y su huella, fin de conservación, motivo y fecha de anulación, y el manifiesto que lo reemplaza.
- **Línea del manifiesto**: residuo, clasificación, cantidad real y unidad.
- **Firma**: manifiesto, rol (encargado del Generador o conductor), nombre, documento, imagen del trazo, fecha y hora del servidor, usuario que la registró y modo (en sitio o remota).
- **Envío**: manifiesto, destinatario, fecha y hora, resultado y, si fue un reenvío, quién lo pidió.

## Success Criteria *(mandatory)*

### Measurable Outcomes

- **SC-001**: Desde que se marca "Recogido" hasta tener el manifiesto con las dos firmas pasan menos de 2 minutos en un celular.
- **SC-002**: El 100 % de los descargues marcados "Descargado" tienen todas sus recolecciones con manifiesto firmado (verificado en pruebas).
- **SC-003**: El 100 % de los manifiestos firmados tienen su PDF guardado con huella. Al descargar el mismo manifiesto dos veces, la huella es idéntica.
- **SC-004**: El correo con el PDF llega a los destinatarios en menos de 5 minutos después de la firma, y cada envío queda registrado.
- **SC-005**: Ningún Generador puede ver ni descargar el manifiesto de otro Generador. En la cadena y la delegada, ningún PDF ni pantalla del Generador muestra la planta (verificado en pruebas de aislamiento).
- **SC-006**: Ningún manifiesto, ni firmado ni anulado, se borra automáticamente.

## Assumptions

- **Formato oficial**: no está definido en la documentación ni se cita una norma. La plantilla estándar se ajustará cuando haya un formato oficial (decisión 7).
- **Retención de 5 años**: la eligió el usuario. Se recomienda confirmarla con el área legal. Resuelve RTX-003 solo para los manifiestos de cargue.
- **Firma electrónica simple**: el trazo, la identidad declarada, la hora del servidor y la huella del PDF sirven como evidencia. No es firma digital certificada.
- **Número del manifiesto** *(decisión del usuario, 2026-11-10, P5 del plan)*: consecutivo `MAN-{año}-{000123}` por organización transportadora y por año, sin choques entre transacciones concurrentes. El año es el de la generación del número en la zona horaria de la organización, y el contador se reinicia cada año. Es único por organización, no global (D-MAN-03). Un reemplazo por corrección toma un número nuevo y queda enlazado al anterior. Los manifiestos que ya existen conservan su número.
- **El conductor firma con su nombre y documento**, tomados de su ficha de personal de transporte. Solo se pide el trazo.
- **"Recogido" con cantidades reales** sigue siendo la acción de la spec 012. Esta spec solo le agrega la generación del manifiesto.
- **Dependencia nueva**: generar PDF requiere una librería nueva, que se elige en el plan y que el usuario debe aprobar.
- **Fuera de alcance**: la app móvil, el trabajo sin conexión, la firma del Generador en el manifiesto de descargue (CU-072.3) y la firma digital certificada.
