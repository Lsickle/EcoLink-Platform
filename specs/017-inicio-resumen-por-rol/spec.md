# Feature Specification: Pantalla de Inicio con resumen de pendientes por rol

**Feature Branch**: `017-inicio-resumen-por-rol` (se trabaja sobre `main`, como en las specs 004–016)

**Created**: 2026-11-17

**Status**: Draft

**Input**: User description: "Pantalla de Inicio con resumen por rol. Hoy la página de Inicio solo muestra una tarjeta pequeña de 'Bienvenido'. La pantalla de inicio debe mostrar tarjetas de resumen según el rol del usuario y su organización, cada una con enlace directo a la vista donde se resuelve ese pendiente. Debe respetar permisos y aislamiento multi-tenant, verse bien en claro/oscuro y en celular, y reutilizar el estilo de tarjetas de resumen y el color de cada módulo del sidebar. Motivación: la aplicación se ve muy blanca y vacía al entrar; lo primero que ve el usuario debe decirle qué tiene pendiente."

## Contexto

Estado verificado en el código el 2026-11-17:

- **Inicio** muestra una tarjeta angosta con "Bienvenido, {nombre}", el texto "Este es un panel provisional -- el contenido real de EcoLink todavía no está construido" y los botones "Cambiar contraseña" y "Cerrar sesión". Esos dos botones ya existen en el menú del usuario del sidebar.
- **El menú lateral** ya decide qué ve cada usuario por **permiso** (no por nombre de rol) y por los módulos habilitados de su organización. Los roles de sistema son Administrador, Logística, Operaciones, Técnico Ambiental y Conductor/Auxiliar, y una organización puede crear roles propios con otros permisos. El rol de negocio de la organización (Generador, Gestor, Subgestor, Transportador) cambia la perspectiva de algunas vistas (spec 007).
- **Las tarjetas de resumen** (fichas con número grande, etiqueta y color) ya existen en 19 listados y ahora llevan tinte de su color (commit 3796bf0). Cada módulo del menú tiene su color (Servicios verde, Logística azul, Operaciones naranja, Residuos rojo, Organización cian, Administración plateado).

## Aclaraciones (2026-11-17, no reabrir)

1. **Personal de EcoLink**: en Inicio ve solo pendientes de plataforma; no ve conteos operativos de los clientes ni sumas globales. Para ver lo de un cliente entra a la organización.
2. **Catálogo de tarjetas**: se aprueban todas las tarjetas propuestas en FR-006 (Logística: recorridos de hoy, por programar, descargues por resolver, mis recorridos de hoy; Gestor/Subgestor/planta: cargue por aprobar, descargue por aprobar, evaluaciones por responder, citas de recepción de hoy, recepciones por registrar; Generador: solicitudes en curso, evaluaciones en espera; sedes por confirmar; Administración: solicitudes de invitación y manifiestos con conservación vencida).

### Aclaraciones (2026-11-17, durante el plan)

3. **Descargues por resolver**: cuenta los remanentes pendientes de descargue (siempre) más los descargues fuera de tolerancia de los últimos 30 días. La marca de conciliación no tiene estado "resuelto" (el proceso de conciliación no existe aún), así que sin la ventana el número solo crecería.
4. **Organizaciones por revisar** (personal de EcoLink): cuenta las organizaciones en estado Prospecto que siguen sin activar. Activar hoy no cambia el estado (solo marca la organización como activa); ese defecto se deja anotado en Linear y no se corrige en esta spec.
5. **Borradores del Generador**: cuentan en "Solicitudes en curso" y aparecen como detalle aparte ("1 borrador").
6. **Filtro "Esperando mi decisión" y enlaces con filtro**: se agrega a Solicitudes de Cargue, Solicitudes de Descargue y Evaluaciones de Residuos, y las vistas destino leen el filtro o la fecha desde la URL, para que el clic abra la lista ya filtrada con el mismo número.
7. **Tarjetas de Administración** (consecuencia verificada en el código, no una decisión nueva): las solicitudes de invitación y los manifiestos con conservación vencida son vistas solo del personal de EcoLink. Pasan a ser pendientes de plataforma (aclaración 1) junto con las organizaciones por revisar; el Administrador de un cliente no las ve.

8. **Ventana de 30 días en la vista**: el enlace de la tarjeta "Descargues por resolver" abre la vista con la ventana de 30 días e indica que está filtrada; desde el menú la vista sigue mostrando todo, como hoy.
9. **Descargue aprobado del Generador**: una solicitud de descargue aprobada cuenta como "en curso" hasta que la planta la reciba.

### Aclaraciones (2026-11-17, durante la implementación)

10. **Ventana de 30 días**: se cuenta desde la fecha del pesaje (`weighed_at`, donde se detecta la diferencia), 30 días exactos hacia atrás desde el momento de la consulta.
11. **Menú de Solicitudes de Invitación**: el ítem pasa a verse solo para el personal de EcoLink con `users.create`, igual que su endpoint; antes se mostraba con `users.read` y al Administrador de un cliente le daba error.
12. **Texto en cero del conductor**: "Mis recorridos de hoy" en cero dice "Sin recorridos hoy"; las demás tarjetas en cero dicen "Al día".
13. **Fichas con color propio**: el tinte de color también aplica a las fichas de estado con color propio fuera de Inicio (por ejemplo, Organizaciones).

14. **Descargues propios del Generador**: son las solicitudes de descargue de autotransporte que creó el Generador (transportador = su organización y modalidad de autotransporte, spec 009).
15. **Dos tarjetas en curso**: "Solicitudes en curso" se divide en "Cargues en curso" y "Descargues en curso", cada una con su enlace y su número exacto; los borradores van en el detalle de cada una (aclaración 5).
16. **Citas de hoy por planta**: la tarjeta muestra el total con el detalle por planta; el clic abre el Calendario de Recepciones en la planta con citas (o en la primera si hay varias), y el calendario lee la planta desde el enlace.
17. **Citas en Borrador**: no cuentan en "Citas de hoy"; solo las programadas (ya notificadas al Generador).

18. **Tarjetas de aprobar solo para quien decide**: "Cargue por aprobar", "Descargue por aprobar" y "Evaluaciones por responder" exigen, además del permiso de ver la lista, el permiso de decisión (`service_requests.evaluate`, `unload_requests.decide`, `treatment_approvals.evaluate`). Quien solo ve la lista (por ejemplo Logística) no las recibe.

### Aclaraciones (2026-11-17, revisión de seguridad T033)

19. **Caché de 5 minutos**: el resumen de cada usuario se guarda en caché 5 minutos, con una clave que incluye sus permisos, su organización y los módulos habilitados (un cambio de rol no muestra tarjetas viejas). "Actualizar" lo recalcula al instante. Modifica SC-002: durante la ventana de caché el número puede ir atrasado frente a la lista; tras "Actualizar" coincide.
20. **Actualización automática**: mientras Inicio está abierto y la pestaña visible, vuelve a pedir el resumen cada 2 minutos (servido desde la caché); en segundo plano se detiene. Modifica FR-011.
21. **Límite de peticiones**: recalcular el resumen ("Actualizar") se limita a 10 por minuto por usuario, con aviso y cuenta regresiva en la pantalla; además, un tope general de 300 peticiones por minuto por usuario en toda la API autenticada (hoy no hay ninguno).
22. **Organizaciones por revisar**: la ve cualquier miembro del personal de EcoLink, sin permiso específico, como la lista de organizaciones hoy. `awaiting=me` pedido por el personal de EcoLink se ignora, como dice el contrato.

23. **Citas de hoy visibles, no solo de plantas propias** (modifica la 16): la tarjeta cuenta todas las citas programadas de hoy que el usuario ve en el Calendario de Recepciones, también en plantas de otras organizaciones donde la suya es destinataria o transportadora, con el detalle por planta; el enlace abre el calendario en una planta que el calendario le deja elegir.

24. **Casos borde de "Citas de hoy"**: quedan fuera las citas en plantas que el calendario no deja elegir (planta ajena cuya solicitud ya fue recibida; planta propia inactiva). La tarjeta sigue siendo solo para Gestor y Subgestor.

### Aclaraciones (2026-11-18, prueba en navegador T037)

25. **Dos tarjetas de sedes**: "Sedes propias por confirmar" y "Sedes de clientes por confirmar", cada una abre su pestaña de "Sedes por confirmar" con su número exacto. Con el criterio de la aclaración 18, cada una la ve solo quien puede confirmar la ubicación en esa pestaña.
26. **Generador con permisos de Logística u Operaciones**: las tarjetas siguen por permiso y módulo (FR-003); si su rol tiene esos permisos, las ve aunque estén en 0. Corrige el escenario 4 del quickstart.
27. **Mis recorridos del conductor**: la tarjeta pasa a "Mis recorridos" y cuenta los de hoy más los que siguen En ruta de días anteriores, con el detalle "De hoy · En ruta de días anteriores".

## User Scenarios & Testing *(mandatory)*

### User Story 1 - Logística ve lo que tiene por programar y en curso (Priority: P1)

Quien programa los recorridos entra a EcoLink y, sin navegar, ve cuántos recorridos tiene hoy y en qué estado, cuántas solicitudes de cargue aprobadas siguen sin recorrido, cuántos descargues quedaron por resolver y cuántas sedes faltan por confirmar su ubicación. Cada número lo lleva a la vista donde lo resuelve.

**Why this priority**: es el rol con más pendientes encadenados (programar, despachar, cerrar descargues) y el que más usa la aplicación a diario.

**Independent Test**: entrar con una cuenta de Logística de una organización con recorridos de hoy, solicitudes aprobadas sin recorrido y un remanente pendiente, y comprobar que cada tarjeta muestra el número correcto y lleva a su vista.

**Acceptance Scenarios**:

1. **Given** una organización con 2 recorridos Confirmados y 1 En ruta para hoy, **When** su usuario de Logística entra a Inicio, **Then** la tarjeta "Recorridos de hoy" muestra 3 y el detalle por estado (2 confirmados, 1 en ruta), y al pulsarla abre el Planificador de recorridos en la fecha de hoy.
2. **Given** 4 solicitudes de cargue aprobadas, de las cuales 1 ya está en un recorrido, **When** entra a Inicio, **Then** "Por programar" muestra 3 y lleva al Planificador con el panel de pendientes.
3. **Given** un remanente pendiente de descargue y un descargue fuera de tolerancia, **When** entra a Inicio, **Then** "Descargues por resolver" muestra 2 y lleva a esa vista.
4. **Given** otra organización con recorridos hoy, **When** el usuario entra a Inicio, **Then** ninguno de esos recorridos cuenta en sus números.

---

### User Story 2 - El Gestor o Subgestor ve lo que debe aprobar o evaluar (Priority: P2)

Quien recibe solicitudes (Gestor o Subgestor) ve cuántas solicitudes de cargue y de descargue esperan su aprobación y cuántas evaluaciones de residuos esperan su respuesta técnica.

**Why this priority**: lo que el Gestor no aprueba bloquea todo lo que sigue (programar, recoger, descargar).

**Independent Test**: entrar con un Administrador de un Gestor con solicitudes y evaluaciones en espera y comprobar los números y enlaces.

**Acceptance Scenarios**:

1. **Given** 3 solicitudes de cargue en espera de la aprobación del Gestor, **When** su usuario con permiso para aprobarlas entra a Inicio, **Then** "Solicitudes de cargue por aprobar" muestra 3 y lleva al listado filtrado por ese estado.
2. **Given** una solicitud de descargue en cadena que todavía espera la aprobación del Subgestor, **When** entra el Gestor, **Then** no le cuenta como suya por aprobar (le corresponde al Subgestor primero, spec 009).
3. **Given** evaluaciones de residuos sin respuesta técnica, **When** entra un usuario con permiso de evaluarlas, **Then** "Evaluaciones por responder" muestra su número.

---

### User Story 3 - La planta (Operaciones) ve lo que debe recibir (Priority: P2)

Quien recibe en planta ve cuántas recepciones tiene por registrar y cuántas citas de recepción tiene hoy.

**Why this priority**: el registro del peso y la firma en planta cierran el descargue; si se retrasa, quedan pendientes aguas arriba.

**Independent Test**: entrar con `qa-operaciones-g` con una recepción abierta y una cita de hoy.

**Acceptance Scenarios**:

1. **Given** 2 recepciones abiertas en las plantas de su organización, **When** el usuario de Operaciones entra, **Then** "Recepciones por registrar" muestra 2 y lleva a esa vista.
2. **Given** 3 citas de recepción confirmadas para hoy, **When** entra, **Then** "Citas de hoy" muestra 3 y lleva al Calendario de Recepciones en la fecha de hoy.

---

### User Story 4 - El Generador ve el estado de lo que pidió (Priority: P3)

El Generador ve cuántas solicitudes de cargue y de descargue tiene en curso, cuántas evaluaciones de residuos esperan respuesta del Gestor y cuántas recolecciones tiene programadas para los próximos días.

**Why this priority**: el Generador no tiene pendientes operativos propios; necesita saber en qué va lo suyo.

**Independent Test**: entrar con `s12-a-admin` con solicitudes en distintos estados.

**Acceptance Scenarios**:

1. **Given** 2 solicitudes de cargue aprobadas y 1 en revisión, **When** el Generador entra, **Then** "Solicitudes en curso" muestra 3 con el detalle por estado.
2. **Given** una solicitud Finalizada o Cancelada, **When** entra, **Then** no cuenta como en curso.

---

### User Story 5 - El conductor ve su día (Priority: P3)

El conductor o auxiliar ve sus recorridos de hoy y entra directo al que tiene en curso.

**Why this priority**: hoy ya tiene "Mis recorridos"; la tarjeta solo le ahorra un paso.

**Independent Test**: entrar con `qa-conductor1` con un recorrido asignado hoy.

**Acceptance Scenarios**:

1. **Given** un recorrido En ruta asignado hoy, **When** el conductor entra, **Then** ve "Mis recorridos de hoy" con 1 y un acceso directo a ese recorrido.
2. **Given** que no es conductor ni auxiliar de ningún recorrido de hoy, **When** entra, **Then** la tarjeta muestra 0 y "Sin recorridos hoy".

---

### User Story 6 - El personal de EcoLink ve los pendientes de plataforma (Priority: P4)

El personal de EcoLink ve las solicitudes de invitación sin revisar, las organizaciones en Prospecto sin activar y los manifiestos con conservación vencida (aclaraciones 1, 4 y 7).

**Why this priority**: son pendientes poco frecuentes.

**Independent Test**: entrar con una cuenta del personal de EcoLink con una solicitud de invitación pendiente.

**Acceptance Scenarios**:

1. **Given** una solicitud de invitación sin revisar, **When** el personal de EcoLink entra, **Then** "Solicitudes de invitación" muestra 1 y lleva a esa vista.
2. **Given** un Administrador de una organización cliente, **When** entra a Inicio, **Then** no ve tarjetas de plataforma.

### Edge Cases

- **Usuario con varios roles o permisos**: ve la unión de las tarjetas de cada permiso, agrupadas por módulo, sin repetir una tarjeta.
- **Organización con dos perspectivas** (por ejemplo Gestor que también es Generador): ve las tarjetas de ambas perspectivas, cada una con su propio conteo.
- **Usuario sin ninguna tarjeta aplicable** (rol propio con permisos de solo consulta): ve el saludo y accesos directos a los módulos de su menú, sin espacios vacíos.
- **Un conteo falla** (error del servidor en una sola tarjeta): esa tarjeta muestra "No disponible" con opción de reintentar; las demás se muestran normalmente.
- **Todo en cero**: las tarjetas en cero se ven atenuadas con "Al día", para que se note que no hay pendientes y no que la pantalla está vacía.
- **Cambio de fecha**: "hoy" es el día calendario en hora de Colombia (America/Bogota), igual que el resto de la aplicación.
- **Personal de EcoLink**: ve solo pendientes de plataforma (aclaración 1), nunca conteos operativos de las organizaciones clientes.
- **Módulo deshabilitado para la organización**: las tarjetas de ese módulo no aparecen aunque el usuario tenga el permiso, igual que en el menú.

## Requirements *(mandatory)*

### Functional Requirements

- **FR-001**: Inicio MUST mostrar un saludo con el nombre del usuario y su organización, y debajo las tarjetas de resumen que le correspondan. Se retira el texto "panel provisional" y los botones duplicados del menú de usuario.
- **FR-002**: Cada tarjeta MUST tener un número, una etiqueta, el color y el ícono del módulo al que pertenece (los mismos del menú lateral), y llevar al pulsarla a la vista donde se resuelve ese pendiente, con el filtro o la fecha aplicada cuando la vista lo permita.
- **FR-003**: La visibilidad de cada tarjeta MUST depender del mismo permiso que la vista a la que lleva y de que su módulo esté habilitado para la organización, nunca del nombre del rol. Un usuario no ve una tarjeta de una vista que no puede abrir.
- **FR-004**: Cada conteo MUST contar solo lo que el usuario vería en la vista destino: su organización, sus sedes asignadas o los recorridos donde está asignado, según la regla de acceso ya vigente en esa vista. El número de la tarjeta y el total de la vista destino deben coincidir.
- **FR-005**: Las tarjetas MUST agruparse por módulo, en el orden del menú lateral, con el nombre del módulo como encabezado del grupo.
- **FR-006**: El catálogo inicial de tarjetas es el de la tabla siguiente (confirmado completo por el usuario, aclaración 2).

  | Módulo | Tarjeta | Qué cuenta | Lleva a |
  |---|---|---|---|
  | Logística | Recorridos de hoy | Recorridos de hoy en Borrador, Confirmado o En ruta, con el detalle por estado | Planificador de recorridos, fecha de hoy |
  | Logística | Por programar | Solicitudes de cargue aprobadas sin recorrido asignado | Planificador, panel de pendientes |
  | Logística | Descargues por resolver | Remanentes pendientes más descargues fuera de tolerancia de los últimos 30 días (aclaración 3) | Descargues por resolver |
  | Logística | Mis recorridos de hoy | Recorridos de hoy donde el usuario es conductor o auxiliar | Mis recorridos (o el recorrido En ruta) |
  | Organización | Sedes por confirmar | Sedes sin ubicación confirmada que el usuario puede confirmar | Sedes por confirmar |
  | Servicios | Solicitudes de cargue por aprobar | Solicitudes que esperan la aprobación de la organización del usuario | Solicitudes de Cargue, filtrado |
  | Servicios | Solicitudes de descargue por aprobar | Solicitudes de descargue en el paso que le toca a su organización | Solicitudes de Descargue, filtrado |
  | Servicios | Cargues en curso (Generador) | Solicitudes de cargue propias no finalizadas, rechazadas ni canceladas; borradores en el detalle (aclaraciones 5 y 15) | Solicitudes de Cargue, filtrado |
  | Servicios | Descargues en curso (Generador) | Solicitudes de descargue de autotransporte propias no recibidas, cerradas, rechazadas ni canceladas; borradores en el detalle (aclaraciones 9, 14 y 15) | Solicitudes de Descargue, filtrado |
  | Servicios | Citas de recepción de hoy | Citas programadas de hoy en sus plantas, con detalle por planta (aclaraciones 16 y 17) | Calendario de Recepciones, fecha de hoy y planta |
  | Residuos | Evaluaciones por responder | Evaluaciones que esperan la respuesta técnica de su organización | Evaluaciones de Residuos, filtrado |
  | Residuos | Evaluaciones en espera (Generador) | Evaluaciones propias sin respuesta del Gestor | Evaluaciones de Residuos, filtrado |
  | Operaciones | Recepciones por registrar | Recepciones abiertas en sus plantas | Recepciones por registrar |
  | Plataforma (solo EcoLink) | Solicitudes de invitación | Solicitudes de invitación sin revisar | Solicitudes de Invitación |
  | Plataforma (solo EcoLink) | Organizaciones por revisar | Organizaciones en Prospecto sin activar (aclaración 4) | Organizaciones, filtrado |
  | Plataforma (solo EcoLink) | Manifiestos con conservación vencida | Manifiestos cuyo plazo de conservación venció | Manifiestos con conservación vencida |

- **FR-007**: Una tarjeta con detalle por estado MUST mostrar el total y, debajo, el desglose (por ejemplo "2 confirmados · 1 en ruta").
- **FR-008**: Las tarjetas en cero MUST verse atenuadas con el texto "Al día"; las que tienen pendientes se ven con su color pleno.
- **FR-009**: Si un conteo falla, MUST mostrarse "No disponible" en esa tarjeta, con opción de reintentar, sin afectar a las demás.
- **FR-010**: Un usuario sin tarjetas aplicables MUST ver el saludo y accesos directos a los módulos de su menú.
- **FR-011**: Los números MUST actualizarse al entrar a Inicio y con un botón "Actualizar". No se exige actualización en tiempo real.
- **FR-012**: La pantalla MUST verse bien en modo claro y oscuro y en un celular de 390 px de ancho (las tarjetas pasan a una o dos columnas, sin desplazamiento horizontal).
- **FR-013**: Los conteos MUST ser solo números y estados: Inicio no muestra nombres de personas, documentos ni datos de los Generadores (minimización, Ley 1581).
- **FR-014**: Inicio MUST cargar sus conteos en una sola consulta al servidor, o en pocas consultas que no hagan esperar la pantalla completa por la más lenta.
- **FR-015**: El personal de EcoLink MUST ver en Inicio solo tarjetas de pendientes de plataforma (solicitudes de invitación sin revisar, organizaciones en Prospecto sin activar y manifiestos con conservación vencida; aclaraciones 4 y 7), sin conteos operativos de las organizaciones clientes ni sumas globales.

### Key Entities

- **Tarjeta de resumen**: un pendiente con módulo, etiqueta, número, desglose opcional por estado, permiso que la habilita y vista destino. No se guarda: se calcula al entrar.
- **Resumen de Inicio**: el conjunto de tarjetas que le corresponden a un usuario, según sus permisos, los módulos habilitados de su organización y la perspectiva de negocio.

## Success Criteria *(mandatory)*

### Measurable Outcomes

- **SC-001**: Al entrar, cada usuario de los roles cubiertos ve sus pendientes sin navegar, y llega a resolver cualquiera de ellos con un solo clic.
- **SC-002**: En el 100 % de las tarjetas, el número coincide con el total que muestra la vista destino con el mismo filtro, para el mismo usuario.
- **SC-003**: Ningún conteo incluye registros de otra organización ni registros que el usuario no puede ver en la vista destino (verificado con usuarios de al menos tres organizaciones distintas).
- **SC-004**: Inicio muestra sus tarjetas en menos de 2 segundos con los datos de prueba locales.
- **SC-005**: A 390 px de ancho y en ambos modos de color, la pantalla no tiene desplazamiento horizontal y todos los textos son legibles.

## Assumptions

- Las tarjetas se habilitan por permiso, como el menú, porque una organización puede crear roles propios; los ejemplos por rol de las historias son los casos típicos.
- Las reglas de acceso de cada conteo son las ya vigentes en su vista destino (specs 007–016); esta spec no cambia quién puede ver qué.
- "Pendiente" usa los estados ya definidos en cada flujo; si al planificar un estado no existe como se describe aquí, se señala en vez de inventarlo.
- No hay gráficos en esta versión: solo tarjetas con números y desglose.
- La app móvil (Expo) queda fuera; la lógica de conteos se piensa para poder reutilizarla después.
- Las vistas antiguas de programación suelta (Programación de Recolección, Calendario de Programación, etc.) no reciben tarjetas: el flujo principal es el Planificador de recorridos.
