# Feature Specification: Solicitar la evaluación a un Gestor o Subgestor sin escoger tratamiento

**Feature Branch**: `006-solicitar-evaluacion-gestor`

**Created**: 2026-11-05

**Status**: Draft

**Input**: User description: "Solicitar evaluación a un Gestor sin escoger tratamiento (spec 006). El modal 'Solicitar Evaluación de Tratamiento' del Generador hoy lista tratamientos de sedes de Gestores y obliga a escoger uno; eso va contra la normativa y las reglas de negocio. El modal debe listar solo los Gestores vinculados, con sus datos; el Generador elige un Gestor y le envía la solicitud; el Gestor decide y asigna el tratamiento viable. Si el Generador no solicita a nadie, cualquier Gestor vinculado puede tomar el residuo con 'Ofrecer mi tratamiento'."

## Contexto

Situación verificada el 2026-11-05:

- **El Generador escoge el tratamiento.** En el detalle de un residuo declarado, "Solicitar Evaluación de Tratamiento" abre un modal con tratamientos de sedes de Gestores, y el Generador debe escoger uno. Con eso se crea la evaluación, ya atada a ese tratamiento.
- **Eso va contra la normativa y las reglas de negocio.** Quien decide qué tratamiento es viable es el Gestor, después de revisar el residuo. El Generador solo debe escoger **a quién** le pide la evaluación.
- **El Subgestor también escoge el tratamiento.** Al reenviar un residuo a un Gestor, hoy el Subgestor elige el tratamiento de ese Gestor; esto también cambia.
- **Hay Generadores sin vínculo directo con un Gestor.** Muchos trabajan solo con un Subgestor, que a su vez tiene vínculo con uno o varios Gestores. Algunos de esos Gestores no usan EcoLink: son los "Gestores vinculados" que el Subgestor registra, y para ellos el Subgestor ya puede registrar la evaluación en su nombre (asignación delegada, Fase 2).
- **Para ese Generador, el Subgestor es su contraparte.** Ya es así en las Solicitudes de Servicio: la contraparte comercial es el intermediario. El Generador que trabaja con un Subgestor debe ver todo como si lo evaluara el Subgestor, aunque la evaluación técnica la haga un Gestor.
- **El resto del flujo existente no cambia:**
  - El estado del residuo lo gobierna la evaluación (2026-08-14).
  - Cualquier Gestor vinculado puede tomar un residuo con "Ofrecer mi tratamiento".
  - Con el residuo En Revisión, solo el Gestor que lo evalúa pide corrección (2026-11-05, `c3d39ab`).

Decisiones del usuario (2026-11-05):

1. **Gestor que declina (Q1, A).** La solicitud queda declinada con un motivo. El residuo sigue En Revisión si le quedan evaluaciones activas, o vuelve a Declarado si no, y se avisa a quien hizo la solicitud.
2. **Subgestor que reenvía (Q2, A).** Elige solo el Gestor; el tratamiento lo asigna el Gestor.
3. **Lista del modal (Q3, A, ampliada).** Muestra los Gestores con relación directa **y los Subgestores** con relación activa con el Generador. No muestra Gestores alcanzables solo a través de un Subgestor: el Generador le pide al Subgestor, y él reenvía.
4. **Visibilidad para el Generador.** Cuando el Generador pidió a un Subgestor, ve la evaluación como hecha por el Subgestor.
5. **Menú.** El menú "Gestores Vinculados" pasa a llamarse **"Gestores Externos Vinculados"**.

## User Scenarios & Testing *(mandatory)*

### User Story 1 - El Generador pide la evaluación a un Gestor o Subgestor vinculado (Priority: P1)

En el detalle de un residuo declarado, el Generador abre "Solicitar Evaluación". El modal lista sus contrapartes con relación activa, sean Gestores directos o Subgestores, cada una con razón social, NIT y su papel (Gestor o Subgestor). No muestra tratamientos ni sedes. El Generador elige una y envía la solicitud. El residuo pasa a En Revisión.

**Why this priority**: Corrige el incumplimiento normativo del lado del Generador.

**Independent Test**: Con un Generador vinculado a un Gestor directo y a un Subgestor, abrir el modal y comprobar que lista exactamente esas dos organizaciones con su papel, sin tratamientos. Enviar a cualquiera de ellas deja el residuo En Revisión con una solicitud pendiente sin tratamiento.

**Acceptance Scenarios**:

1. **Given** un Generador con un Gestor directo y un Subgestor vinculados, **When** abre el modal, **Then** ve ambos con razón social, NIT y papel, sin tratamientos ni sedes.
2. **Given** un Gestor que el Generador solo alcanza a través de su Subgestor, **When** abre el modal, **Then** ese Gestor no aparece.
3. **Given** una relación inactiva, **When** abre el modal, **Then** esa organización no aparece.
4. **Given** el modal, **When** elige una contraparte y envía, **Then** se crea una solicitud pendiente para ella, sin tratamiento, y el residuo pasa a En Revisión.
5. **Given** una solicitud activa a una contraparte, **When** el Generador intenta pedirle de nuevo a la misma, **Then** el sistema lo impide; **When** pide a otra contraparte distinta, **Then** se permite (evaluaciones en paralelo).

---

### User Story 2 - El Gestor decide y asigna el tratamiento (Priority: P1)

El Gestor que recibe una solicitud, sea directa del Generador o reenviada por un Subgestor, la ve en su lista como "pendiente de asignar tratamiento". Revisa el residuo y asigna un tratamiento de una de sus sedes. Desde ahí sigue el flujo existente: aprobación técnica y luego final.

**Why this priority**: Sin este paso, la solicitud no tiene salida.

**Independent Test**: Con una solicitud pendiente, entrar como TÉCNICO AMBIENTAL del Gestor, asignar un tratamiento propio y aprobar técnicamente. El residuo queda Clasificado.

**Acceptance Scenarios**:

1. **Given** una solicitud pendiente para el Gestor A, **When** un usuario de A con permiso para evaluar abre su lista, **Then** la ve como "pendiente de asignar tratamiento".
2. **Given** la solicitud, **When** el Gestor asigna un tratamiento activo de una sede propia, **Then** sigue el flujo existente de aprobación.
3. **Given** la solicitud, **When** intenta asignar un tratamiento de una sede de otra organización, **Then** el sistema lo rechaza.
4. **Given** una evaluación sin tratamiento, **When** alguien intenta aprobarla técnica o finalmente, **Then** el sistema lo impide.
5. **Given** una solicitud para el Gestor A, **When** un usuario de otro Gestor la intenta ver o modificar, **Then** el sistema lo rechaza.

---

### User Story 3 - El Subgestor atiende la solicitud del Generador (Priority: P1)

El Subgestor recibe la solicitud del Generador y la reenvía a uno de sus Gestores vinculados, eligiendo solo el Gestor:

- **Gestor que opera en EcoLink:** recibe una solicitud pendiente y asigna él el tratamiento (US2). Cuando lo asigna, el Subgestor recibe un aviso.
- **Gestor externo, que no opera en EcoLink:** el Subgestor registra la evaluación en su nombre con el tratamiento que ese Gestor definió fuera de la plataforma. Es la asignación delegada que ya existe.

**Why this priority**: Muchos Generadores solo tienen vínculo con un Subgestor. Sin esto, no podrían pedir evaluaciones.

**Independent Test**: El Generador pide a su Subgestor, el Subgestor reenvía a un Gestor de EcoLink y ese Gestor asigna el tratamiento. Comprobar que el Subgestor recibe el aviso y que el Generador ve la evaluación a nombre del Subgestor. Repetir con un Gestor externo, con asignación delegada.

**Acceptance Scenarios**:

1. **Given** una solicitud del Generador al Subgestor S, **When** un usuario de S abre sus evaluaciones, **Then** la ve como "pendiente de reenviar o atender".
2. **Given** esa solicitud, **When** S la reenvía eligiendo solo el Gestor G, que opera en EcoLink y tiene vínculo activo con S, **Then** G recibe una solicitud pendiente sin tratamiento.
3. **Given** S, **When** intenta reenviar a un Gestor sin vínculo activo con S, **Then** el sistema lo rechaza.
4. **Given** el reenvío a G, **When** G asigna el tratamiento, **Then** los usuarios de S que atienden solicitudes (ADMINISTRADOR y OPERACIONES) reciben un aviso.
5. **Given** una solicitud a S y un Gestor externo E vinculado a S, **When** S registra la evaluación en nombre de E con un tratamiento de E, **Then** queda registrada como hoy (asignación delegada), sin pasar por un usuario de E.
6. **Given** la solicitud a S, **When** S declina, **Then** aplica US5.

---

### User Story 4 - El Generador ve al Subgestor como su evaluador (Priority: P2)

Cuando el Generador pidió la evaluación a un Subgestor, en todo lo que ve de esa evaluación aparece el Subgestor como quien evalúa: pestaña Tratamientos del residuo, listado y detalle de evaluaciones, y avisos que recibe. El Gestor que de verdad evaluó no se le muestra, salvo donde la normativa exige identificarlo (ver Assumptions).

**Why this priority**: Lo pidió el usuario y refleja la relación comercial real del Generador. Va después de P1 porque requiere que el flujo exista.

**Independent Test**: Con una evaluación reenviada por S a G y ya con tratamiento asignado, entrar como Generador y comprobar que en sus pantallas de evaluación aparece S y no G.

**Acceptance Scenarios**:

1. **Given** una evaluación pedida a S y atendida por G, **When** el Generador abre la pestaña Tratamientos del residuo, **Then** ve a S como evaluador.
2. **Given** la misma evaluación, **When** el Generador recibe un aviso de avance (tratamiento asignado, aprobado o corrección pedida), **Then** el aviso nombra a S.
3. **Given** una evaluación pedida directamente a un Gestor G, **When** el Generador la ve, **Then** ve a G (sin cambio).
4. **Given** un residuo En Revisión con trabajo activo (solicitudes pendientes o reenviadas, o evaluaciones en curso), **When** el Generador abre el detalle del residuo, **Then** ve qué organizaciones lo están evaluando todavía, cada una con su estado (pendiente, reenviada, en evaluación). Si pidió a un Subgestor, ve al Subgestor y no al Gestor.
5. **Given** el mismo residuo, **When** lo abre el personal de EcoLink, **Then** ve las organizaciones reales que lo evalúan, incluida la cadena Subgestor → Gestor.

---

### User Story 5 - Gestor o Subgestor declina la solicitud (Priority: P2)

Si el Gestor o el Subgestor no tiene un tratamiento viable, declina la solicitud con un motivo, sin asignar tratamiento.

**Why this priority**: Sin esta salida, las solicitudes que nadie puede atender quedarían pendientes para siempre.

**Independent Test**: Declinar una solicitud pendiente con motivo y comprobar el estado del residuo y el aviso.

**Acceptance Scenarios**:

1. **Given** una solicitud pendiente y ninguna otra evaluación activa del residuo, **When** el destinatario declina con motivo, **Then** la solicitud queda declinada, el residuo vuelve a Declarado y quien la pidió (el Generador, o el Subgestor si fue un reenvío) recibe un correo con el motivo.
2. **Given** otra evaluación activa del mismo residuo, **When** se declina una solicitud, **Then** el residuo sigue En Revisión.
3. **Given** un reenvío de S a G declinado por G, **Then** el aviso le llega a S, que puede reenviar a otro Gestor o declinar ante el Generador. El Generador no recibe aviso hasta que S decida.

---

### User Story 6 - Avisos de solicitud (Priority: P2)

Al crearse o reenviarse una solicitud, el destinatario recibe un correo con el residuo y quién la pide.

**Why this priority**: Sin aviso, la solicitud depende de que el destinatario revise su lista. El diagrama canónico ya prevé este aviso (WF-WST-001, WasteSubmitted).

**Acceptance Scenarios**:

1. **Given** una solicitud del Generador a un Gestor o Subgestor, **When** se crea, **Then** los usuarios del destinatario que atienden solicitudes reciben un correo con el residuo y el Generador (Gestor: ADMINISTRADOR y TÉCNICO AMBIENTAL; Subgestor: ADMINISTRADOR y OPERACIONES).
2. **Given** un reenvío de S a G, **When** se crea, **Then** los usuarios de G reciben el correo nombrando a S como solicitante.
3. Nadie fuera del destinatario recibe el correo.

---

### User Story 7 - Menú "Gestores Externos Vinculados" (Priority: P3)

El menú lateral "Gestores Vinculados" del Subgestor pasa a llamarse "Gestores Externos Vinculados", igual que el título de su pantalla.

**Acceptance Scenarios**:

1. **Given** un usuario con acceso, **When** abre el menú lateral, **Then** ve "Gestores Externos Vinculados", que lleva a la misma pantalla.

---

### Edge Cases

- **Generador sin contrapartes vinculadas**: el modal informa que no tiene Gestores ni Subgestores vinculados y no deja enviar.
- **Organización que es Gestor y Subgestor del mismo Generador**: aparece una sola vez, como Gestor (criterio que ya existe para contrapartes).
- **Relación desactivada con una solicitud pendiente**: la solicitud se conserva y se puede atender; no se crean solicitudes nuevas.
- **Residuo que no está Declarado o En Revisión**: no se puede solicitar, igual que hoy.
- **Evaluaciones ya existentes**: se conservan como están; el cambio aplica a las solicitudes nuevas.
- **"Ofrecer mi tratamiento" del Gestor**: sin cambios.
- **Pedir corrección (WF-WST-014) con una solicitud pendiente**: la puede pedir el destinatario de la solicitud, como con cualquier evaluación activa. En un reenvío S→G, la pide G, y el aviso al Generador nombra a S (US4).

## Requirements *(mandatory)*

### Functional Requirements

**Solicitud del Generador**

- **FR-001**: El modal "Solicitar Evaluación" del Generador MUST listar solo sus Gestores y Subgestores con relación activa, con razón social, NIT y papel, y MUST NOT mostrar tratamientos ni sedes.
- **FR-002**: El sistema MUST crear la solicitud con solo el destinatario, sin tratamiento, y MUST rechazar cualquier tratamiento enviado por el Generador.
- **FR-003**: El sistema MUST rechazar una solicitud a una organización sin relación activa con el Generador.
- **FR-004**: El sistema MUST impedir una segunda solicitud activa del mismo residuo al mismo destinatario, y MUST permitir solicitudes simultáneas a destinatarios distintos.
- **FR-005**: Al crearse una solicitud, el residuo MUST pasar a En Revisión.

**Atención del Gestor**

- **FR-006**: El Gestor destinatario MUST ver la solicitud como "pendiente de asignar tratamiento", y ningún otro Gestor MUST poder verla ni modificarla.
- **FR-007**: Un usuario del Gestor destinatario con permiso para evaluar MUST poder asignar un tratamiento activo de una sede propia.
- **FR-008**: El sistema MUST impedir las aprobaciones técnica y final mientras la evaluación no tenga tratamiento.
- **FR-009**: Con tratamiento asignado, la evaluación MUST seguir el flujo existente, sin cambios.

**Atención del Subgestor**

- **FR-010**: El Subgestor destinatario MUST poder reenviar la solicitud eligiendo solo un Gestor con vínculo activo con él, sin tratamiento. Esto reemplaza el reenvío actual en que el Subgestor elegía el tratamiento.
- **FR-011**: Si el Gestor elegido no opera en EcoLink, el Subgestor MUST poder registrar la evaluación en su nombre (asignación delegada existente), indicando el tratamiento definido por ese Gestor.
- **FR-012**: Cuando el Gestor asigna tratamiento a una solicitud reenviada, el sistema MUST avisar a los usuarios del Subgestor que atienden solicitudes (ADMINISTRADOR y OPERACIONES).

**Visibilidad para el Generador**

- **FR-013**: Para una evaluación pedida a un Subgestor, todo lo que ve el Generador (pestaña Tratamientos, listado y detalle de evaluaciones, avisos, Solicitudes de Servicio y pestaña Actividad del residuo) MUST mostrar al Subgestor como evaluador y MUST NOT mostrar al Gestor, salvo en los documentos regulatorios (Assumptions).

- **FR-018**: Mientras el residuo esté En Revisión, el detalle del residuo MUST mostrar al Generador y al personal de EcoLink qué organizaciones lo siguen evaluando, con el estado de cada una. El Generador ve la contraparte visible (FR-013). EcoLink ve las organizaciones reales y la cadena de reenvío. Las solicitudes declinadas o asignadas y las evaluaciones rechazadas no cuentan como "evaluando".

- **FR-019** (usuario, 2026-11-05): EcoLink MUST NOT bloquear la asignación de un tratamiento por la compatibilidad entre las corrientes o códigos UN del residuo y las del tratamiento. Las corrientes del tratamiento sirven solo como **recomendación**, que MUST mostrarse a quien asigna (Gestor al asignar u ofrecer; Subgestor al registrar una evaluación externa) junto a cada tratamiento ("Compatible", "Sin restricción", "No coincide"). Motivo: la decisión técnica la toma el técnico ambiental con criterios que la aplicación no calcula (corrientes, características de peligrosidad, estado físico y otras condiciones).
- **FR-020**: Quién puede asignar qué. El Gestor asigna solo tratamientos activos de sus propias sedes. El Subgestor, en la evaluación externa, solo tratamientos activos de Gestores con los que tiene relación comercial activa, incluidos los Gestores externos que él registró.

**Declinar**

- **FR-014**: El destinatario MUST poder declinar una solicitud pendiente con motivo obligatorio. Tras declinar, el residuo MUST quedar En Revisión si le quedan evaluaciones activas o volver a Declarado si no, y MUST avisarse a quien hizo la solicitud.

**Avisos**

- **FR-015**: Al crearse o reenviarse una solicitud, MUST enviarse un correo a los usuarios del destinatario que atienden solicitudes (Gestor: permiso para evaluar tratamientos; Subgestor: permiso para solicitar evaluaciones, ADMINISTRADOR y OPERACIONES).

**Menú**

- **FR-016**: El menú y el título "Gestores Vinculados" MUST pasar a "Gestores Externos Vinculados".

**Sin cambios**

- **FR-017**: "Ofrecer mi tratamiento", la asignación delegada de EcoLink y las evaluaciones existentes MUST seguir funcionando como hoy.

### Key Entities *(include if feature involves data)*

- **Solicitud de evaluación**: pedido de evaluación de un residuo dirigido a un destinatario (Gestor o Subgestor). Guarda quién la pidió, el destinatario, cuándo, su estado (pendiente, reenviada, en evaluación con tratamiento, declinada con motivo) y, si fue reenviada, el Gestor al que se reenvió. El plan decide si es una entidad propia o una evaluación de tratamiento que admite estar temporalmente sin tratamiento.
- **Evaluación de tratamiento** (existente): hoy nace con un tratamiento. Con esta spec puede existir sin tratamiento mientras la solicitud está pendiente.
- **Relaciones comerciales** (existentes): Generador–Gestor, Generador–Subgestor y Subgestor–Gestor (con la marca "opera en EcoLink" del Gestor).

## Success Criteria *(mandatory)*

### Measurable Outcomes

- **SC-001**: En el 100 % de las solicitudes nuevas, el tratamiento lo define un Gestor (o el Subgestor en nombre de un Gestor externo), nunca el Generador.
- **SC-002**: Un Generador sin vínculo directo con ningún Gestor puede pedir y obtener una evaluación a través de su Subgestor.
- **SC-003**: En el 100 % de los casos de prueba, un Generador que pidió a un Subgestor no ve el nombre del Gestor evaluador en sus pantallas de evaluación.
- **SC-004**: El destinatario recibe el aviso de cada solicitud o reenvío en el 100 % de los casos en que tiene al menos un usuario que atiende solicitudes.
- **SC-005**: El Generador envía una solicitud en menos de 30 segundos desde el detalle del residuo.

## Assumptions

- **Documentos regulatorios**: manifiestos, certificados y demás documentos que exige la normativa RESPEL siguen identificando al Gestor que realmente trata el residuo. La ocultación al Generador (FR-013) aplica a las pantallas y avisos del flujo de evaluación, no a esos documentos. Confirmado por el usuario el 2026-11-05.
- El permiso para atender o reenviar solicitudes es el mismo que hoy permite evaluar tratamientos (ADMINISTRADOR y TÉCNICO AMBIENTAL).
- Los correos siguen el patrón de avisos existente: usuarios de la organización con un permiso y, si no hay ninguno, el correo de la organización.
- "Opera en EcoLink" es la marca ya existente del Gestor (`operates_in_platform`).
- El personal de EcoLink conserva sus capacidades actuales.
- La app móvil no está en alcance.

## Clarifications

### Session 2026-11-05

- Q: ¿Qué pasa cuando el Gestor declina? → A: Opción A. La solicitud queda declinada con motivo; el residuo sigue En Revisión si le quedan evaluaciones activas o vuelve a Declarado si no; se avisa a quien la pidió.
- Q: ¿El Subgestor que reenvía sigue escogiendo el tratamiento? → A: No (opción A). Elige solo el Gestor, y el Gestor asigna el tratamiento. Si el Gestor es externo, el Subgestor registra la evaluación en su nombre (asignación delegada).
- Q: ¿Qué contrapartes lista el modal del Generador? → A: Gestores con relación directa y también Subgestores con relación activa. No los Gestores alcanzables solo vía Subgestor: el Subgestor reenvía. El Generador que trabaja con un Subgestor ve todo como evaluado por el Subgestor.
- Adicional: el menú "Gestores Vinculados" pasa a "Gestores Externos Vinculados".
- Q: ¿Los documentos regulatorios (manifiestos, certificados) también ocultan al Gestor? → A: No. Siguen identificando al Gestor que trata el residuo; la ocultación aplica solo a pantallas y avisos del flujo de evaluación.
- Q: ¿Cuándo vuelve el residuo a Declarado? → A: Solo cuando no queda ninguna solicitud ni evaluación en curso; aplica al declinar y al rechazo técnico (corrige el comportamiento previo).
- Q: ¿Quién del Subgestor atiende y recibe avisos? → A: ADMINISTRADOR y OPERACIONES (`treatment_approvals.create`).
- Q: ¿Dónde más se oculta al Gestor? → A: también en Solicitudes de Servicio y en la pestaña Actividad del residuo.
- Adicional (usuario, 2026-11-05): con el residuo En Revisión, el Generador y EcoLink deben poder ver qué organización(es) lo siguen evaluando (FR-018).
- Adicional (usuario, 2026-11-05): no bloquear por compatibilidad de corrientes; mostrarla como recomendación al evaluar (FR-019). Límites de qué tratamientos asigna cada uno (FR-020).
- Q (revisión de seguridad): ¿Qué pasa con las solicitudes vivas cuando se pide corrección y el residuo vuelve a Borrador? → A: Se cierran solas con el motivo "Se pidió corrección del residuo"; al volver a declarar, el Generador pide de nuevo.
- Q: ¿Puede un Gestor tener a la vez una solicitud directa y una reenviada del mismo residuo? → A: Sí, son canales distintos (unicidad separada para raíces e hijas).
- Q: ¿Qué protege la ocultación? → A: Quién evalúa cada residuo **y también** con qué Gestores trabaja el Subgestor. Requiere ajustar el catálogo de preaprobados de la spec 004 para el Generador que llega a un Gestor solo vía Subgestor (US8, pendiente de diseño).
- Q: ¿Se acepta que la ocultación del Generador al Gestor de un reenvío sea imperfecta (la SDS y los nombres de archivo pueden traer su razón social)? → A: Sí, se acepta.
