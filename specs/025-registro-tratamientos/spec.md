# Feature Specification: Registro de tratamientos del gestor

**Feature Branch**: `main` (sin rama propia)

**Created**: 2026-11-27

**Status**: Draft

**Input**: User description: "Módulo Tratamientos (CU-039 Registrar etapa de tratamiento, CU-040 Finalizar tratamiento). Primera spec del módulo, con subproductos y residuos resultantes; el tratamiento externo (CU-041) queda para una spec aparte."

## Contexto

Hoy el residuo se recoge, se recibe y se pesa en la planta (spec 015). Si hace falta se concilia (spec 019), el peso se distribuye entre los generadores (spec 020) y se emite el certificado (spec 021).

Entre la recepción y el certificado no queda registro de **qué se le hizo al residuo**. El certificado pide a mano las fechas de tratamiento y el método de disposición, y la regla RN-128 (lo certificado debe cuadrar con lo tratado) quedó pendiente "hasta Tratamientos".

Esta spec permite que el gestor registre los **tratamientos** de los residuos que recibió:
- qué residuos trató, cuándo, cuánto y con qué método;
- qué subproductos y residuos resultantes salieron;
- las evidencias.

Al finalizar, el tratamiento queda inmutable. Para **emitir** un certificado, sus residuos deben estar tratados, y las fechas y el método se toman del tratamiento.

## Clarifications

### Session 2026-11-27

1. Q: ¿Sobre qué se registra un tratamiento? → A: **Por residuo distribuido**: cada residuo de cada generador con el peso que le asignó la distribución de pesos. Varios se pueden tratar juntos en un mismo tratamiento si la sede permite mezclar residuos para ese tratamiento.
2. Q: ¿Cómo se registran las etapas? → A: **Un registro único por tratamiento**: fechas de inicio y fin, cantidad, método y observaciones. Las etapas de un catálogo, con etapas obligatorias, quedan para una spec posterior.
3. Q: ¿El certificado exige el tratamiento finalizado? → A: **Solo para emitirlo**. El borrador sigue naciendo como hoy, al confirmarse la distribución. Para emitirlo, todos sus residuos deben estar tratados. Las fechas de tratamiento y el método de disposición se toman del tratamiento y ya no se escriben a mano.
4. Q: ¿Qué estados tiene un tratamiento? → A: **Cuatro**: Pendiente, En proceso, Finalizado y Anulado (con motivo). La validación y la certificación ya las cubre el certificado.
5. Q: ¿Quién registra y finaliza? → A: **Los mismos que firman certificados en el gestor**: Operaciones, Técnico ambiental y Administrador.
6. Q: ¿Qué pasa con lo que no se trata? → A: **Se trata por partes**. Un residuo puede repartirse entre varios tratamientos y la suma tratada nunca supera lo distribuido. Un residuo queda **tratado** cuando lo tratado en tratamientos finalizados iguala lo distribuido, o cuando se cierra el **saldo** con una justificación (por ejemplo, merma por humedad).
7. Q: ¿Se exigen evidencias? → A: **Según el tratamiento**. Cada tratamiento del catálogo indica si exige evidencia para finalizar; si no la exige, las evidencias son opcionales.
8. Q: ¿Entran los subproductos y los residuos resultantes? → A: **Sí**, como registro del tratamiento: tipo (subproducto o residuo resultante), descripción, cantidad y destino. No se crean como residuos nuevos del catálogo.
9. Q: ¿Entra el tratamiento externo (CU-041)? → A: **No**; queda para una spec aparte.
10. Q: ¿El staff de EcoLink ve los tratamientos? → A: **Sí, en solo lectura**, como con los certificados.
11. Q: ¿En qué sede se registra el tratamiento? → A: **Se elige entre las sedes del gestor** que tengan ese tratamiento habilitado y vigente; no tiene que ser la sede de recepción.
12. Q: ¿Se puede cerrar todo el saldo sin tratar nada? → A: **No**: el cierre exige al menos un tratamiento finalizado del residuo, para que todo residuo certificado tenga fechas y método reales.
13. Q: ¿Cómo se corrige un certificado revocado cuyos residuos ya se trataron? → A: Queda como **deuda en Linear** para una spec posterior.
14. Q: ¿Se puede finalizar un tratamiento fuera de la vigencia de la habilitación de la sede? → A: **No**. Al finalizar, el periodo del tratamiento (inicio a fin) debe caer dentro de la vigencia de la habilitación, y esta debe seguir activa (sin borrar, activa y con la sede activa). Si no, se rechaza indicando las fechas de vigencia.
15. Q: ¿Qué estado de tratamiento ve un gestor en una solicitud con ítems de varios gestores? → A: **Solo el de sus ítems**; los de otro gestor aparecen sin estado. El generador, su matriz, el Subgestor y el staff ven todos.

## User Scenarios & Testing *(mandatory)*

### User Story 1 - Ver lo pendiente de tratar (Priority: P1)

El usuario del gestor abre Tratamientos → Pendientes y ve los residuos recibidos en sus plantas cuya distribución de pesos está confirmada. Para cada uno ve el generador, la solicitud, el tratamiento aprobado, la sede, la cantidad distribuida, lo ya tratado y el saldo.

**Why this priority**: es la puerta de entrada al registro.

**Independent Test**: confirmar una distribución de pesos de un recorrido y abrir Pendientes: aparecen sus residuos con el saldo completo.

**Acceptance Scenarios**:

1. **Given** distribuciones confirmadas en sedes del gestor, **When** abre Pendientes, **Then** ve cada residuo con su saldo y puede filtrar por sede, tratamiento, generador y fechas de recepción.
2. **Given** un residuo con saldo cero o con el saldo cerrado, **When** abre Pendientes, **Then** ya no aparece; está en el historial de tratados.
3. **Given** un usuario de otra organización, **When** intenta ver los pendientes del gestor, **Then** no los ve y la API responde como inexistente.
4. **Given** una recepción en un gestor externo a la plataforma (modo externo de la spec 015), **When** se confirma su distribución, **Then** sus residuos no aparecen en Pendientes, porque los trata un tercero.

---

### User Story 2 - Registrar y finalizar un tratamiento (Priority: P1)

El usuario elige uno o varios residuos pendientes del mismo tratamiento y la misma sede y crea un tratamiento (queda En proceso). Registra:
- la fecha de inicio y, al terminar, la de fin;
- la cantidad tratada de cada residuo;
- el método aplicado;
- las observaciones;
- los subproductos y residuos resultantes;
- las evidencias.

Al finalizar, el tratamiento queda inmutable y descuenta el saldo.

**Why this priority**: es el registro que hoy no existe.

**Independent Test**: crear un tratamiento con dos residuos, registrar 800 kg de uno (de 1.000) y todo el otro, y finalizarlo. El primero queda con 200 kg de saldo y el segundo, tratado.

**Acceptance Scenarios**:

1. **Given** residuos pendientes del mismo tratamiento y sede, **When** crea un tratamiento con ellos, **Then** queda En proceso con la fecha de inicio. Si son residuos distintos y la sede no permite mezclar para ese tratamiento, se rechaza.
2. **Given** un tratamiento en proceso, **When** registra una cantidad mayor al saldo del residuo, **Then** se rechaza.
3. **Given** un tratamiento cuyo catálogo exige evidencia, **When** intenta finalizar sin ninguna, **Then** se rechaza con el motivo.
4. **Given** un tratamiento completo, **When** lo finaliza con la fecha de fin (no anterior al inicio ni futura, no anterior a la recepción), **Then** queda Finalizado, inmutable, y descuenta el saldo de cada residuo.
5. **Given** un tratamiento en proceso, **When** lo anula con motivo, **Then** queda Anulado y no descuenta nada.
6. **Given** un residuo con saldo, **When** el usuario cierra el saldo con una justificación, **Then** el residuo queda tratado y la justificación queda registrada y auditada.

---

### User Story 3 - El certificado toma lo tratado (Priority: P1)

Al emitir un certificado, el sistema exige que todos sus residuos estén tratados. Las fechas de tratamiento (desde la primera fecha de inicio hasta la última de fin) y el método de disposición se toman de los tratamientos finalizados.

**Why this priority**: cierra RN-128 y evita que las fechas del certificado se escriban a mano.

**Independent Test**: con un certificado en borrador cuyos residuos aún tienen saldo, intentar emitir → se rechaza indicando qué falta. Finalizar los tratamientos → el borrador muestra las fechas y el método tomados de ellos y se emite.

**Acceptance Scenarios**:

1. **Given** un borrador con algún residuo sin tratar, **When** intenta emitir, **Then** se rechaza y se listan los residuos pendientes con su saldo.
2. **Given** residuos tratados, **When** abre el borrador, **Then** ve las fechas y el método de los tratamientos en solo lectura, con enlace a cada tratamiento.
3. **Given** certificados ya emitidos antes de esta spec, **When** se despliega, **Then** no cambian.
4. **Given** un residuo tratado en dos tratamientos con métodos distintos, **When** abre el borrador, **Then** el método muestra ambos, sin repetir.

---

### User Story 4 - Consultar tratamientos (Priority: P2)

El usuario del gestor ve la lista de tratamientos (filtrable por estado, sede, tratamiento y fechas) y el detalle de cada uno: residuos y cantidades, subproductos, evidencias e historial. El generador ve, en el detalle de su solicitud, si sus residuos ya fueron tratados y cuándo; no ve las evidencias internas del gestor.

**Why this priority**: trazabilidad; viene después del registro.

**Independent Test**: abrir un tratamiento finalizado: muestra todo en solo lectura con su historial de estados. Como generador, abrir la solicitud: muestra "Tratado" con la fecha.

**Acceptance Scenarios**:

1. **Given** tratamientos del gestor, **When** abre la lista, **Then** los ve con su estado, sede, tratamiento, fechas y cantidad total, con filtros.
2. **Given** un tratamiento, **When** abre el detalle, **Then** ve residuos, cantidades, método, observaciones, subproductos, evidencias e historial de estados.
3. **Given** un generador o un Subgestor, **When** abre su solicitud, **Then** ve por residuo si está pendiente de tratar, en proceso o tratado, con las fechas.

---

### Edge Cases

- **Distribución anulada** (spec 020) después de tratar: no se puede anular una distribución mientras alguno de sus residuos tenga un tratamiento en proceso o finalizado.
- **Tratamiento con residuos de varios generadores y solicitudes**: permitido si la mezcla está autorizada; cada residuo descuenta su propio saldo.
- **Cierre de saldo**: solo para el saldo restante; no se puede revertir. Para corregirlo hay que revocar el certificado y reabrir con el Administrador de EcoLink (fuera de alcance: queda registrado como deuda).
- **Revocación de un certificado** (spec 021): no reabre los tratamientos; el nuevo borrador toma los mismos.
- **Unidades**: todas las cantidades en kg, igual que la distribución.
- **Sede sin el tratamiento habilitado** al momento de tratar: se rechaza.

## Requirements *(mandatory)*

### Functional Requirements

**Pendientes**

- **FR-001**: Son pendientes de tratar los residuos de distribuciones de pesos **confirmadas** de recepciones en plataforma del gestor que aún tienen **saldo**. El saldo es lo distribuido menos lo tratado en tratamientos finalizados menos el saldo cerrado (RN-TRT-015).
- **FR-002**: La lista se puede filtrar por sede, tratamiento, generador y fechas de recepción, y solo muestra la organización del usuario.

**Tratamiento**

- **FR-003**: Un tratamiento agrupa uno o varios residuos pendientes del **mismo tratamiento del catálogo**, en una **sede del gestor elegida por el usuario** (Clarification 11). Residuos distintos solo se mezclan si la sede lo permite para ese tratamiento (RN-TRT-016). La sede debe tener el tratamiento habilitado y vigente (RN-TRT-017).
- **FR-004**: Registra fecha de inicio, fecha de fin, cantidad tratada por residuo en kg, método aplicado, observaciones y responsable (RN-TRT-018, RN-TRT-020, RN-TRT-025).
- **FR-005**: La cantidad tratada de un residuo, sumada a lo ya tratado y cerrado, **nunca supera lo distribuido** (RN-TRT-019, RN-067).
- **FR-006**: Registra **subproductos y residuos resultantes** con tipo, descripción, cantidad, unidad y destino (RN-TRT-022, RN-TRT-023). No se crean como residuos del catálogo.
- **FR-007**: Permite adjuntar **evidencias**. Si el tratamiento del catálogo las exige, no se puede finalizar sin al menos una (RN-TRT-024, RN-TRT-032).
- **FR-008**: Los estados son Pendiente, En proceso, Finalizado y Anulado y se gestionan por el motor de workflow. Finalizado es inmutable (RN-TRT-026, RN-TRT-037). Anular exige motivo (RN-199).
- **FR-009**: Al finalizar se exige la fecha de fin, que no puede ser anterior al inicio, a la recepción en planta de sus residuos ni posterior a hoy; el periodo debe caer en la vigencia de la habilitación activa (Clarification 14). Se exigen cantidades mayores que 0 en cada residuo y las evidencias requeridas.
- **FR-010**: El **cierre de saldo** de un residuo exige una justificación y al menos un tratamiento finalizado del residuo con cantidad (Clarification 12), deja el residuo tratado y queda auditado.

**Certificado**

- **FR-011**: Para **emitir** un certificado, todos sus residuos deben estar tratados (RN-TRT-039, RN-128). Si no, se rechaza listando los pendientes.
- **FR-012**: Las fechas de tratamiento del certificado (la primera fecha de inicio y la última de fin) y el método de disposición (la lista de métodos aplicados) se toman de los tratamientos finalizados de cada residuo y dejan de editarse a mano. Esto reemplaza la Clarification 12 y el FR-006 de la spec 021 para los certificados nuevos.
- **FR-013**: No se puede anular una distribución de pesos con residuos en tratamientos En proceso o Finalizado.
- **FR-014**: Los certificados emitidos antes del despliegue no cambian. Los borradores existentes pasan a exigir tratamiento para emitirse.

**Consulta y acceso**

- **FR-015**: Lista y detalle de tratamientos con historial de estados, para el gestor dueño.
- **FR-016**: El generador y el Subgestor ven en su solicitud el estado de tratamiento de cada residuo (pendiente, en proceso o tratado) y sus fechas, pero no las evidencias ni las observaciones internas. El gestor destino solo ve el de sus ítems (Clarification 15).
- **FR-017**: Permisos propios: consultar, registrar y finalizar, y cerrar saldo. Los tienen Operaciones, Técnico ambiental y Administrador de organizaciones con el rol de negocio gestor. El staff de EcoLink consulta en solo lectura (Clarification 10). Para cualquier otro usuario, el contenido responde como inexistente.
- **FR-018**: Menú **Tratamientos** (Pendientes y Tratamientos) para quien tiene el permiso de consultar.

### Key Entities *(include if feature involves data)*

- **Tratamiento** (ejecución): sede, tratamiento del catálogo, estado, fechas, método, observaciones, responsable y motivo de anulación.
- **Residuo del tratamiento**: el residuo distribuido (línea de la distribución) con su cantidad tratada.
- **Subproducto o residuo resultante**: tipo, descripción, cantidad, unidad y destino.
- **Evidencia**: archivo adjunto.
- **Cierre de saldo**: residuo, cantidad cerrada, justificación, usuario y fecha.

## Trazabilidad con el canon

| Canon | Qué dice | Qué hace esta spec |
|---|---|---|
| CU-039 (etapas) | Registrar etapas de un catálogo, con resultado por etapa | **Registro único** por tratamiento (Clarification 2); etapas catalogadas después |
| CU-040.2 | Exigir etapas obligatorias | Fuera (sin catálogo de etapas) |
| CU-040.6 y .7 | Destino final y cantidad final tratada | Método por tratamiento; la cantidad certificada sigue siendo la distribuida, cuadrada con lo tratado más el saldo cerrado |
| CU-040.11, RN-TRT-039 | Certificar solo con tratamiento finalizado | Solo para **emitir** (Clarification 3) |
| D-TRT-04 (7 estados) | PEND → PROG → PROC → FIN → VAL → CERT_A → CERT | **4 estados** (Clarification 4); validación y certificación quedan en el certificado |
| `waste_treatment_execution_inputs` → `manifest_unload_items` | Entrada por ítem de manifiesto de descargue | Entrada por **línea de distribución de pesos** (lo construido en las specs 015 y 020) |
| RN-TRT-023, RN-075/076 | Residuo resultante dado de alta como corriente nueva | Registro descriptivo (Clarification 8) |
| CU-041 | Tratamiento externo | Fuera (Clarification 9) |
| Matriz §17 (candidatos) | OPERACIONES y TECNICO_AMBIENTAL | Operaciones, Técnico ambiental y Administrador del gestor (Clarification 5) |

## Success Criteria *(mandatory)*

### Measurable Outcomes

- **SC-001**: El 100 % de los certificados emitidos después del despliegue tienen todos sus residuos tratados y fechas tomadas de los tratamientos.
- **SC-002**: Ningún residuo queda con más cantidad tratada que la distribuida (0 casos en pruebas, también con registros simultáneos).
- **SC-003**: El usuario registra y finaliza un tratamiento de 5 residuos en menos de 3 minutos.
- **SC-004**: Ningún tratamiento finalizado puede modificarse (0 casos en pruebas).

## Assumptions

- La cantidad del certificado sigue siendo la distribuida. Se cumple RN-128 porque lo tratado más el saldo cerrado iguala lo distribuido.
- El método aplicado se elige del método del tratamiento del catálogo o se escribe; se imprime en el certificado.
- La marca "exige evidencia" es nueva en el catálogo de tratamientos y arranca en falso para todos; la cambia el staff de EcoLink (catálogo global).
- **Fuera de alcance**: etapas catalogadas, tratamiento externo (CU-041), almacenamiento (CU-075–077), reapertura de tratamientos finalizados, reversión del cierre de saldo, móvil.
