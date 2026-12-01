# Feature Specification: Certificado en PDF — tres firmas, sin vigencia, transportador y logo del gestor

**Feature Branch**: `main` (sin rama propia)

**Created**: 2026-11-29

**Status**: Draft

**Input**: User description: "Correcciones al certificado en PDF: requiere firma de Operaciones, Dirección de planta y Logística del gestor; el PDF no debe contener vigencia, corriente, peligrosidad ni método de disposición final; sí debe contener los datos del transportador (gestor, generador o Subgestor según aplique); el logo debe ser el del gestor, combinado con EcoLink."

## Contexto

El certificado de tratamiento y disposición final (spec 021, con la emisión desde lo tratado de la spec 028) se emite hoy con **una** firma de Operaciones, Técnico ambiental o Administrador del gestor, vence a los 5 años, y su PDF muestra corriente RESPEL, peligrosidad y método de disposición final por residuo, con el logo de EcoLink. El formato que usa el gestor pide otra cosa: tres firmas, sin vigencia ni clasificación RESPEL, con el transportador y con su propio logo.

## Clarifications

### Session 2026-11-29

1. Q: ¿Quién firma? → A: **Tres casillas de firma del gestor**: Operaciones, Dirección de planta y Logística. Cada casilla tiene su **permiso propio** (firmar como Operaciones, firmar como Dirección de planta, firmar como Logística). Se crea el rol de sistema **Dirección de planta**.
2. Q: ¿Cuántas firmas se exigen? → A: **Las tres**. Mientras falten, el certificado sigue en borrador mostrando cuáles faltan; se emite (número, PDF, QR) al completar la última.
3. Q: ¿La misma persona puede firmar varias casillas? → A: **Sí**, si tiene los permisos de esas casillas.
4. Q: ¿A quién se dan los permisos por defecto? → A: **Uno a uno** (Operaciones → firmar como Operaciones; Dirección de planta → firmar como Dirección de planta; Logística → firmar como Logística) **y además el Administrador** recibe los tres. El Técnico ambiental deja de firmar. Cada organización puede reasignarlos en Roles y permisos.
5. Q: ¿Qué se quita del PDF? → A: Vigencia, corriente RESPEL, peligrosidad y método de disposición final (el tratamiento ya va en su columna).
6. Q: ¿La vigencia se quita solo del PDF? → A: **Se elimina del todo**: los certificados no vencen y no existe el estado "Vencido" (en la bandeja, la verificación pública ni la revocación). Se mantiene la conservación mínima de 5 años del archivo.
7. Q: ¿Qué datos del transportador? → A: **Razón social y NIT** de la organización que transportó (el gestor si recogió, el generador en autotransporte o el Subgestor) y la **placa del vehículo** de cada recorrido que llevó residuos del certificado.
8. Q: ¿Qué logo? → A: **El del gestor** como principal; **EcoLink pequeño** ("Emitido a través de EcoLink"). Si el gestor no tiene logo, su razón social en texto.
9. Q: ¿Cómo se acomoda el contenido? → A: **Aprovechando el ancho**: los datos de cabecera (gestor; generador y sede; solicitud; transportador; número, emisión y QR) en una grilla compacta de dos o tres columnas; la tabla de residuos a todo el ancho y las tres firmas lado a lado en una fila. La página puede ir en horizontal.
10. Q: ¿La fecha de emisión lleva hora? → A: **Sí**: `dd/mm/aaaa hh:mm` en hora de Colombia (America/Bogota), en el PDF y en la verificación pública.
11. Q: ¿El motor de workflow restringe quién emite? → A: **No**: la transición Borrador → Emitido no exige roles; cada casilla la firma quien tiene su permiso ("cada firma corresponde a un permiso"). Si una organización reasigna un permiso de firma a otro rol, ese rol firma.
12. Q: ¿Quién responde una corrección pedida por el Subgestor? → A: **Quien pueda firmar**: alguno de los tres permisos de firma, del gestor emisor activo (sin exigir gestionar certificados ni roles del motor).
13. Q: ¿Qué más ve Dirección de planta? → A: **Solo lectura** de tratamientos y pendientes, recepciones en planta (nuevo permiso de lectura de recepciones; pesar sigue siendo de quien pesa) e inventario de almacenamiento (con las sedes); nada de escritura.
14. Q: ¿Qué pasa si cambian las fechas o el método del tratamiento después de firmar? → A: **Hay que volver a firmar.** La huella de cada firma incluye el resumen de tratamiento que ve el firmante (`treated_from`, `treated_until` y los métodos de cada residuo, tal como los calcularía la asignación en ese momento). Al emitir en la última firma, si lo asignado difiere de lo firmado en alguna casilla, la emisión se rechaza (409 `SIGNED_CONTENT_CHANGED`), se descartan esas firmas y se vuelve a firmar. *Implementación*: la última firma también se rechaza antes de asignar si ya hay firmas de otro contenido; en una firma parcial las firmas de otro contenido se siguen descartando y la nueva se guarda (FR-004). (Decisión del usuario, 2026-11-29; M1 de la revisión de seguridad.)
15. Q: ¿De dónde salen el nombre y el documento del firmante? → A: **De la persona (`person_id`) del usuario que firma, en el servidor; no se editan.** El cuerpo de la firma deja de llevarlos: si llegan, se ignoran. Sin persona con nombre y documento, 422 `SIGNER_IDENTITY_REQUIRED` con un mensaje que pide completar la ficha. (Decisión del usuario, 2026-11-29; M2 de la revisión de seguridad.)
16. Q: ¿Horizontal o vertical? → A: **Vertical** (carta), tras comparar ambas el 2026-11-30: misma grilla compacta, tabla a todo el ancho y tres firmas en una fila; la variante horizontal queda disponible en el código.

## User Scenarios & Testing *(mandatory)*

### User Story 1 - Firmar en tres casillas y emitir (Priority: P1)

En el borrador de un certificado listo para emitir, el gestor ve tres casillas: Operaciones, Dirección de planta y Logística. Cada usuario firma en pantalla en la casilla que su permiso le permite (dibujo, nombre y documento). Cuando firma la última casilla, el certificado se emite con su número, su PDF y su QR.

**Why this priority**: es la corrección principal del formato.

**Independent Test**: con un borrador listo, firmar como Operaciones y como Logística: sigue en borrador con "Falta: Dirección de planta". Firmar como Dirección de planta: queda Emitido, con las tres firmas en el PDF.

**Acceptance Scenarios**:

1. **Given** un borrador listo para emitir, **When** un usuario con el permiso de firmar como Operaciones firma, **Then** queda registrada esa firma y el borrador indica las casillas que faltan.
2. **Given** dos casillas firmadas, **When** se firma la tercera, **Then** el certificado queda Emitido con el siguiente número de la serie, su PDF con las tres firmas y su QR.
3. **Given** un usuario con los permisos de dos casillas, **When** firma ambas, **Then** se aceptan las dos (Clarification 3).
4. **Given** un usuario sin el permiso de una casilla, **When** intenta firmarla, **Then** se rechaza.
5. **Given** una casilla ya firmada, **When** otro usuario intenta firmarla, **Then** se rechaza indicando que ya está firmada.
6. **Given** un borrador con firmas parciales cuyo contenido cambia (por ejemplo, se anula la distribución y el borrador se descarta o se rehace), **When** cambia, **Then** las firmas parciales se descartan.
7. **Given** la última firma, **When** lo tratado disponible ya no alcanza (otro certificado lo comprometió), **Then** se rechaza la emisión como hoy (spec 028) y las firmas ya hechas se conservan.

---

### User Story 2 - PDF con el formato del gestor (Priority: P1)

El PDF del certificado lleva el logo del gestor (EcoLink pequeño), los datos del transportador con la placa de cada recorrido, la tabla de residuos sin corriente, peligrosidad ni método de disposición, sin vigencia, y las tres firmas.

**Why this priority**: es el documento que recibe el generador.

**Independent Test**: emitir un certificado de un gestor con logo y abrir el PDF: logo del gestor arriba, "Emitido a través de EcoLink" pequeño, bloque Transportador con razón social, NIT y placas, tabla sin las columnas quitadas, sin fecha de vencimiento, tres firmas con nombre, documento y casilla.

**Acceptance Scenarios**:

1. **Given** un gestor con logo, **When** se emite, **Then** el encabezado muestra su logo y EcoLink aparece pequeño.
2. **Given** un gestor sin logo, **When** se emite, **Then** el encabezado muestra su razón social en texto.
3. **Given** residuos transportados por un Subgestor en dos recorridos, **When** se emite, **Then** el bloque Transportador muestra la razón social y el NIT del Subgestor y las dos placas.
4. **Given** autotransporte del generador o recolección del propio gestor, **When** se emite, **Then** el transportador es esa organización.
5. **Given** cualquier certificado nuevo, **When** se abre el PDF, **Then** no muestra vigencia, corriente RESPEL, peligrosidad ni método de disposición final; sí muestra por residuo nombre, cantidad, fechas de tratamiento y tratamiento.

---

### User Story 3 - Sin vigencia (Priority: P2)

Los certificados ya no vencen: la bandeja, el detalle, la verificación pública y la revocación dejan de usar el vencimiento.

**Why this priority**: consecuencia directa de quitar la vigencia.

**Independent Test**: abrir la verificación pública de un certificado emitido: muestra Vigente o Revocado, sin fecha de vencimiento; revocar un certificado emitido hace más de 5 años (simulado) se permite.

**Acceptance Scenarios**:

1. **Given** un certificado emitido, **When** se consulta en la bandeja, el detalle o la verificación pública, **Then** no aparece fecha de vencimiento ni el estado "Vencido".
2. **Given** un certificado emitido hace años, **When** el Administrador lo revoca, **Then** se permite (ya no existe la regla "un vencido no se revoca").
3. **Given** cualquier certificado, **When** se conserva el archivo, **Then** sigue la conservación mínima de 5 años.

---

### Edge Cases

- **Certificados ya emitidos**: su PDF no cambia (es inmutable y está firmado). Dejan de mostrarse como vencidos en pantalla y en la verificación.
- **Borradores existentes**: pasan a exigir las tres firmas.
- **Revocación y nueva versión**: el nuevo borrador empieza sin firmas.
- **Varios transportadores**: si los residuos del certificado llegaron por organizaciones distintas, el bloque lista cada una con sus placas.
- **Placa inexistente** (recorrido sin vehículo registrado): se muestra "Sin placa".
- **Firma parcial y luego cambios en el borrador** (guardar datos del borrador): las firmas parciales se descartan porque el contenido firmado cambió.

## Requirements *(mandatory)*

### Functional Requirements

- **FR-001**: Se crea el rol de sistema **Dirección de planta** y tres permisos de firma de certificados: firmar como Operaciones, firmar como Dirección de planta, firmar como Logística.
- **FR-002**: Por defecto: Operaciones → firmar como Operaciones; Dirección de planta → firmar como Dirección de planta; Logística → firmar como Logística; Administrador → los tres. El Técnico ambiental deja de poder firmar.
- **FR-003**: Un certificado se emite solo con las **tres** casillas firmadas; cada firma registra trazo, nombre, documento, casilla, usuario, hora del servidor y huella del contenido. Una persona puede firmar varias casillas si tiene los permisos.
- **FR-004**: Mientras falten firmas, el certificado sigue en borrador y muestra las casillas firmadas y las que faltan. Si el contenido del borrador cambia, las firmas parciales se descartan.
- **FR-005**: La última firma emite el certificado (número de la serie, PDF, QR, compromiso de lo tratado de la spec 028) en una sola operación; si falla, las firmas anteriores se conservan.
- **FR-006**: El PDF no muestra vigencia, corriente RESPEL, peligrosidad ni método de disposición final; muestra por residuo nombre, cantidad, fechas de tratamiento y tratamiento.
- **FR-007**: El PDF muestra el bloque **Transportador**: razón social y NIT de cada organización que transportó residuos del certificado y la placa de cada recorrido.
- **FR-008**: El encabezado del PDF lleva el logo del gestor (o su razón social si no tiene) y EcoLink pequeño.
- **FR-009**: Se elimina la vigencia: sin fecha de vencimiento ni estado "Vencido" en bandeja, detalle y verificación pública; la revocación ya no la considera. Se conserva la retención mínima de 5 años.
- **FR-010**: Los certificados emitidos antes no cambian su PDF. Los borradores existentes exigen las tres firmas.
- **FR-011**: Cada firma queda auditada.

### Key Entities

- **Firma del certificado**: casilla (Operaciones, Dirección de planta, Logística), firmante, trazo, nombre, documento, hora y huella del contenido.
- **Transportador del certificado**: organización (razón social, NIT) y placas, derivados de los recorridos que llevaron los residuos.

## Cambios a lo especificado antes

| Spec 021 | Decía | Esta spec |
|---|---|---|
| Clarification 8–9, FR-007 | Una firma de Operaciones, Técnico ambiental o Administrador | Tres casillas con permisos propios; Técnico ambiental no firma |
| Clarification 19 | Vencen a los 5 años | No vencen (retención de 5 años se mantiene) |
| Clarification 27 | Un vencido no se revoca | Ya no aplica |
| FR-010 | PDF con corriente, peligrosidad, método de disposición | Sin esas columnas; con transportador y logo del gestor |

## Success Criteria *(mandatory)*

### Measurable Outcomes

- **SC-001**: Ningún certificado se emite con menos de tres firmas (0 casos en pruebas).
- **SC-002**: El 100 % de los PDF nuevos muestran logo del gestor (o su nombre), transportador con placas y tres firmas, y ninguno muestra vigencia, corriente, peligrosidad ni método.
- **SC-003**: Ninguna pantalla ni la verificación pública muestran "Vencido".

## Assumptions

- El logo del gestor es el archivo ya existente de la organización (`logo_file_id`).
- El transportador se deriva de los recorridos de los descargues que alimentan el certificado (specs 012–015).
- La serie de numeración, el QR, la entrega al generador y al Subgestor no cambian.
