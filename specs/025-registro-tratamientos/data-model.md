# Data Model: Registro de tratamientos (spec 025)

Migraciones `2026_11_29_00000{1..4}`.

1. `treatments.requires_evidence` boolean NOT NULL DEFAULT false.
2. `waste_treatment_executions`: id, uuid, code UNIQUE (`TRT-AAAA-000001`), organization_id (gestor), branch_id, treatment_id, branch_treatment_id, status CHECK, started_on date NULL, finished_on date NULL, method_applied varchar(200) NULL, observations text NULL, responsible_user_id, cancellation_reason varchar(500) NULL, version int, created_by, finalized_by, finalized_at, cancelled_by, cancelled_at, timestamps. CHECK `finished_on >= started_on`; CHECK estado/campos (FINALIZED ⇒ finished_on y finalized_at; CANCELLED ⇒ motivo).
3. `waste_treatment_execution_inputs`: id, execution_id FK CASCADE, weight_distribution_line_id FK RESTRICT, quantity_kg numeric(14,3) CHECK ≥ 0; UNIQUE (execution_id, weight_distribution_line_id).
4. `waste_treatment_outputs`: id, execution_id FK CASCADE, kind CHECK (SUBPRODUCT, RESULTING_WASTE), description varchar(300), quantity numeric(14,3) > 0, measurement_unit_id FK, destination varchar(300).
5. `waste_treatment_execution_files`: execution_id, file_id, uploaded_by, created_at; PK compuesta.
6. `waste_treatment_balance_closures`: id, weight_distribution_line_id UNIQUE, quantity_kg > 0, justification varchar(500), closed_by, created_at; solo inserción.

Triggers de inmutabilidad (R2). Workflow `TREATMENT_EXECUTION` (R3).

Saldo de una línea = `quantity_kg` − Σ inputs de ejecuciones FINALIZED − cierre.

## T002 — Verificación contra el código (2026-11-27)

- **`certificate_items` ↔ `weight_distribution_lines`**: por `certificate_item_sources` (PK `certificate_item_id` + `weight_distribution_line_id`, con `waste_service_request_item_id` y la copia de `quantity_kg`). Cada residuo del certificado suma sus líneas de distribuciones confirmadas no anuladas (`CertificateDraftBuilder::confirmedLines()`). Confirma R1/R4: el saldo se calcula por línea y el certificado exige saldo 0 en todas sus fuentes.
- **"Recibido el"**: la línea no guarda fecha. Sale de `weight_distribution_lines.unload_reception_group_item_id → unload_reception_group_items.unload_reception_group_id → unload_reception_groups.unload_reception_id → unload_receptions.weighed_at` (pesaje en planta, solo PLATFORM). Es el mismo dato que `certificate_items.first_received_on` (fecha en America/Bogota del primer `weighed_at`). Se muestra y se valida en esa zona horaria.
- **Gestor dueño**: `unload_reception_groups.gestor_organization_id` (= `branch_treatments.organization_id` de la evaluación del ítem), el mismo que emite el certificado (`certificates.gestor_organization_id`). Se exige además `unload_receptions.mode = 'PLATFORM'`. En los datos actuales coincide con `unload_receptions.receiving_organization_id`; si algún día difieren, manda el del grupo (el emisor del certificado).
- **Sede de la línea**: `unload_receptions.receiving_branch_id` (donde está físicamente el residuo). Puede diferir de la sede del tratamiento aprobado (`branch_treatments.branch_id` de la evaluación; p. ej. recepción 2 de la base local: recibida en la sede 35, aprobada en la 34). El tratamiento se valida contra `branch_treatments` del gestor en **esa sede**, con el `treatment_id` del grupo.
- **Tratamiento de la línea**: `unload_reception_groups.treatment_id`.
- **Sin contradicción con R1/R4.** Desvío de forma frente a §2: el estado no es `status VARCHAR CHECK` sino `treatment_execution_status_id` → `treatment_execution_statuses` (catálogo del motor, forma de `weight_distribution_statuses`, 4 códigos), igual que las specs 019–021; los CHECK de estado van sobre `finalized_at`/`cancelled_at`.
