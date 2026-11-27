# Feature Specification: Historial de correos con evidencia de envío

**Feature Branch**: `main` (sin rama propia)

**Created**: 2026-11-26

**Status**: Draft

**Input**: User description: "Spec 024 — tercera y última del módulo de Notificaciones (CU-058). Por ahora sin preferencias por usuario: directamente el historial con evidencia."

## Contexto

EcoLink envía correos desde el código: los avisos de negocio de la spec 022 (solicitudes, recolecciones, residuos, vínculos, conciliación, distribución de pesos, certificados, recepción, manifiestos) y los de cuenta y seguridad (invitaciones, recuperación de contraseña, códigos de verificación, confirmaciones). Hoy no queda un registro central de qué se envió, a quién, cuándo ni si falló. Solo los manifiestos, las programaciones de recepción y los certificados tienen su propio registro de entrega.

Esta spec deja un **historial de todos los correos** con su **evidencia de envío o fallo**. El **Administrador de EcoLink** puede buscarlos, ver su detalle, reenviar un aviso de negocio y exportar el historial.

Las **preferencias por usuario** (apagar correos por tipo) quedan fuera por decisión del usuario (Clarification 1).

## Clarifications

### Session 2026-11-26

1. Q: ¿Se incluyen las preferencias de cada usuario? → A: **No por ahora**; esta spec es solo el historial con evidencia.
2. Q: ¿Qué correos entran? → A: **Todos**: los avisos de negocio y los de cuenta y seguridad.
3. Q: ¿Qué evidencia se guarda? → A: **Envío y fallo**: cuándo el servidor de correo aceptó el mensaje o el error con su motivo, con los reintentos. Rebotes y aperturas quedan fuera: requieren el proveedor de producción, aún no definido.
4. Q: ¿Quién consulta? → A: **Solo el staff de EcoLink** (Administrador de EcoLink), para todas las organizaciones.
5. Q: ¿Qué acciones hay además de consultar? → A: **Reenviar** y **exportar**.
6. Q: ¿Qué contenido se guarda? → A: **Asunto y cuerpo**, con los **secretos enmascarados**: enlaces con token, contraseñas temporales y códigos de verificación se reemplazan por "••••". De los adjuntos se guarda nombre, tamaño y huella, no el archivo.
7. Q: ¿Se reenvían los correos de cuenta y seguridad? → A: **No**: solo los avisos de negocio. Los de cuenta llevan enlaces o códigos que vencen o no deben repetirse; el usuario pide uno nuevo por el flujo normal.
8. Q: ¿Formato de exportación? → A: **Solo CSV**.
10. Q: ¿A qué dirección va un reenvío si el usuario cambió su correo? → A: **Al correo actual del usuario** (mismo destinatario = la misma persona); sin usuario, a la dirección guardada.
11. Q: ¿Qué motivo de fallo se guarda? → A: **El mensaje del servidor, saneado** (recortado, sin credenciales del servidor de correo); solo lo ve el staff.
12. Q: ¿Se reenvía si el usuario cambió de organización? → A: **No**: se bloquea; el diálogo muestra la dirección efectiva (revisión de seguridad M1).
13. Q: ¿Cuánto se guarda el HTML? → A: **90 días**; texto, datos del envío y evidencia 12 meses. Solo se reenvían correos de los últimos 90 días (revisión de seguridad M3, Ley 1581).
9. Q: ¿Cuánto se conserva? → A: **Un año**; se borra automáticamente lo que pase de 12 meses (usuario, 2026-11-26, mientras RTX-003 sigue pendiente para los documentos regulatorios).

## User Scenarios & Testing *(mandatory)*

### User Story 1 - Buscar correos enviados (Priority: P1)

El Administrador de EcoLink abre Administración → Historial de correos y ve los correos enviados, del más reciente al más antiguo. Puede filtrarlos por estado (en cola, enviado, fallido), tipo de correo, organización, destinatario y rango de fechas, y buscar por asunto.

**Why this priority**: es la base de la trazabilidad (RN-178): saber si un correo salió.

**Independent Test**: enviar una solicitud de servicio y abrir el historial: aparece el correo "Solicitud de Cargue enviada" para cada destinatario, con estado Enviado y fecha.

**Acceptance Scenarios**:

1. **Given** correos enviados, **When** el administrador abre el historial, **Then** los ve en orden cronológico descendente, paginados, con tipo, destinatario, organización, asunto, estado y fecha.
2. **Given** filtros de estado, tipo, organización, destinatario o fechas, **When** los aplica, **Then** la lista solo muestra lo que coincide y los filtros quedan en la dirección de la página.
3. **Given** un usuario que no es staff de EcoLink, **When** intenta entrar, **Then** no ve el menú y la pantalla y sus datos responden como inexistentes.

---

### User Story 2 - Ver el detalle y la evidencia (Priority: P1)

El administrador abre un correo y ve su asunto, su cuerpo (con secretos enmascarados), los adjuntos (nombre, tamaño, huella) y la línea de tiempo de la evidencia: en cola, cada intento, aceptado por el servidor de correo o fallido con el motivo.

**Why this priority**: es la evidencia que pide RN-180, sobre todo para los avisos críticos.

**Independent Test**: provocar un fallo del servidor de correo en un envío: el detalle muestra cada intento con su hora y el motivo del error, y el estado final Fallido.

**Acceptance Scenarios**:

1. **Given** un correo enviado, **When** abre el detalle, **Then** ve asunto, cuerpo, adjuntos y una línea de tiempo con la hora de cada evento.
2. **Given** un correo de recuperación de contraseña o de invitación, **When** abre el detalle, **Then** el enlace con token, la contraseña temporal o el código aparecen como "••••".
3. **Given** un correo que falló, **When** abre el detalle, **Then** ve cada intento y el motivo del error; el registro no se puede modificar.
4. **Given** un aviso crítico, **When** se envía o falla, **Then** su evidencia siempre queda registrada (RN-NOT-152).

---

### User Story 3 - Reenviar un aviso de negocio (Priority: P2)

El administrador reenvía un aviso de negocio, por lo general uno fallido, al mismo destinatario y con el mismo contenido. El reenvío queda como un envío nuevo enlazado al original, con su propia evidencia.

**Why this priority**: resuelve fallos sin desarrollo; depende de las historias 1 y 2.

**Independent Test**: reenviar un correo fallido: aparece un envío nuevo enlazado al original, con su propia línea de tiempo; el original no cambia.

**Acceptance Scenarios**:

1. **Given** un aviso de negocio, **When** el administrador lo reenvía y confirma, **Then** se envía al mismo destinatario con el mismo contenido, queda como un envío nuevo enlazado al original y se audita.
2. **Given** un correo de cuenta y seguridad, **When** abre el detalle, **Then** no aparece la opción de reenviar y la API lo rechaza.
3. **Given** un destinatario sin correo válido o desactivado, **When** intenta reenviar, **Then** se rechaza con el motivo.
4. **Given** un reenvío que falla, **When** ocurre, **Then** su evidencia del intento queda registrada.

---

### User Story 4 - Exportar el historial (Priority: P3)

El administrador descarga en CSV lo que muestran los filtros actuales.

**Why this priority**: sirve para auditoría externa; viene al final.

**Independent Test**: filtrar por fallidos del último mes y exportar: el CSV trae exactamente esas filas, con los datos sensibles enmascarados, y la exportación queda auditada.

**Acceptance Scenarios**:

1. **Given** filtros aplicados, **When** exporta, **Then** el CSV trae exactamente las filas que coinciden, sin el cuerpo del correo.
2. **Given** una exportación, **When** termina, **Then** queda registrada en la auditoría con usuario, filtros y número de filas.

---

### Edge Cases

- **Correo a varios destinatarios**: una entrada por destinatario.
- **Destinatario sin usuario** (por dirección, p. ej. transportadora externa): se guarda la dirección y la organización si se conoce.
- **Correo que no llega a enviarse** porque el proceso de la cola agota sus intentos: queda Fallido con el último motivo.
- **Fallo al registrar el historial**: nunca impide que el correo se envíe ni que la acción de negocio termine; queda registrado en el log.
- **Usuario borrado**: su historial se conserva con la dirección del momento del envío.
- **Depuración**: se borran las entradas de más de 12 meses con su evidencia; nada se borra antes.
- **Correos de entornos de prueba** (Mailpit): se registran igual.

## Requirements *(mandatory)*

### Functional Requirements

**Registro**

- **FR-001**: Todo correo que envíe EcoLink debe quedar en el historial, **una entrada por destinatario**, con tipo de correo, destinatario (usuario y dirección), organización del destinatario si se conoce, asunto, cuerpo, adjuntos (nombre, tamaño, huella), estado y fechas (RN-NOT-128).
- **FR-002**: Cada entrada debe tener una **línea de tiempo de evidencia**: en cola, cada intento, aceptado por el servidor de correo o fallido con el motivo, cada uno con su hora (RN-NOT-152/153/154; RN-180).
- **FR-003**: Los **secretos se enmascaran antes de guardarse**: enlaces con token, contraseñas temporales y códigos de verificación (RN-NOT-157; RTX-006).
- **FR-004**: Las entradas y su evidencia **no se pueden modificar** (RN-NOT-130/155; RN-157), salvo el cambio de estado que produce el propio envío.
- **FR-005**: Un fallo al registrar nunca impide enviar el correo ni terminar la acción de negocio.
- **FR-006**: Se borran automáticamente las entradas de **más de 12 meses** con su evidencia (RN-NOT-156; Clarification 9).

**Consulta**

- **FR-007**: Lista cronológica descendente y paginada, con filtros por estado, tipo, organización, destinatario, rango de fechas y búsqueda por asunto (RN-NOT-131).
- **FR-008**: Detalle con asunto, cuerpo enmascarado, adjuntos, línea de tiempo y enlace al envío original o a los reenvíos.

**Reenvío**

- **FR-009**: Solo los **avisos de negocio** se pueden reenviar, al mismo destinatario y con el mismo contenido. El reenvío es un envío nuevo enlazado al original, con su propia evidencia (RN-NOT-159/160/162/163). Los correos de cuenta y seguridad no se reenvían (Clarification 7).
- **FR-010**: Se rechaza el reenvío si el destinatario ya no tiene un correo válido o su usuario está desactivado (RN-NOT-161).
- **FR-011**: Cada reenvío pide confirmación y queda auditado (RN-NOT-164).

**Exportación**

- **FR-012**: Exportación **CSV** de lo que muestran los filtros, sin el cuerpo del correo y con los datos sensibles enmascarados, auditada con usuario, filtros y número de filas (RN-NOT-166/168/169/170).

**Acceso**

- **FR-013**: Permisos propios de consultar, reenviar y exportar, asignados solo al Administrador de EcoLink; además se exige ser staff. Para cualquier otro usuario, la pantalla y sus datos responden como inexistentes (RN-NOT-129/158/165/172).
- **FR-014**: Menú **Administración → Historial de correos**, solo para quien tiene el permiso de consultar.

### Key Entities *(include if feature involves data)*

- **Correo enviado**: una entrada por destinatario, con tipo, destinatario, organización, asunto, cuerpo enmascarado, adjuntos, estado, enlace al original si es un reenvío y quién lo reenvió.
- **Evento de evidencia**: en cola, intento, aceptado o fallido, con hora, identificador del mensaje y motivo del error.

## Trazabilidad con el canon

| Canon | Qué dice | Qué hace esta spec |
|---|---|---|
| CU-058.1–.5 | Buscar, filtrar por estado, canal, destinatario y fecha; detalle | Igual; el canal es siempre correo (la bandeja tiene su propio registro) |
| CU-058.6, RN-NOT-152–158 | Evidencia de entrega o intento, con aperturas si el canal lo soporta | Envío y fallo; **rebotes y aperturas fuera** hasta definir el proveedor (Clarification 3) |
| CU-058.7, RN-NOT-159–165 | Reenviar | Solo avisos de negocio (Clarification 7) |
| CU-058.8, RN-NOT-166–172 | Exportar en JSON, XML o CSV | **Solo CSV** (Clarification 8) |
| Actores: Administrador del Sistema, Auditor | Consultan | Solo staff de EcoLink; el rol Auditor no existe aún |
| RN-NOT-156, RTX-003 | Retención sujeta a política | **12 meses** para el historial de correos (Clarification 9); RTX-003 sigue abierta para los documentos regulatorios |
| CU-057 (preferencias) | Preferencias por usuario | **Fuera** (Clarification 1) |

## Success Criteria *(mandatory)*

### Measurable Outcomes

- **SC-001**: El 100 % de los correos enviados en las pruebas aparece en el historial con su evidencia.
- **SC-002**: Ningún secreto (enlace con token, contraseña temporal, código) aparece en el historial ni en la exportación (0 casos en pruebas).
- **SC-003**: Un fallo del registro nunca impide un envío ni una acción de negocio (0 casos en pruebas).
- **SC-004**: El administrador encuentra un correo por destinatario y fecha en menos de 30 segundos.
- **SC-005**: Un correo fallido se reenvía y su nueva evidencia queda visible en menos de 1 minuto.

## Assumptions

- Los correos que hoy tienen su propio registro de entrega (manifiesto de cargue, programación de recepción, certificados) **también** entran al historial; sus registros propios no cambian.
- El historial guarda la versión en texto del cuerpo; el formato visual del correo no se reproduce.
- "Organización" es la del usuario destinatario o, para direcciones sin usuario, la que conozca el punto de envío.
- **Fuera de alcance**: preferencias por usuario, rebotes y aperturas, exportación JSON/XML, rol Auditor, historial de la bandeja (ya está en la spec 022), consulta por el administrador de cada organización.
