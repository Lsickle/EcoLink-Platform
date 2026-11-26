# Feature Specification: Certificados de tratamiento y disposición

**Feature Branch**: `main` (sin rama propia)

**Created**: 2026-11-25

**Status**: Draft

**Input**: User description: "Spec 021 — Certificados de tratamiento/disposición de residuos (CU-042 a CU-045, RN-121 a RN-140, RTX-002/004, D-CER-01/02/04/05; cierra ECO-441 y CER-28/ECO-364), sobre la distribución de pesos confirmada de la spec 020, con las decisiones del usuario del 2026-11-25."

## Contexto

La spec 020 dejó, por cada descargue, una **distribución de pesos confirmada**: cuántos kg de cada residuo corresponden a cada generador y sede, por cada ítem de la **solicitud de servicio** que pidió el generador. Esa es la base certificable.

Esta spec convierte esa base en el **certificado** que el gestor receptor entrega al generador: un documento PDF firmado, numerado, verificable por QR, que ampara los residuos de una solicitud de servicio tratados por ese gestor. Cuando intermedia un **Subgestor**, el certificado le llega primero a él, y él decide cuándo lo ve el generador.

El canon (CU-042) ata cada certificado a una **ejecución de tratamiento**. Ese módulo no está construido. Por decisión del usuario, esta spec certifica sobre la distribución, sin esperar a Tratamientos (ver Trazabilidad).

## Clarifications

### Session 2026-11-25

1. Q: ¿Qué ampara cada certificado? → A: **Una solicitud de servicio** del generador (su sede), con todos los residuos de esa solicitud que trató un mismo gestor. No espera al módulo de Tratamientos.
2. Q: ¿Qué cantidad se certifica? → A: **La cantidad distribuida y confirmada** (spec 020). El cuadre con la cantidad tratada (RN-128 / RTX-004) queda pendiente hasta que exista el módulo de Tratamientos.
3. Q: ¿Quién emite y firma? → A: **El gestor receptor**, la organización que recibió y trató el residuo.
4. Q: ¿Y el gestor externo (no está en la plataforma, spec 015)? → A: **Se sube el certificado del tercero**: el transportador carga el PDF del gestor externo con su número, fecha de emisión y nombre del gestor; el generador lo ve marcado "Certificado del tercero". Se puede reemplazar con motivo.
5. Q: ¿Cómo se arma si la solicitud se descargó en partes o fue a varios gestores? → A: **Un certificado por solicitud y por gestor**, cuando todo lo de esa solicitud que le toca a ese gestor ya está recibido, distribuido y confirmado. Suma los descargues parciales.
6. Q: ¿Cómo nace? → A: **Automáticamente como Borrador** en cuanto la solicitud queda lista para ese gestor.
7. Q: ¿Qué estados tiene? → A: **Borrador → Emitido → Revocado**, gobernados por el motor de workflow.
8. Q: ¿Cómo se firma? → A: **Firma en pantalla** (dibujo, nombre y documento del firmante, hora del servidor) más la **huella del PDF**, igual que los manifiestos de cargue y descargue.
9. Q: ¿Quién firma? → A: **Operaciones, Técnico ambiental o Administrador** del gestor receptor.
10. Q: ¿De dónde salen el método de disposición final y el responsable técnico? → A: El método se **precarga del tratamiento** aprobado y se puede **ajustar en el borrador**. El responsable técnico es **quien firma**.
11. Q: ¿Cómo se numera? → A: **Serie global de EcoLink** `CER-año-consecutivo` (por ejemplo, `CER-2026-000001`), que reinicia cada año, sin huecos, asignada **al emitir**.
12. Q: ¿Qué evidencia se exige para emitir? → A: La **fecha de tratamiento de cada residuo**, obligatoria, como rango desde–hasta, no anterior a la recepción en planta ni futura. Se imprime en el certificado.
13. Q: ¿Se puede anular una distribución que ya tiene certificado (ECO-441)? → A: Con un certificado **emitido vigente**, **primero hay que revocarlo**. Un certificado en borrador se descarta solo.
14. Q: ¿Entran la revocación y la nueva versión? → A: **Sí.** Se revoca con motivo y se genera un **nuevo borrador enlazado** al revocado, que al emitirse recibe un número nuevo.
15. Q: ¿Quién ve y descarga un certificado emitido? → A: El **gestor emisor**, el **staff** de EcoLink, el **generador** (y su organización matriz en solo lectura, RN-188) y el **Subgestor** que intermedió. El transportador sin rol de Subgestor no lo ve.
16. Q: ¿Se avisa al generador? → A: **Por correo**, sin adjuntar el PDF, cuando el certificado le queda disponible. Se modela como evento por permiso para la futura bandeja de notificaciones.
17. Q: ¿Entra la verificación pública? → A: **Sí**: un QR con un token no adivinable abre una página pública, sin iniciar sesión, con datos mínimos. Límite de consultas, sin CAPTCHA.
18. Q: ¿Quién revoca? → A: El **Administrador del gestor emisor**, sobre sus certificados, y el **Administrador de EcoLink**, sobre cualquiera (D-CER-04).
19. Q: ¿Vencen? → A: **Sí, a los 5 años** desde la emisión. Vencido, el PDF sigue disponible y la verificación lo muestra como "Vencido".
20. Q: ¿Qué permisos usa? → A: **Propios**: consultar y descargar, gestionar (revisar, firmar, subir el del tercero) y revocar. Cierra la unificación de nombres pendiente (CER-28).
21. Q: ¿Cuánto se conserva el PDF? → A: **Mínimo 5 años**, sin borrado automático. Pasado el plazo queda marcado como elegible para depuración manual (Decreto 1076 de 2015, art. 2.2.6.1.3.1; a confirmar con el asesor jurídico).
22. Q: ¿Qué cambia cuando intermedia un Subgestor? → A: El certificado emitido **se entrega primero al Subgestor**. El generador solo lo ve y lo descarga cuando el **Subgestor lo habilita** (mensaje del usuario, 2026-11-25).
23. Q: ¿Qué puede hacer el Subgestor con un certificado recibido? → A: **Habilitarlo** para el generador, **retenerlo** con una nota (por ejemplo, por cartera pendiente) o **pedir corrección** al gestor con un motivo. Una corrección se resuelve revocando y regenerando.
24. Q: ¿Cuándo se avisa a cada uno y desde cuándo cuenta la vigencia con Subgestor? → A: Correo al **Subgestor al emitirse** y al **generador al habilitarse**. La vigencia cuenta **desde la emisión** del gestor; la fecha de habilitación queda registrada.
25. Q: ¿Un residuo con 0 kg distribuidos aparece en el certificado? → A: **No.** Solo se certifican residuos con cantidad mayor que 0; si todos quedaron en 0 kg, no se genera certificado para esa solicitud y gestor.
26. Q: ¿Qué hace el gestor si no está de acuerdo con una corrección pedida? → A: **Puede responder con una nota sin revocar**; con la respuesta, el certificado vuelve a quedar por habilitar para el Subgestor. O revoca y regenera.
27. Q: ¿Se puede revocar un certificado vencido? → A: **No.**
28. Q: ¿El generador ve el motivo de una revocación? → A: **No, solo el estado** "Revocado" y el enlace a la nueva versión. El motivo lo ven el gestor emisor, el Subgestor y el staff (usuario, 2026-11-25).
29. Q: ¿Logística del gestor puede preparar el borrador? → A: **Sí, prepara sin firmar**: guarda fechas de tratamiento y método de disposición; firman solo Operaciones, Técnico ambiental o Administrador.
30. Q: ¿Quién del Subgestor habilita, retiene o pide corrección? → A: **Administrador, Operaciones y Logística**; el Técnico ambiental del Subgestor solo consulta.

## User Scenarios & Testing *(mandatory)*

### User Story 1 - Emitir el certificado de una solicitud (Priority: P1)

Cuando todo lo que el gestor recibió de una solicitud de servicio ya está distribuido y confirmado, el sistema le prepara un **borrador** de certificado con el generador, la sede, la solicitud y, por cada residuo, la cantidad confirmada y el método de disposición final precargado. Un usuario del gestor (Operaciones, Técnico ambiental o Administrador) revisa el borrador, indica la **fecha de tratamiento** de cada residuo, ajusta el método de disposición si hace falta y **firma**. El certificado queda **Emitido** con su número, su PDF y su QR.

**Why this priority**: es el producto final del ciclo del residuo. Sin él no hay certificado para el generador.

**Independent Test**: con una solicitud cuyos residuos para un gestor ya tienen la distribución confirmada, aparece un borrador en la bandeja del gestor. Firmar sin fechas se rechaza; con todas las fechas, queda Emitido con número `CER-año-consecutivo` y un PDF que muestra residuos, cantidades, fechas de tratamiento, método de disposición, firmante y QR.

**Acceptance Scenarios**:

1. **Given** una solicitud cuyos residuos destinados a un gestor ya fueron recibidos y su distribución está confirmada, **When** se confirma la última distribución que faltaba, **Then** aparece un certificado en **Borrador** para esa solicitud y ese gestor, con un residuo por fila, la cantidad confirmada (sumando los descargues parciales) y el método de disposición final precargado del tratamiento.
2. **Given** una solicitud con residuos destinados a dos gestores, **When** cada gestor tiene lo suyo confirmado, **Then** cada uno tiene su propio borrador con solo sus residuos.
3. **Given** un borrador, **When** el usuario del gestor guarda fechas de tratamiento y método de disposición, **Then** quedan guardados sin emitir, y el borrador sigue editable.
4. **Given** un borrador al que le falta la fecha de tratamiento de algún residuo, o con una fecha anterior a la recepción en planta o futura, **When** el usuario intenta firmar, **Then** se rechaza indicando el residuo y el motivo.
5. **Given** un borrador completo, **When** un usuario autorizado del gestor firma en pantalla, **Then** el certificado queda **Emitido**, recibe el siguiente número de la serie global del año, se genera su PDF con la huella registrada y su fecha de vencimiento a 5 años, y deja de ser editable.
6. **Given** dos firmas simultáneas de certificados distintos, **When** se emiten, **Then** cada uno recibe un número distinto y consecutivo, sin huecos ni duplicados.
7. **Given** un usuario de otra organización, un rol sin permiso o el staff, **When** intenta firmar, **Then** se rechaza; para una organización ajena, el certificado responde igual que uno inexistente.

---

### User Story 2 - Entrega al generador, directa o a través del Subgestor (Priority: P1)

Al emitirse, si **no** intermedió un Subgestor, el certificado queda disponible para el generador y le llega un correo. Si **sí** intermedió, le llega primero al **Subgestor**, que lo puede **habilitar** para el generador, **retenerlo** con una nota o **pedir corrección** al gestor. El generador ve y descarga sus certificados disponibles, con su organización matriz en solo lectura.

**Why this priority**: es el pedido explícito del usuario sobre cómo se entregan los certificados cuando hay Subgestor.

**Independent Test**: emitir un certificado de un servicio sin Subgestor: el generador lo ve y descarga, y recibe correo. Emitir uno con Subgestor: el generador no lo ve; el Subgestor lo retiene (el generador sigue sin verlo), luego lo habilita y el generador lo ve y recibe correo.

**Acceptance Scenarios**:

1. **Given** un certificado emitido de un servicio sin Subgestor, **When** se emite, **Then** queda disponible para el generador y sus usuarios con permiso reciben un correo con enlace.
2. **Given** un certificado emitido de un servicio con Subgestor, **When** se emite, **Then** queda **por habilitar** para el Subgestor, sus usuarios con permiso reciben un correo, y el generador **no** lo ve ni lo puede descargar.
3. **Given** un certificado por habilitar, **When** el Subgestor lo **habilita**, **Then** queda disponible para el generador, se registra la fecha de habilitación y el generador recibe un correo.
4. **Given** un certificado por habilitar, **When** el Subgestor lo **retiene** con una nota, **Then** sigue sin estar disponible para el generador y la nota queda en la línea de tiempo; más tarde el Subgestor puede habilitarlo.
5. **Given** un certificado por habilitar o retenido, **When** el Subgestor **pide corrección** con un motivo, **Then** el gestor emisor ve la solicitud de corrección en su bandeja y recibe un aviso; el certificado sigue sin estar disponible para el generador.
6. **Given** un usuario del generador, **When** abre sus certificados, **Then** ve solo los que le están disponibles, puede filtrarlos (sede, solicitud, residuo, fechas) y descargar el PDF; cada descarga queda registrada (RN-136).
7. **Given** la organización matriz del generador, **When** consulta, **Then** ve en solo lectura los certificados disponibles de sus hijas directas (RN-188).
8. **Given** un transportador sin rol de Subgestor u otra organización ajena, **When** pide un certificado por enlace directo, **Then** recibe la misma respuesta que para uno inexistente.

---

### User Story 3 - Revocar y emitir una nueva versión (Priority: P2)

El Administrador del gestor emisor (o el de EcoLink) revoca un certificado emitido con un motivo. El sistema genera un **nuevo borrador** de la misma solicitud enlazado al revocado, con los datos del revocado precargados, que al emitirse recibe un número nuevo. Mientras haya un certificado emitido vigente, la transportadora no puede anular la distribución de pesos que lo respalda.

**Why this priority**: corrige errores sin borrar historia. Va después de emitir y entregar.

**Independent Test**: revocar un certificado emitido con motivo: queda Revocado, consultable, y aparece un borrador nuevo enlazado. Intentar anular la distribución antes de revocar se rechaza; después de revocar se permite.

**Acceptance Scenarios**:

1. **Given** un certificado emitido, **When** el Administrador del gestor emisor lo revoca con un motivo, **Then** queda **Revocado** con quién, cuándo y por qué, deja de estar disponible como vigente, y se crea un nuevo borrador de la misma solicitud enlazado al revocado, con fechas de tratamiento y método de disposición precargados del revocado.
2. **Given** un certificado de cualquier gestor, **When** el Administrador de EcoLink lo revoca con motivo, **Then** se comporta igual.
3. **Given** un usuario que no es Administrador del gestor emisor ni de EcoLink, **When** intenta revocar, **Then** se rechaza.
4. **Given** una revocación sin motivo, **When** se envía, **Then** se rechaza.
5. **Given** una distribución con un certificado emitido vigente, **When** la transportadora intenta anularla, **Then** se rechaza indicando que primero se debe revocar el certificado.
6. **Given** una distribución cuyo único certificado está en borrador, **When** se anula la distribución, **Then** el borrador se descarta y, cuando se confirme la nueva distribución, se vuelve a generar.
7. **Given** un certificado revocado que había sido habilitado al generador, **When** se revoca, **Then** el generador lo sigue viendo marcado "Revocado" y, cuando se emita (y, con Subgestor, se habilite) la nueva versión, la ve como vigente.

---

### User Story 4 - Verificar un certificado sin iniciar sesión (Priority: P2)

Cualquier persona (por ejemplo, una autoridad ambiental o un cliente del generador) escanea el QR del certificado y ve una página pública que confirma si es auténtico y si está vigente, revocado, reemplazado o vencido, con datos mínimos.

**Why this priority**: da validez externa al certificado (RN-134). Es el primer acceso público de la plataforma y exige revisión de seguridad.

**Independent Test**: abrir el enlace del QR de un certificado emitido muestra número, estado "Vigente", fechas, razón social de generador y gestor, residuos y cantidades. Con un token inventado, la respuesta es igual a "no encontrado". Tras revocarlo, la misma página dice "Revocado" o "Reemplazado" con enlace a la vigente.

**Acceptance Scenarios**:

1. **Given** un certificado emitido, **When** alguien abre el enlace de su QR, **Then** ve número, estado (Vigente, Revocado, Reemplazado o Vencido), fecha de emisión y de vencimiento, razón social del generador y del gestor, y por residuo su nombre, cantidad y fechas de tratamiento; no ve NIT, direcciones, contactos ni datos de personas.
2. **Given** un token que no existe o mal formado, **When** se consulta, **Then** la respuesta es la misma que para cualquier certificado no encontrado.
3. **Given** un certificado revocado con nueva versión emitida, **When** se verifica el revocado, **Then** dice "Reemplazado" con enlace a la verificación de la nueva versión; sin nueva versión, dice "Revocado".
4. **Given** muchas consultas seguidas desde un mismo origen, **When** superan el límite, **Then** se rechazan temporalmente.
5. **Given** un certificado en borrador, **When** se intenta verificar, **Then** no aparece (los borradores no tienen QR válido).
6. **Given** un certificado con Subgestor aún no habilitado al generador, **When** se verifica, **Then** se muestra como vigente (la verificación prueba autenticidad, no la entrega).

---

### User Story 5 - Certificado del tercero (gestor externo) (Priority: P3)

En los descargues a un gestor externo (spec 015), EcoLink no emite certificado. El transportador sube por cada solicitud el certificado que entregó el gestor externo, con su número, fecha de emisión y nombre del gestor. El generador lo ve y descarga marcado "Certificado del tercero".

**Why this priority**: cubre un caso real pero menos frecuente; no depende del resto.

**Independent Test**: con un descargue externo con distribución confirmada, el transportador sube el PDF del tercero para una solicitud; el generador lo ve marcado "Certificado del tercero" y lo descarga. Reemplazarlo exige motivo y conserva el anterior en el historial.

**Acceptance Scenarios**:

1. **Given** una solicitud cuyos residuos fueron a un gestor externo y su distribución está confirmada, **When** un usuario autorizado del transportador sube el PDF con número, fecha de emisión y nombre del gestor externo, **Then** queda disponible para el generador marcado "Certificado del tercero".
2. **Given** un certificado del tercero ya subido, **When** se sube uno nuevo, **Then** se exige un motivo, el anterior queda en el historial como reemplazado y el nuevo pasa a ser el vigente.
3. **Given** un archivo que no es PDF o supera el tamaño permitido, **When** se sube, **Then** se rechaza.
4. **Given** un certificado del tercero, **When** se consulta, **Then** no tiene QR de verificación de EcoLink y se indica que lo emitió un tercero.

---

### Edge Cases

- **Solicitud con remanente**: si parte de un residuo de la solicitud sigue en el vehículo o aún no se ha recogido, la solicitud no está lista para ese gestor y no se genera el borrador hasta que todo esté recibido y confirmado.
- **Ítems no ejecutados**: los ítems de la solicitud que no se programaron o se cancelaron no cuentan para decidir si la solicitud está lista.
- **Residuo con 0 kg distribuidos**: no aparece en el certificado; si todos quedaron en 0 kg, no se genera borrador (Clarification 25).
- **Distribución anulada con borrador**: el borrador se descarta y se regenera con la nueva distribución confirmada.
- **Gestor externo y gestor en plataforma en la misma solicitud**: el gestor en plataforma emite su certificado; para lo del externo se sube el del tercero.
- **Revocación de un certificado retenido o por habilitar**: el Subgestor deja de verlo como pendiente; la nueva versión le llega otra vez para habilitar.
- **Corrección pedida y el gestor no está de acuerdo**: responde con una nota; el certificado vuelve a quedar por habilitar para el Subgestor (Clarification 26).
- **Organización generadora inactiva**: el certificado se emite igual; el correo va a sus usuarios activos.
- **Certificado vencido**: sigue descargable; la verificación muestra "Vencido". No se puede revocar (Clarification 27).
- **Cambio de año**: el consecutivo reinicia en 1 el 1 de enero (hora de Colombia).
- **Dos firmas del mismo borrador a la vez**: gana la primera; la segunda recibe aviso de que cambió.

## Requirements *(mandatory)*

### Functional Requirements

**Generación del borrador**

- **FR-001**: El sistema debe generar automáticamente un certificado en **Borrador** por cada combinación de **solicitud de servicio y gestor receptor** en plataforma, en cuanto todos los residuos de esa solicitud destinados a ese gestor estén recibidos y con distribución **confirmada y vigente** (spec 020), sin remanente pendiente.
- **FR-002**: El borrador debe contener: gestor emisor, generador y sede, solicitud de servicio, y por cada residuo con cantidad mayor que 0 su cantidad certificada (la suma de las líneas confirmadas de esa solicitud para ese gestor, de todos sus descargues) y el método de disposición final precargado del tratamiento aprobado.
- **FR-003**: Debe existir a lo sumo **un certificado no revocado** por solicitud y gestor.
- **FR-004**: Generar el borrador no debe modificar la distribución, la recepción, la conciliación ni el manifiesto.

**Edición y emisión**

- **FR-005**: Los usuarios del gestor con rol Administrador, Operaciones, Técnico ambiental o Logística (Clarification 29) deben poder guardar en el borrador, por residuo, la **fecha de tratamiento** (desde–hasta) y el **método de disposición final**.
- **FR-006**: La fecha de tratamiento es **obligatoria** para emitir en cada residuo del certificado (solo se incluyen residuos con cantidad mayor que 0, Clarification 25); no puede ser anterior a la fecha de recepción en planta de ese residuo ni posterior al día de la firma, y "desde" no puede ser posterior a "hasta".
- **FR-007**: Emitir exige la **firma en pantalla** de un usuario con rol Operaciones, Técnico ambiental o Administrador del gestor emisor, con su nombre y documento. Quien firma queda como **responsable técnico** (RN-137).
- **FR-008**: Al emitir, el certificado recibe el siguiente número de la **serie global** del año con formato `CER-AAAA-NNNNNN`, sin huecos ni duplicados, aunque haya emisiones simultáneas; un fallo al emitir no consume número (RN-121, RN-122).
- **FR-009**: Al emitir se genera el **PDF** del certificado (ver FR-010), se registra su **huella**, la fecha de emisión y la de vencimiento (**5 años** después), y el certificado deja de ser editable. El PDF emitido es **inmutable** (D-CER-05).
- **FR-010**: El PDF debe mostrar: número, fechas de emisión y vencimiento, gestor emisor, generador y sede, solicitud de servicio, por residuo (nombre, corriente RESPEL, peligrosidad, cantidad en kg, fechas de tratamiento, tratamiento y método de disposición final), el responsable técnico con su firma, y el **QR** de verificación.
- **FR-011**: Ante dos acciones simultáneas sobre el mismo borrador (guardar o firmar), gana la primera y la segunda se rechaza con aviso.

**Entrega**

- **FR-012**: Si el servicio **no** tuvo Subgestor, el certificado emitido queda **disponible para el generador** de inmediato.
- **FR-013**: Si el servicio **tuvo** Subgestor (el transportador con rol de negocio Subgestor activo que intermedió, spec 020), el certificado emitido queda **por habilitar** para el Subgestor y **no** está disponible para el generador.
- **FR-014**: Los usuarios del Subgestor con rol Administrador, Operaciones o Logística (Clarification 30) deben poder, sobre un certificado por habilitar o retenido: **habilitarlo** (queda disponible para el generador, con fecha de habilitación), **retenerlo** con una nota obligatoria, o **pedir corrección** al gestor con un motivo obligatorio.
- **FR-015**: Una corrección pedida queda visible para el gestor emisor en su bandeja y en la línea de tiempo. El gestor la resuelve **revocando** (FR-020) o **respondiendo con una nota** sin revocar; con la respuesta, el certificado vuelve a quedar por habilitar para el Subgestor (Clarification 26).
- **FR-016**: Avisos por correo, sin adjuntar el PDF y modelados como eventos dirigidos por permiso: al **Subgestor** cuando un certificado le queda por habilitar; al **generador** cuando un certificado le queda disponible; al **gestor emisor** cuando se le pide corrección.

**Consulta y descarga (CU-043, CU-044)**

- **FR-017**: Pueden ver y descargar un certificado:
  - el **gestor emisor** (también sus borradores);
  - el **staff** de EcoLink (consulta);
  - el **Subgestor** que intermedió, desde que se emite;
  - el **generador**, solo cuando le está disponible, y su **organización matriz** en solo lectura (RN-188).

  Para cualquier otro, el certificado debe responder igual que uno inexistente. Los borradores solo los ven el gestor emisor y el staff.
- **FR-018**: Las bandejas deben permitir filtrar por generador, sede, solicitud, residuo, estado y fechas, y mostrar la línea de tiempo de cada certificado (generación, guardados, emisión, habilitación, retención, corrección pedida, revocación, nueva versión, descargas).
- **FR-019**: Cada **descarga** del PDF debe quedar registrada con usuario, organización y fecha (RN-136, RN-CER-016).

**Revocación y versiones (D-CER-04)**

- **FR-020**: El **Administrador del gestor emisor** (sobre sus certificados) y el **Administrador de EcoLink** (sobre cualquiera) deben poder **revocar** un certificado emitido con un motivo obligatorio (RN-133); un certificado vencido no se puede revocar. El revocado no se borra y sigue consultable (RN-130).
- **FR-021**: Al revocar, el sistema genera un **nuevo borrador** de la misma solicitud y gestor, enlazado al revocado, con las fechas de tratamiento y el método de disposición del revocado precargados y las cantidades de la distribución vigente. Al emitirse recibe un número nuevo (RN-131, RN-132).
- **FR-022**: Mientras una distribución de pesos respalde un certificado **emitido no revocado**, no se puede anular (cierra ECO-441). Si solo respalda un borrador, al anularla el borrador se descarta y se regenera con la nueva distribución confirmada.

**Verificación pública (CU-045)**

- **FR-023**: Cada certificado emitido debe tener un **token de verificación no adivinable**, distinto de su número, impreso como QR en el PDF.
- **FR-024**: Una página pública, sin iniciar sesión, debe mostrar para un token válido: número, estado (Vigente, Revocado, Reemplazado o Vencido), fechas de emisión y vencimiento, razón social del generador y del gestor, y por residuo nombre, cantidad y fechas de tratamiento. No debe mostrar NIT, direcciones, contactos ni datos de personas.
- **FR-025**: Un token inexistente o mal formado debe responder igual que cualquier no encontrado. Las consultas deben tener un **límite por origen**. Cada verificación se registra sin datos personales (RN-CER-027/028).

**Certificado del tercero**

- **FR-026**: Para los residuos de una solicitud descargados a un **gestor externo** con distribución confirmada, los usuarios autorizados del transportador deben poder subir el **certificado del tercero**: PDF, número, fecha de emisión y nombre del gestor externo. Queda disponible para el generador marcado "Certificado del tercero", sin QR de EcoLink.
- **FR-027**: Reemplazar un certificado del tercero exige un motivo; el anterior queda en el historial.

**Permisos, auditoría y retención**

- **FR-028**: Permisos propios: **consultar y descargar** certificados, **gestionarlos** (editar borrador, firmar, habilitar/retener/pedir corrección, subir el del tercero) y **revocarlos**. Las transiciones del estado pasan por el motor de workflow con los roles de FR-007 y FR-020.
- **FR-029**: Toda acción (generación, guardado, emisión, habilitación, retención, corrección pedida, revocación, nueva versión, carga del tercero, descarga, verificación) queda en la auditoría con usuario, organización y fecha, sin borrarse (RN-158).
- **FR-030**: Los PDF de certificados se conservan **al menos 5 años** desde su emisión y nunca se borran automáticamente; pasado ese plazo quedan marcados como elegibles para depuración manual.

### Key Entities *(include if feature involves data)*

- **Certificado**: uno por solicitud de servicio y gestor emisor. Estado (Borrador, Emitido, Revocado), número (al emitir), fechas de emisión y vencimiento, firmante y su firma, huella y archivo del PDF, token de verificación, versión y enlace al certificado que reemplaza. Estado de entrega: disponible, por habilitar, retenido, corrección pedida, con su fecha de habilitación.
- **Residuo certificado**: una fila por residuo del certificado: cantidad (suma de las líneas de distribución confirmadas), fechas de tratamiento desde–hasta, tratamiento y método de disposición final. Se enlaza a las líneas de distribución que suma.
- **Evento de entrega**: habilitación, retención (nota) o corrección pedida (motivo), con quién y cuándo.
- **Descarga y verificación**: registros de cada descarga (usuario) y cada verificación pública (sin datos personales).
- **Certificado del tercero**: PDF, número, fecha, nombre del gestor externo, solicitud; versiones con motivo de reemplazo.
- **Serie de numeración**: consecutivo global por año.

## Trazabilidad con el canon

| Canon | Qué dice | Qué hace esta spec |
|---|---|---|
| CU-042, RN-123/124, esquema `certificates.waste_treatment_execution_id NOT NULL` | Un certificado por ejecución de tratamiento | **Desvío aprobado**: un certificado por solicitud de servicio y gestor, sobre la distribución confirmada (Clarifications 1 y 5). Se retomará cuando exista el módulo de Tratamientos |
| RN-128, RTX-004, CU-042.6 | La cantidad certificada coincide con la tratada; cualquier diferencia bloquea | **Pendiente**: se certifica la distribuida (Clarification 2). Sin cantidad tratada registrada no hay con qué cuadrar |
| CU-073.8, RN-CNC-010/011/014 (`allows_certificate_generation`) | Habilita la generación al acordar la conciliación | Lo reemplaza "distribución confirmada y vigente" (spec 020); los grupos dentro de tolerancia no tienen conciliación |
| RTX-002, CU-042.7 (evidencia mínima, CER-24) | Sin evidencia documental del tratamiento no se certifica | Evidencia exigida: la fecha de tratamiento por residuo (Clarification 12) |
| D-CER-02 (Generado → Firmado → Registrado → Publicado → Revocado) | 5 estados | **Reducido** a Borrador → Emitido → Revocado (Clarification 7); la entrega por Subgestor es un estado aparte, no del motor |
| CU-042.8, CER-22 (máscara pendiente) | Consecutivo único sin huecos | Serie global `CER-AAAA-NNNNNN` con reinicio anual (Clarification 11) |
| CU-042.10, CER-23 (mecanismo de firma pendiente) | Firma con hash | Firma en pantalla más huella del PDF (Clarification 8) |
| Matriz CRUD §18 (firma TECNICO_AMBIENTAL, confianza baja) | Firma el técnico | Firman Operaciones, Técnico ambiental o Administrador (Clarification 9) |
| Catálogo de Permisos §12 y CER-28 | Nombres `certificates.create/read/generate/download/verify/cancel` | Tres permisos propios de consultar, gestionar y revocar (Clarification 20) |
| RN-135 (QR opcional) y CU-042.9 (QR siempre) | Contradicción | QR siempre en los emitidos (Clarification 17) |
| D-CER-03 (estados de Figma: cartera, Entregado/Recibido) | Documentado, no adoptado | No se adoptan; la retención por cartera la hace el Subgestor como nota (Clarification 23) |
| RTX-003 (retención) | Abierta | Mínimo 5 años, sin borrado automático (Clarification 21) |
| ECO-441 | Bloquear anular una distribución certificada | FR-022 |

## Success Criteria *(mandatory)*

### Measurable Outcomes

- **SC-001**: El 100 % de las solicitudes con todo lo de un gestor distribuido y confirmado tienen un borrador de certificado sin intervención humana.
- **SC-002**: Un usuario del gestor completa las fechas de un borrador de 10 residuos y lo emite en menos de 3 minutos.
- **SC-003**: Ningún número de certificado se repite ni deja huecos en el año, incluso con emisiones simultáneas.
- **SC-004**: En los servicios con Subgestor, el generador no tiene acceso a ningún certificado que el Subgestor no haya habilitado (0 casos en pruebas).
- **SC-005**: La verificación pública confirma el estado de un certificado en menos de 3 segundos y no revela datos de personas ni identificaciones.
- **SC-006**: Ninguna distribución que respalde un certificado emitido vigente puede anularse (0 casos).
- **SC-007**: El 100 % de las descargas y verificaciones quedan registradas.

## Assumptions

- **Solicitud lista**: cuenta solo lo programado y no cancelado de la solicitud; un ítem que nunca se recogió no bloquea indefinidamente si se cancela.
- **Quién es "el Subgestor que intermedió"**: la transportadora de los descargues de la solicitud en modo Subgestor de la spec 020. Si los descargues de una misma solicitud y gestor tuvieran transportadoras distintas, el certificado va al Subgestor del último descargue (caso raro; se revisa en el plan).
- **Certificado del tercero**: lo sube la organización transportadora del descargue externo (Administrador, Operaciones o Logística con el permiso de gestionar). Si esa transportadora es Subgestor, subirlo equivale a habilitarlo para el generador.
- **Unidad**: todas las cantidades en kg, como en la distribución.
- **Zona horaria**: Colombia para fechas de emisión, tratamiento y reinicio anual del consecutivo.
- **Fuera de alcance**: módulo de Tratamientos y ejecuciones, cuadre con cantidad tratada, firma digital certificada, formatos distintos de PDF y anexos en ZIP, certificación masiva, offline, estados Entregado/Recibido y revisión de cartera como estado del motor.
