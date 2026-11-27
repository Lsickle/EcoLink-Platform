# Feature Specification: Plantillas y eventos de notificación administrables (bandeja)

**Feature Branch**: `main` (sin rama propia)

**Created**: 2026-11-26

**Status**: Draft

**Input**: User description: "Spec 023 — Plantillas y eventos de notificación administrables (CU-055, CU-056), segunda de tres specs del módulo de Notificaciones. Ajuste del usuario del 2026-11-26: la administración es solo para la bandeja de notificaciones; los correos se configuran por desarrollo porque incluyen HTML, adjuntos e imágenes."

## Contexto

La spec 022 dejó un catálogo de **36 avisos de negocio**. Cada uno sale por **correo** y deja una **notificación en la bandeja** de la web (la campana). El texto de la bandeja viene fijo del catálogo y cambiarlo exige un desarrollo.

Esta spec le da al **Administrador de EcoLink** una pantalla para administrar la **bandeja** de esos avisos: activar o desactivar cada uno, marcar los críticos, elegir qué roles lo ven y editar su título y su cuerpo, con vista previa, notificación de prueba e historial de versiones. Los cambios aplican a todas las organizaciones.

Los **correos no se administran desde la pantalla**: incluyen HTML, adjuntos e imágenes, así que siguen configurándose por desarrollo (Clarification 14).

Es la segunda de tres specs del módulo: 022 bandeja (hecha), **023 administración de la bandeja (esta)**, 024 preferencias de cada usuario e historial de envíos con evidencia.

## Clarifications

### Session 2026-11-26

1. Q: ¿Quién edita y con qué alcance? → A: **Solo el Administrador de EcoLink**, con plantillas **globales**: una por aviso, usada por todas las organizaciones.
2. Q: ¿Qué se edita? → A: El **título y el cuerpo de la notificación en la bandeja**. *(Ajustado por la Clarification 14: el correo queda fuera.)*
3. Q: ¿Qué avisos? → A: Los **36 avisos de negocio**. Los de cuenta y seguridad siguen en código.
4. Q: ¿Qué pasa al desactivar un aviso? → A: Deja de aparecer **en la bandeja**; el correo sigue saliendo como hoy. Los **críticos no se pueden desactivar**. Al migrar, todos arrancan **activos y con el texto actual**. *(Ajustado por la Clarification 15.)*
5. Q: ¿Se pueden cambiar los destinatarios? → A: **Sí, por rol, solo en la bandeja**: en los avisos que van a una organización por permiso, el administrador elige qué roles de la organización destinataria lo ven en la campana; solo lo ven los usuarios que además tienen el permiso del aviso. Sin roles elegidos, todos los del permiso. El correo sigue llegando a sus destinatarios de hoy. Los avisos a una persona concreta no cambian. *(Ajustado por la Clarification 16.)*
6. Q: ¿Quién define los críticos? → A: **El administrador**, por aviso. Arrancan como críticos: certificado disponible, certificado por habilitar, conciliación esperando respuesta, distribución por distribuir, manifiesto de cargue firmado y programación de recepción (solo la cita programada; reprogramada y cancelada quedan normales, Clarification 19). En la spec 024, un crítico tampoco permitirá que el usuario apague su correo.
7. Q: ¿Cómo se protege una edición? → A: **Vista previa** con datos de ejemplo, **notificación de prueba** en la bandeja del propio administrador, **validación de variables** e **historial de versiones** con restaurar. *(Ajustado por la Clarification 17.)*
8. Q: ¿Qué formato tiene el texto? → A: **Texto plano** con variables y límite de largo (el editor enriquecido quedó sin objeto al salir el correo).
9. Q: ¿Qué permisos? → A: Propios, de **consultar** y de **gestionar**, solo para el Administrador de EcoLink.
10. Q: ¿Dónde está en el menú? → A: **Administración → Notificaciones**, solo para el staff, con los avisos agrupados por módulo.
11. Q: ¿Qué variables se pueden usar? → A: Una **lista fija por aviso**, con descripción y ejemplo, definida por el sistema. Ninguna expone nombres de personas, notas, motivos, sedes ni placas.
12. Q: ¿Se pueden crear avisos nuevos desde la pantalla? → A: **No**, solo se administran los 36 existentes.
13. Q: ¿Y si con los roles elegidos nadie de la organización cumple? → A: El aviso **lo ven todos los usuarios con el permiso**, para que nunca se pierda; la pantalla lo explica.
14. Q: ¿Se administran los correos? → A: **No.** Los correos se configuran por desarrollo, porque incluyen HTML, adjuntos e imágenes (usuario, 2026-11-26).
15. Q: ¿Desactivar un aviso apaga también el correo? → A: **No, solo la bandeja.**
16. Q: ¿Los roles elegidos aplican al correo? → A: **No, solo a la bandeja.**
17. Q: ¿Cómo se prueba un cambio? → A: **Vista previa** y una **notificación de prueba** en la bandeja del propio administrador, marcada como prueba.
18. Q: ¿"Push" incluye el celular? → A: **No**: es la bandeja de la campana en la web.
19. Q: ¿"Programación de recepción" cuenta sus tres variantes como críticas? → A: **Solo la programada**; reprogramada y cancelada arrancan normales (el administrador puede cambiarlo).
20. Q: ¿"Vínculo creado" admite elegir roles? → A: **Sí**: va a la organización por permiso, así que admite roles para la bandeja.
21. Q: ¿Qué se restaura de una versión anterior? → A: **Solo el título y el cuerpo**; la activación, la criticidad y los roles actuales se mantienen.
22. Q: ¿"Vínculo creado" arranca crítico? → A: **Sí** (revisión de seguridad: avisa de un vínculo unilateral que da lectura de residuos). Quedan 7 críticos iniciales.
23. Q: ¿Se permiten direcciones web, correos o dominios en los textos? → A: **No**: se rechazan al guardar, probar o restaurar, para evitar phishing a todas las organizaciones.

## User Scenarios & Testing *(mandatory)*

### User Story 1 - Editar el texto de un aviso en la bandeja (Priority: P1)

El Administrador de EcoLink abre Administración → Notificaciones, elige un aviso (por ejemplo, "Certificado disponible") y edita su título y su cuerpo insertando variables de la lista del aviso. Ve una vista previa con datos de ejemplo y crea una notificación de prueba en su propia bandeja. Al guardar, las próximas notificaciones de ese aviso salen con el texto nuevo en todas las organizaciones.

**Why this priority**: es el motivo de la spec: cambiar textos sin desarrollo.

**Independent Test**: editar el título de "Solicitud de servicio enviada", guardar y enviar una solicitud: la notificación aparece en la campana con el título nuevo; el correo llega igual que antes.

**Acceptance Scenarios**:

1. **Given** el administrador en la configuración de un aviso, **When** edita el título y el cuerpo, **Then** ve una vista previa con datos de ejemplo tal como se verá en la campana.
2. **Given** un texto con una variable que el aviso no ofrece, **When** intenta guardar, **Then** no se puede y se indica cuál.
3. **Given** un texto válido, **When** lo guarda, **Then** las próximas notificaciones de ese aviso usan el texto nuevo para todas las organizaciones; las que ya estaban en las bandejas no cambian.
4. **Given** un texto, **When** pide "Probar en mi bandeja", **Then** aparece en su propia bandeja una notificación con datos de ejemplo, marcada como prueba y sin enlace a un elemento real; nadie más la recibe.
5. **Given** un título o cuerpo que supera el largo máximo o está vacío, **When** intenta guardar, **Then** se rechaza.
6. **Given** un texto que falla al armarse en el momento del aviso, **When** ocurre, **Then** la notificación se crea con el texto por defecto del sistema, la acción de negocio y el correo no se afectan y el fallo queda registrado.

---

### User Story 2 - Activar, desactivar y marcar críticos (Priority: P1)

El administrador desactiva en la bandeja un aviso que genera ruido y marca otros como críticos.

**Why this priority**: controlar qué aparece en la campana es tan necesario como el texto.

**Independent Test**: desactivar un aviso: al ocurrir no aparece en la campana, pero el correo sí llega. Intentar desactivar uno crítico: se rechaza.

**Acceptance Scenarios**:

1. **Given** un aviso activo no crítico, **When** el administrador lo desactiva, **Then** al ocurrir no se crea notificación en la bandeja y el correo sale como siempre.
2. **Given** un aviso crítico, **When** intenta desactivarlo, **Then** se rechaza; primero debe quitarle la marca de crítico.
3. **Given** un aviso, **When** cambia su criticidad, **Then** queda registrada y visible en la lista.
4. **Given** el despliegue de esta spec, **When** se migran los avisos, **Then** todos quedan activos, con el texto actual y con los críticos iniciales, sin cambio para los usuarios.

---

### User Story 3 - Elegir qué roles ven un aviso en la bandeja (Priority: P2)

Para un aviso que va a una organización por permiso, el administrador elige qué roles lo ven en la campana. Los usuarios sin el permiso siguen sin verlo; el correo no cambia.

**Why this priority**: afina el ruido; el comportamiento por defecto ya funciona.

**Independent Test**: limitar "Distribución por distribuir" al rol Logística: un Administrador con el permiso deja de verlo en la campana (pero recibe el correo); uno de Logística con el permiso lo ve.

**Acceptance Scenarios**:

1. **Given** un aviso por permiso sin roles elegidos, **When** ocurre, **Then** lo ven en la bandeja todos los usuarios de la organización destinataria con el permiso, como hoy.
2. **Given** roles elegidos, **When** ocurre, **Then** lo ven en la bandeja solo los usuarios con alguno de esos roles **y** con el permiso; el correo sigue llegando a los destinatarios de siempre.
3. **Given** que con los roles elegidos nadie cumple, **When** ocurre, **Then** lo ven todos los usuarios con el permiso, y la pantalla lo explica al elegir roles.
4. **Given** un aviso a una persona concreta o por dirección, **When** el administrador abre su configuración, **Then** los destinatarios se muestran como fijos.

---

### User Story 4 - Historial y restaurar (Priority: P2)

El administrador ve quién cambió cada aviso y cuándo, y restaura una versión anterior.

**Why this priority**: protege contra errores; viene después de editar.

**Independent Test**: editar un aviso dos veces y restaurar la primera versión: la siguiente notificación sale con ese texto y el historial muestra tres versiones.

**Acceptance Scenarios**:

1. **Given** un aviso editado varias veces, **When** abre su historial, **Then** ve cada versión con fecha, usuario y qué cambió (texto, activación, criticidad, roles).
2. **Given** una versión anterior, **When** la restaura, **Then** se crea una versión nueva con el título y el cuerpo de esa versión, manteniendo la activación, la criticidad y los roles actuales (Clarification 21); no se borra ninguna.
3. **Given** cualquier cambio, **When** se guarda, **Then** queda en la auditoría.

---

### User Story 5 - Consultar avisos y variables (Priority: P3)

El administrador ve la lista de avisos agrupados por módulo, con estado, criticidad, destinatarios por defecto y las variables de cada uno.

**Why this priority**: es la puerta de entrada.

**Independent Test**: abrir la lista: aparecen los 36 avisos agrupados por módulo; filtrar por inactivos o críticos.

**Acceptance Scenarios**:

1. **Given** la lista, **When** la abre, **Then** ve los 36 avisos agrupados por módulo con estado, criticidad y último cambio, y puede filtrar por módulo, estado y criticidad.
2. **Given** un aviso, **When** abre sus variables, **Then** ve cada una con descripción y ejemplo.
3. **Given** un usuario que no es Administrador de EcoLink, **When** intenta entrar, **Then** no ve el menú y la pantalla responde como inexistente.

---

### Edge Cases

- **Edición concurrente**: gana el primer guardado; el segundo recibe un aviso de que cambió.
- **Variable que el sistema deja de ofrecer**: el aviso sale con el texto por defecto y la pantalla marca el texto como inválido; restaurar una versión con esa variable se rechaza.
- **Aviso crítico con roles elegidos**: se permite; ser crítico obliga a que esté activo, no a sus destinatarios.
- **Desactivar con notificaciones ya en las bandejas**: las existentes no se borran.
- **Notificación de prueba**: no cuenta para nadie más, se borra con la depuración normal y no tiene enlace a un elemento real.
- **Actualizaciones del sistema**: no sobrescriben los textos que el administrador editó.

## Requirements *(mandatory)*

### Functional Requirements

**Administración de avisos**

- **FR-001**: El Administrador de EcoLink debe poder ver los 36 avisos de negocio agrupados por módulo, con estado, criticidad y último cambio, y filtrarlos por módulo, estado y criticidad.
- **FR-002**: Debe poder **activar y desactivar** cada aviso **en la bandeja**. Un aviso inactivo no crea notificaciones en la bandeja; su correo no cambia (Clarification 15; RN-NOT-023, RN-NOT-100 aplicadas al canal bandeja).
- **FR-003**: Debe poder marcar cada aviso como **crítico o no**. Un aviso crítico no se puede desactivar.
- **FR-004**: Debe haber **un solo texto vigente** de bandeja por aviso (RN-NOT-027/051).

**Texto de la bandeja**

- **FR-005**: El texto tiene **título y cuerpo en texto plano** con variables, con los límites de largo de la bandeja (spec 022); no puede quedar vacío.
- **FR-006**: Cada aviso ofrece una **lista fija de variables** con descripción y ejemplo; un texto con una variable que el aviso no ofrece no se puede guardar. Ninguna variable expone nombres de personas, notas, motivos, sedes ni placas (RN-NOT-047).
- **FR-007**: Debe haber **vista previa** con datos de ejemplo y una **notificación de prueba** en la bandeja del propio administrador, marcada como prueba, sin enlace a un elemento real y sin que nadie más la reciba.
- **FR-008**: Si el texto falla al armarse en el momento del aviso, la notificación se crea con el **texto por defecto del sistema**, la acción de negocio y el correo no se afectan y el fallo queda registrado.
- **FR-009**: Al desplegar esta spec, cada aviso queda con el texto actual, activo y con los críticos iniciales (Clarification 6). Las actualizaciones posteriores del sistema no sobrescriben lo editado.

**Destinatarios en la bandeja**

- **FR-010**: En los avisos que van a una organización por permiso, el administrador puede elegir **roles destinatarios para la bandeja**. Con roles elegidos, ven la notificación solo los usuarios activos de la organización destinataria con alguno de esos roles **y** con el permiso del aviso (RN-NOT-036/037). Sin roles elegidos, o si con ellos nadie cumple, la ven todos los del permiso (Clarification 13).
- **FR-011**: Los roles elegidos **no cambian los destinatarios del correo** (Clarification 16).
- **FR-012**: Los avisos a una persona concreta y los enviados por dirección muestran sus destinatarios como **fijos**.

**Historial y auditoría**

- **FR-013**: Cada cambio (texto, activación, criticidad, roles) crea una **versión** con fecha, usuario y detalle. Se puede **restaurar** el título y el cuerpo de una versión anterior (Clarification 21), lo que crea una versión nueva; nunca se borran versiones.
- **FR-014**: Cada cambio queda en la **auditoría** con usuario y fecha.
- **FR-015**: Ante dos guardados simultáneos del mismo aviso, gana el primero; el segundo recibe un aviso de que cambió.

**Acceso**

- **FR-016**: Permisos propios de **consultar** y de **gestionar**, asignados solo al Administrador de EcoLink. Para cualquier otro usuario, la pantalla y sus datos responden como inexistentes.
- **FR-017**: El menú **Administración → Notificaciones** solo aparece a quien tiene el permiso de consultar.

### Key Entities *(include if feature involves data)*

- **Aviso**: los 36 tipos del catálogo de la spec 022, ahora con activación (en la bandeja), criticidad, roles destinatarios de la bandeja y variables.
- **Texto de bandeja**: título y cuerpo vigentes de un aviso.
- **Versión**: copia de la configuración de un aviso (texto, activación, criticidad, roles) con usuario, fecha y motivo (edición o restauración).
- **Variable**: nombre, descripción y ejemplo que un aviso ofrece.

## Trazabilidad con el canon

| Canon | Qué dice | Qué hace esta spec |
|---|---|---|
| CU-055 (plantillas por canal: correo como canal del MVP) | Plantillas de correo administrables | **Desvío** (Clarification 14): el correo se queda en código; solo se administra la bandeja |
| RN-NOT-005 (la plantilla nace inactiva) | Inactiva al crear | Los textos de los 36 avisos se migran **activos** (Clarification 4); no se crean avisos nuevos |
| CU-055.6, RN-NOT-036/037 (destinatarios por rol, solo con permiso) | Por rol | Por rol, con permiso, **solo en la bandeja** (Clarifications 5 y 16) |
| CU-056 (eventos: configuración, automatizaciones, dependencias, impacto, estado) | Administración de eventos | Activación en la bandeja, criticidad, roles y variables; automatizaciones por transición de workflow (D-NOT-01/03) quedan fuera |
| CU-055.8 (envío de prueba) | Prueba por correo | Notificación de prueba en la bandeja del administrador (Clarification 17) |
| Matriz CRUD §19 (ADMINISTRADOR) | Administra plantillas y eventos | Solo el Administrador de EcoLink, textos globales |
| ECO-403 (`notification_template.*`, `notification_event.*`) | Nombres en singular | Dos permisos propios de consultar y gestionar |

## Success Criteria *(mandatory)*

### Measurable Outcomes

- **SC-001**: El administrador cambia el texto de un aviso en la bandeja y la siguiente notificación ya lo usa, sin desarrollo ni despliegue.
- **SC-002**: Tras el despliegue, el 100 % de las notificaciones sale con el mismo texto que antes y los correos no cambian.
- **SC-003**: Ningún aviso desactivado crea notificaciones en la bandeja (0 casos en pruebas), ningún crítico puede quedar desactivado, y desactivar nunca detiene un correo.
- **SC-004**: Un error en un texto nunca impide la acción de negocio ni el correo (0 casos en pruebas).
- **SC-005**: El administrador prepara, prueba y publica el cambio de un aviso en menos de 3 minutos.

## Assumptions

- **Roles elegibles**: los roles de sistema de la plataforma (Administrador, Operaciones, Logística, Técnico ambiental, Conductor/Auxiliar).
- **Datos de ejemplo**: los define el sistema por aviso (el ejemplo de cada variable).
- **Preferencias** (spec 024): lo que el usuario configure se suma a esta administración.
- **Fuera de alcance**: administración de correos (Clarification 14), preferencias e historial de envíos con evidencia (024), textos por organización, push al celular, avisos de cuenta y seguridad, automatizaciones por transición de workflow.
