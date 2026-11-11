# Implementation Plan: Manifiesto de cargue en PDF firmado por el Generador

**Branch**: `013-manifiesto-cargue-pdf` (se trabaja sobre `main`, como en las specs 004–012b) | **Date**: 2026-11-10 | **Spec**: [spec.md](spec.md)

**Input**: Feature specification from `specs/013-manifiesto-cargue-pdf/spec.md`

## Summary

El manifiesto de cargue deja de ser una marca de fecha y pasa a ser un documento firmado en pantalla, con PDF inmutable, huella, correo con adjunto y conservación de 5 años. Sigue siendo uno por recolección (`manifest_loads` por `transport_schedule_id`) y cierra el flujo de la Solicitud de Cargue (specs 011 y 012).

**Enfoque técnico** (detalle en [research.md](research.md)):
- **Generación automática (R2)**: `CollectionRouteExecution::collect()` llama, dentro de su transacción, a un servicio nuevo `ManifestLoadIssuer`. Este crea el manifiesto ya en `GENERATED`, con las cantidades reales y solo las líneas con cantidad mayor que 0, y congela una **instantánea** de los datos (`content_snapshot`). La creación manual (`ManifestLoadController::store()`) se conserva solo para programaciones sin recorrido (FR-003) y rechaza las de un recorrido.
- **Firmas (R3)**: tabla nueva `manifest_load_signatures` (una fila por rol, solo inserción). La imagen es un PNG validado y recodificado con GD en el servidor y se guarda en `files` (`MANIFEST_LOAD` / `SIGNATURE`). El orden es encargado → conductor. Cada firma guarda la huella del contenido que firmó. El endpoint `POST /manifest-loads/{id}/signatures` reemplaza al `POST /sign` sin imagen. Concurrencia con `manifest_loads.version` → 409.
  - **En sitio**: el transportador (o el personal de EcoLink) registra las dos firmas.
  - **Remota (P9, decisión del usuario)**: un usuario del Generador con `manifest_loads.sign` firma **solo como encargado** desde su cuenta, con el mismo pad y su nombre y documento precargados. Queda `capture_mode = REMOTE` con `recorded_by`. El conductor firma siempre en sitio.
- **Número (R8, P5, decisión del usuario)**: consecutivo `MAN-{año}-{000123}` por organización transportadora y año, tomado de la tabla `document_sequences` con `INSERT … ON CONFLICT DO UPDATE … RETURNING` dentro de la transacción que crea el manifiesto. Los manifiestos existentes conservan su número aleatorio.
- **PDF y huella (R1)**: el PDF se genera **una sola vez**, sincrónicamente, al guardar la segunda firma, con `barryvdh/laravel-dompdf` 3.1.2 y `dompdf/dompdf` ^3.1.6 en configuración endurecida. Antes de eso, la pantalla muestra una vista previa HTML (React) armada con la instantánea; no se guardan borradores en PDF.
  - Impresa en el PDF: la **huella del documento** (`document_hash`), un SHA-256 de los datos canónicos (instantánea + firmas + huella de cada imagen).
  - En `files.file_hash_sha256`: el SHA-256 de los bytes del PDF guardado. Las descargas sirven esos bytes y nunca regeneran.
- **Anulación (R2.4, RN-195)**: estado nuevo `VOIDED` ("Anulado"). Corregir cantidades de una recolección ya Recogida (endpoint nuevo `correct-quantities`, con confirmación explícita) anula el manifiesto vigente (`is_active = false`, libera `manifest_loads_active_unique`), lo enlaza con `replaced_by_manifest_load_id` y genera uno nuevo. Cancelar una programación con manifiesto también lo anula (FR-012).
- **Bloqueo RN-193 (R4)**: `CollectionRouteExecution::unload()` rechaza con 422 si alguna recolección Recogida de ese descargue no tiene su manifiesto `SIGNED` (o `IN_TRANSIT`), y lista parada, Generador, sede y número.
- **Correo (R5)**: `ManifestLoadSignedNotification` en cola, despachada con `DB::afterCommit`, con el PDF adjunto mediante `Attachment::fromStorageDisk()`, que se lee al enviar y se verifica contra su hash. El registro va en `manifest_load_deliveries` y `manifest_load_delivery_recipients`, con el mismo patrón que la spec 010 (`plant_reception_schedule_notification_*`). Hay reenvío manual.
- **Conservación (R6)**: `manifest_loads.retention_until` (firma + 5 años) y estado derivado `retention_expired`. No se usa `files.expires_at`. Nada se borra: `FileController` rechaza borrar o subir archivos de `MANIFEST_LOAD`, y un trigger impide cambiar el PDF y las firmas. Listado de vencidos solo para el personal de EcoLink.
- **Acceso (R7)**: `ManifestLoad::isAccessibleBy()` suma la planta receptora y el Gestor de la cadena (solo si la 012 ya le muestra esa recolección). Un *presenter* arma la respuesta y, fuera del flujo directo, nunca expone la planta (D9/D10). Hay un único PDF, que no lleva la planta cuando el flujo no es directo (P1, aceptada por el usuario).
- **Web (R10)**: `signature_pad@5.1.4` (exacta) en un componente `"use client"`; panel de firma en dos pasos tras "Recogido" y en el detalle del manifiesto; diálogo de corrección con confirmación; tarjetas de firmas, envíos y conservación; listado de vencidos para el personal de EcoLink.

## Technical Context

**Language/Version**: PHP 8.4 / Laravel 13; TypeScript / React 19 / Next.js 16 (Solito)

**Primary Dependencies**:
- **Backend**: Sanctum, el motor de Workflow propio (`MANIFEST_LOAD`), Notifications en cola con la plantilla EcoLink 360 (`MailBlock`) y GD (ya instalado en el contenedor: `gd` con PNG, verificado el 2026-11-10). Se agregan **`barryvdh/laravel-dompdf` 3.1.2** y **`dompdf/dompdf` ^3.1.6**, aprobados por el usuario el 2026-11-10 y verificados por stack-advisor.
- **Web**: shadcn/ui, Tailwind, `ConflictError` y `ContactSearchSelect`. Se agrega **`signature_pad` 5.1.4**, versión exacta y aprobada.

**Storage**: PostgreSQL 17 con migraciones aditivas:
- columnas nuevas en `manifest_loads` (instantánea, huellas, versión, anulación, conservación, plantilla) y `generator_signer_person_id` pasa a NULL-able;
- tablas nuevas `manifest_load_signatures` (con `capture_mode`), `manifest_load_deliveries`, `manifest_load_delivery_recipients` y `document_sequences` (P5);
- triggers de inmutabilidad;
- el estado `VOIDED` y sus transiciones en los seeders.

Los archivos van en el disco `manifests` (local privado hoy, S3 después) a través de `Storage::disk()`.

**Testing**: Pest (Feature y Unit), Vitest + Testing Library (`vi.mock('signature_pad')`)

**Target Platform**: web (panel admin), usable en celular y tablet

**Project Type**: monorepo web

**Performance Goals**:
- SC-001: de "Recogido" a manifiesto firmado en menos de 2 min en un celular. Generar el PDF tarda menos de 2 s y es síncrono en la segunda firma.
- SC-004: correo en menos de 5 min, en cola, con 3 intentos.
- PDF de menos de 1 MB con 30 líneas y dos firmas.

**Constraints**:
- **Inmutabilidad (RN-MAN-019)**: un PDF guardado no se regenera ni se reemplaza. Una corrección crea un manifiesto nuevo.
- **Aislamiento (SC-005)**: un Generador no ve los manifiestos de otro, ni siquiera en el mismo recorrido. Fuera del flujo directo, ni la pantalla ni el PDF del Generador muestran la planta.
- **Seguridad del PDF**: nada que escriba el usuario llega como HTML (Blade `{{ }}`); las firmas son PNG recodificados en el servidor y se pasan como data-URI; sin PHP, JavaScript ni recursos remotos en dompdf.
- **Convivencia (FR-003, FR-033 de la 012)**: el flujo viejo de programaciones sin recorrido sigue funcionando, ahora con firma en pantalla y PDF.

**Scale/Scope**: unas 7 migraciones y 2 seeders ajustados; 4 servicios nuevos (`ManifestLoadIssuer`, `ManifestLoadPdfRenderer`, `ManifestLoadDeliveryService`, `DocumentSequence`), 2 ajustados (`ManifestLoadSignatureService` y `ManifestLoadWorkflowService`) y un validador de firma; 1 notificación y 1 listener; 3 controladores ajustados (`ManifestLoad`, `CollectionRoute`, `File`); 1 componente web nuevo de firma, 4 o 5 componentes de detalle y 3 pantallas ajustadas (detalle del manifiesto, editor del recorrido y listado).

## Constitution Check

| Principio | Estado |
|---|---|
| I. Esquema como fuente de verdad | ✅ Se revisaron `esquema-bd` (`manifest_loads`, `manifest_load_items`, `manifest_statuses`, `files`, `notification_deliveries`) y las migraciones reales. Los gaps están declarados en `data-model.md`: tres tablas nuevas, el estado `VOIDED`, columnas nuevas, `generator_signer_person_id` NULL-able y `notification_deliveries`, que figura en el skill pero no está construida. Al cerrar se actualiza la skill. |
| II. Trazabilidad | ✅ Se citan FR-001 a FR-022, SC-001 a SC-006, RN-180, RN-192 a RN-196, RN-MAN-012 a RN-MAN-022, CU-031.10, CU-031.11, CU-032.3, CU-032.5, CU-032.6, CU-032.10, CU-034.12, D9/D10 y D-MAN-01/03. |
| III. No reinterpretación | ✅ Las decisiones 1 a 7 y FR-006 son del usuario y no se reabren. Las desviaciones y decisiones de negocio nuevas van abajo, en "Para el usuario"; el usuario las respondió el 2026-11-10 (ver "Decisiones del usuario sobre P1–P12"). |
| IV. TDD | ✅ Cada tarea empieza con el test que falla. |
| V. Seguridad | ✅ Toca autorización entre organizaciones, la máscara de la planta, la subida de imágenes, la generación de PDF (superficie de inyección), datos personales (documento, firma, IP) y archivos inmutables. `especialista-seguridad` revisa el MVP y el cierre. |
| Dependencias nuevas | ✅ `barryvdh/laravel-dompdf` 3.1.2 + `dompdf/dompdf` ^3.1.6 y `signature_pad` 5.1.4: el usuario las aprobó el 2026-11-10 y stack-advisor las verificó. |

**Resultado**: pasa. Se re-evaluó después del diseño y no hubo cambios.

## Para el usuario (antes de implementar)

Son desviaciones de la spec o decisiones de negocio que **no se toman aquí**. Cada una trae una propuesta por defecto, marcada en `tasks.md` donde aplica. **Ya respondidas**: la tabla queda como registro de lo que se propuso; lo que vale es la sección siguiente, "Decisiones del usuario sobre P1–P12 (2026-11-10)". P5 y P9 cambiaron respecto a la propuesta.

| # | Punto | Propuesta por defecto | Alternativa |
|---|---|---|---|
| **P1** | **Un solo PDF y la planta.** FR-018 oculta la planta al Generador en la cadena y en la delegada, pero el manifiesto es un documento legal único y lo descargan también el transportador y la planta. | **Un único PDF.** Cuando el flujo no es directo, ese PDF nunca lleva el nombre ni la dirección de la planta: dice "Planta de destino: asignada por el transportador". El transportador y la planta ven la planta en la pantalla, no en el PDF. | Dos PDF con huellas distintas: el completo y la "copia del Generador". Duplica la evidencia y obliga a explicar cuál es el original. |
| **P2** | **Estado "Anulado".** El catálogo tiene "Cancelado" (D-MAN-01) y la spec habla de "Anulado". | Estado nuevo **`VOIDED` "Anulado"**, final, para los manifiestos reemplazados por una corrección o anulados al cancelar la programación; conserva el PDF y el enlace al reemplazo. "Cancelado" queda para la cancelación manual del flujo viejo antes de firmar. | Reutilizar "Cancelado" y sembrar `SIGNED → CANCELLED`. Mezcla "nunca valió" con "valió y se reemplazó". |
| **P3** | **Corregir antes de completar las firmas.** FR-011 habla del manifiesto Firmado. | Corregir cantidades **anula el manifiesto vigente en cualquier estado** (Generado, Parcialmente firmado o Firmado) y genera uno nuevo. Pide confirmación siempre que ya haya al menos una firma. | Si no hay firmas, actualizar las líneas en el mismo manifiesto. Deja un manifiesto cuyo contenido cambió después de generado. |
| **P4** | **Hasta cuándo se corrige.** La spec no lo limita. | Solo con el recorrido **En ruta** y **antes de marcar "Descargado"** el descargue asignado. Después las cantidades ya pasaron a la Solicitud de Descargue de la planta (spec 012). | Permitirlo después del descargue. Habría que reabrir la Solicitud de Descargue y el manifiesto de descargue, y queda fuera de alcance. |
| **P5** *(cambiada)* | **Número del manifiesto.** La spec asume un "consecutivo legible con el mismo estilo de los demás códigos", pero todos los códigos del sistema son `PREFIJO-{org}-{8 aleatorios}` (`MAN-`, `PRG-`, `RUTA-`, `SOL-`) y no son consecutivos. | **Conservar `MAN-{org}-{8 aleatorios}`**, como hoy: mismo estilo, sin contención por un contador y sin cambiar D-MAN-03. | Consecutivo por organización y año (`MAN-2026-000123`), con una tabla de secuencias. Es legible, pero se desvía del estilo actual. |
| **P6** | **Conservación de los anulados.** La spec fija 5 años desde la firma, y un anulado puede no haberse firmado nunca. | Firmado o anulado después de firmar: **firma + 5 años**. Anulado sin firma completa: **anulación + 5 años**. | No darles fecha (se conservan sin vencer nunca). |
| **P7** | **Quién reenvía el correo (FR-017).** | El **transportador** (Logística y Administrador de la organización que programa) y el **personal de EcoLink**. El Generador no reenvía. Se reenvía a un destinatario o a todos los actuales. | Que también pueda el Administrador del Generador. |
| **P8** | **Correo del encargado no registrado.** FR-006 pide solo nombre y documento. | **Sin campo de correo**: el envío queda "sin correo" para él (escenario US3-2). | Un campo opcional de correo para el encargado no registrado. Sería un dato personal que no se guarda en ningún contacto. |
| **P9** *(cambiada)* | **Firma desde la cuenta del Generador.** Hoy un usuario del Generador puede "firmar como generador" desde su sesión. FR-020 deja la firma solo a la organización que programa. | **Se retira**: solo Logística y Administrador de la organización que programa (o el personal de EcoLink) registran las dos firmas. El Generador solo consulta y descarga. | Conservar la firma remota del Generador además de la firma en sitio. |
| **P10** | **Evidencia técnica de cada firma.** | Guardar **IP y user agent** del dispositivo, además de lo que pide FR-006, con la misma conservación del manifiesto. Refuerza la firma electrónica simple. Son datos personales (Ley 1581): solo se muestran al personal de EcoLink. | No guardarlos. |
| **P11** | **"En tránsito" en recorridos.** | En el flujo con recorrido el manifiesto queda **Firmado** (sin pasar a En tránsito), y el descargue acepta Firmado o En tránsito. `startTransit` sigue solo para el flujo viejo. | Pasar a En tránsito automáticamente al firmar o al salir de la sede. |
| **P12** | **Cantidades en el flujo viejo (FR-003).** Las programaciones sin recorrido no tienen "Recogido". | Su manifiesto sigue usando las cantidades **programadas**, como hoy, con la firma y el PDF nuevos. | Pedir las cantidades reales al generar el manifiesto. |

## Decisiones del usuario sobre P1–P12 (2026-11-10)

Respondidas por el usuario el 2026-11-10. Se aceptan las propuestas por defecto salvo en **P5** y **P9**, que cambian. No se reabren.

| # | Decisión |
|---|---|
| **P1** | Aceptada. **Un solo PDF**; cuando el flujo no es directo no lleva la planta ("Planta de destino: asignada por el transportador"). |
| **P2** | Aceptada (técnica). Estado nuevo `VOIDED` "Anulado", final. "Cancelado" queda para el flujo viejo antes de firmar. |
| **P3** | Aceptada. Corregir **siempre anula** el manifiesto vigente, en cualquier estado, y genera uno nuevo. Pide confirmación si ya hay al menos una firma. |
| **P4** | Aceptada. Solo se corrige con el recorrido En ruta y **antes de "Descargado"**. |
| **P5** | **Cambia.** Número **consecutivo** `MAN-{año}-{000123}` por organización transportadora y por año (detalle abajo). |
| **P6** | Aceptada (técnica). Firma + 5 años; anulado sin firma completa: anulación + 5 años. |
| **P7** | Aceptada. Reenvían el transportador (Logística y Administrador) y el personal de EcoLink. El Generador no reenvía. |
| **P8** | Aceptada. No se pide el correo del encargado no registrado: queda "sin correo". |
| **P9** | **Cambia.** Se **mantiene la firma remota del Generador** como encargado, además de la firma en sitio (detalle abajo). |
| **P10** | Aceptada. Se guardan IP y user agent de cada firma, visibles solo para el personal de EcoLink. |
| **P11** | Aceptada (técnica). En recorridos el manifiesto queda Firmado; el descargue acepta Firmado o En tránsito. |
| **P12** | Aceptada (técnica). El flujo viejo usa las cantidades programadas. |

### P5 — Número consecutivo (research R8, data-model `document_sequences`)

- **Formato**: `MAN-{año}-{NNNNNN}`, con el número relleno con ceros a 6 dígitos (`MAN-2026-000123`). Si una organización pasara de 999.999 en un año, el número crece a 7 dígitos sin romper nada.
- **Alcance**: un contador por **organización transportadora** (`carrier_organization_id` = `tenant_organization_id`) y por año.
- **Año**: el de la **generación del número**, es decir, el momento en que se crea el registro del manifiesto (al marcar "Recogido" en el recorrido o al crear el borrador en el flujo viejo), calculado en la **zona horaria de la organización transportadora** (`organizations.timezone`, por defecto America/Bogota). Una recolección del 31-12 a las 23:30 en Bogotá (04:30 UTC del 1-1) toma el año de Bogotá.
- **Reinicio**: el contador **se reinicia cada año**; el primer manifiesto de cada año y organización es el `000001`. Es consecuencia de que el año va en el número (*propuesta; confirmar con el usuario*).
- **Mecanismo**: tabla `document_sequences (organization_id, sequence_code, year, last_value)` con PK compuesta. Dentro de la transacción que crea el manifiesto: `INSERT … VALUES (:org, 'MANIFEST_LOAD', :year, 1) ON CONFLICT (organization_id, sequence_code, year) DO UPDATE SET last_value = document_sequences.last_value + 1 RETURNING last_value`. El bloqueo de fila dura hasta el commit, así que dos transacciones concurrentes de la misma organización y año se serializan y nunca reciben el mismo valor. Si la transacción se revierte, el incremento también: no quedan huecos por errores.
- **Reemplazo**: el manifiesto que reemplaza a uno anulado toma un **número nuevo** de la secuencia (del año en que se genera el reemplazo) y queda enlazado al anterior con `replaced_by_manifest_load_id`.
- **Existentes**: los manifiestos que ya existen **conservan su número aleatorio** (`MAN-{org}-{8}`). No hay *backfill*. No pueden chocar con los nuevos: el segundo segmento de los viejos es el id de la organización y el tercero tiene 8 caracteres, y los nuevos llevan 6 dígitos.
- **D-MAN-03**: se mantiene `UNIQUE (tenant_organization_id, manifest_number)` sin cambios. Como el número nuevo ya no lleva la organización, **dos transportadores tienen el mismo `MAN-2026-000001`**: el número es único por organización, no global. Por eso la búsqueda por número del personal de EcoLink, el correo y el PDF muestran siempre el número junto al transportador.
- **Flujo viejo**: el número se asigna al crear el borrador (`DRAFT`), como hoy. Un borrador cancelado conserva su número (no se reutiliza).

### P9 — Firma remota del Generador (spec FR-020, research R3.6, contracts)

- **Quién**: un usuario de la organización Generadora (dueña de `generator_branch_id`) con `manifest_loads.sign` puede firmar **solo el rol de encargado** (`GENERATOR_REPRESENTATIVE`) desde su propia cuenta. La firma en sitio que registra el transportador (o el personal de EcoLink) sigue igual.
- **Conductor**: firma **solo en sitio**, registrado por el transportador. Un usuario del Generador que intenta el rol `DRIVER` → 403.
- **Pad**: el mismo componente (trazo, nombre y documento). Por defecto, nombre y documento vienen precargados con la persona del usuario logueado (`users.person_id`), y puede ajustarlos. Sin cambios, se envía su `person_id`; si los ajusta, se envían como texto libre (`is_registered_contact = false`).
- **Registro**: `manifest_load_signatures.capture_mode = 'REMOTE'`, con `recorded_by` y `recorded_by_organization_id` del usuario del Generador. El servidor deduce el modo por la organización del actor, nunca por un campo del cliente. Si el actor pertenece a la organización transportadora (incluido el autotransporte, donde Generador y transportador son la misma organización), la firma es `ON_SITE`.
- **Orden y concurrencia**: sin cambios. Primero el encargado (remoto o en sitio) y después el conductor. Si llegan a la vez una firma remota y una en sitio del encargado, una gana y la otra recibe 409 (versión) o 422 "Este rol ya firmó".
- **Pantalla y PDF**: la tarjeta de firmas y el PDF muestran "Firma remota" y el usuario que la registró (*propuesta para el PDF; confirmar con el usuario*). `capture_mode` entra en el JSON canónico y, por tanto, en `document_hash`.

## Hallazgos que corrige esta spec (no son decisiones de negocio)

1. `ManifestLoadController::show()` carga `items.approvedTreatment` completo para el Generador. Esa aprobación trae la organización y la sede del tratamiento, así que en la cadena podría revelar al Gestor o a la planta (D9/D10). Se reemplaza por un *presenter* (research R7).
2. `ManifestLoadWorkflowService` exige el rol LOGÍSTICA en `DRAFT → GENERATED` y no tiene `authorizeActor`, aunque la 012 deja ejecutar el recorrido también al ADMINISTRADOR. Se agrega `authorizeActor: false` para las transiciones del servicio (research R2.2).
3. `generator_signer_person_id` es NOT NULL y se elige al crear, lo que contradice FR-006 (el encargado se elige al firmar y puede no estar registrado). Pasa a NULL-able (data-model).
4. `FileController::destroy()` borraría (soft delete) cualquier archivo de una entidad registrada. Para `MANIFEST_LOAD` se bloquea (RN-MAN-019/022).

## Project Structure

### Documentation (this feature)

```text
specs/013-manifiesto-cargue-pdf/
├── spec.md
├── plan.md
├── research.md          # R1–R10
├── data-model.md
├── quickstart.md
├── contracts/api.md
├── checklists/requirements.md
└── tasks.md             # /speckit-tasks
```

### Source Code (repository root)

```text
backend/
├── composer.json                                              # + barryvdh/laravel-dompdf 3.1.2, dompdf/dompdf ^3.1.6
├── config/dompdf.php                                          # nuevo, endurecido (R1.4)
├── config/filesystems.php                                     # + disco `manifests`
├── resources/pdf/                                             # nuevo: chroot de dompdf (logo PNG, CSS)
├── resources/views/pdf/manifest-load.blade.php                # nuevo: plantilla v1
├── database/migrations/2026_11_12_*                           # manifest_loads, firmas, envíos, triggers, document_sequences
├── database/seeders/{ManifestStatusSeeder, ManifestLoadWorkflowSeeder}.php   # + VOIDED
├── app/Models/{ManifestLoad, ManifestLoadSignature (nuevo), ManifestLoadDelivery (nuevo), ManifestLoadDeliveryRecipient (nuevo), File}.php
├── app/Services/ManifestLoadIssuer.php                        # nuevo: generar, instantánea, anular y reemplazar
├── app/Services/ManifestLoadCanonical.php                     # nuevo: JSON canónico y huellas
├── app/Services/DocumentSequence.php                          # nuevo: consecutivo por organización y año (P5)
├── app/Services/SignatureImageValidator.php                   # nuevo: PNG real, tamaño, dimensiones, no vacío, recodificado
├── app/Services/ManifestLoadPdfRenderer.php                   # nuevo: dompdf, guardado y registro en files
├── app/Services/ManifestLoadDeliveryService.php               # nuevo: destinatarios, envío y reenvío
├── app/Services/{ManifestLoadSignatureService, ManifestLoadWorkflowService}.php   # ajustados
├── app/Services/{CollectionRouteExecution, TransportScheduleWorkflowService}.php  # collect/correct/unload; anulación al cancelar
├── app/Notifications/ManifestLoadSignedNotification.php       # nuevo
├── app/Listeners/MarkManifestLoadRecipientSent.php            # nuevo
├── app/Services/ManifestLoadPresenter.php                     # nuevo (máscara D9/D10), mismo lugar que PlantReceptionSchedulePresenter
├── app/Policies/ManifestLoadPolicy.php                        # planta, Gestor de la cadena, firma en sitio y remota (P9), reenvío, vencidos
├── app/Http/Controllers/Api/Admin/{ManifestLoadController, CollectionRouteController, FileController}.php
└── tests/Feature/Admin/ManifestLoad*Test.php, tests/Unit/Manifest*Test.php

frontend/
├── apps/next/package.json                                     # + signature_pad 5.1.4 (exacta)
├── packages/app/features/admin/{api.ts, types.ts}
└── apps/next/features/admin/
    ├── manifest-loads/   # SignaturePad, ManifestSigningPanel, ManifestPreview, ManifestSignaturesCard,
    │                     # ManifestDeliveriesCard, ManifestRetentionBadge, RetentionExpiredListScreen;
    │                     # ManifestLoadDetailScreen y ManifestLoadsListScreen ajustadas
    ├── collection-routes/ # StopExecutionDialog -> abre la firma; CorrectQuantitiesDialog; aviso de RN-193 en descargue
    └── transport-schedules/TransportScheduleDetailScreen.tsx   # creación manual sin firmante
```

**Structure Decision**: el monorepo existente. No hay carpetas nuevas de features: todo cae en `manifest-loads/` y `collection-routes/`. Son nuevos `resources/pdf/` y `resources/views/pdf/`.

## Orden de implementación sugerido

1. **Setup**: dependencias con versión exacta, `config/dompdf.php` endurecido, disco `manifests` y prueba de humo del PDF con DejaVu Sans dentro del chroot.
2. **Fundación**:
   - migraciones, modelos y el estado `VOIDED`;
   - `ManifestLoadCanonical`, `SignatureImageValidator` y `ManifestLoadPdfRenderer`;
   - `File::ENTITY_MODELS['MANIFEST_LOAD']` con los bloqueos;
   - `authorizeActor` en el servicio de workflow;
   - el *presenter* y la política ampliada.
3. **US1** (backend): generación al marcar "Recogido", firma en dos pasos, PDF final y descarga.
4. **US2** (backend): bloqueo de RN-193 en `unload`.
5. **US3** (backend): correo con adjunto, registro de envíos y reenvío.
6. **US5** (backend): consulta, listado y aislamiento con la máscara.
7. **US4** (backend): corrección, anulación y reemplazo; anulación al cancelar.
8. **US6** (backend): conservación y listado de vencidos.
9. **Web**: api y tipos, `SignaturePad`, panel de firma, detalle, corrección, aviso de bloqueo y listados.
10. **Cierre**:
    - `especialista-seguridad`;
    - `qa-test-runner`;
    - `/code-review`;
    - quickstart en el navegador;
    - actualizar `esquema-bd` y la memoria.


### Aclaraciones del usuario (2026-11-10, segunda ronda)

- **Consecutivo**: se reinicia cada año (`MAN-2027-000001`). El año forma parte del número.
- **Firma remota en el PDF**: junto a la firma se muestra "Firmado de forma remota por {usuario}", con fecha y hora.
- **Roles del Generador que firman de forma remota**: ADMINISTRADOR y LOGÍSTICA, los que ya tienen `manifest_loads.sign`. No cambia el RBAC.
- **Volumen inferible por el consecutivo**: el número deja estimar cuántos manifiestos emite el transportador al año. Se acepta, porque es inherente a la numeración consecutiva que eligió el usuario.

### Decisiones del usuario tras la implementación del backend (2026-11-10, tercera ronda)

- **Borrador al cancelar la programación**: se anula. Se agrega la transición DRAFT → VOIDED y el anulado se conserva 5 años desde la anulación.
- **Tipo de documento del firmante**: lista cerrada `CC`, `CE`, `TI`, `PA`, `PEP`, `PPT`, `NIT` (no texto libre).
- **Correos de los destinatarios ante el transportador**: enmascarados.
- **Vehículo y conductor**: obligatorios para crear el manifiesto (422 si faltan).
- Aceptadas sin cambio: `content_hash` opcional en la firma (409 si difiere), adjunto armado con los bytes verificados contra su hash, `generate()` manual del flujo viejo sigue exigiendo LOGÍSTICA.

## Complexity Tracking

| Elemento | Por qué hace falta | Alternativa más simple rechazada |
|---|---|---|
| Tabla `manifest_load_signatures` en vez de más columnas | FR-006: por firma, contacto o persona no registrada, imagen, huella firmada, quién la registró e IP. Solo inserción (RN-MAN-017). | Diez columnas por rol en `manifest_loads`: duplicación y sin inmutabilidad por fila. |
| Instantánea `content_snapshot` | FR-010 y RN-MAN-019: el documento no cambia si después se edita la sede, el vehículo o el residuo. Además hace verificable la huella. | Leer los datos vivos al generar el PDF: el encargado podría firmar un contenido distinto del que se imprime. |
| Dos huellas (datos y archivo) | Un PDF no puede contener el hash de sus propios bytes. | Una sola huella impresa del archivo: imposible. |
| Tablas de envíos propias | RN-180 / RN-MAN-021 y el patrón ya probado de la spec 010. `notification_deliveries` del skill no existe en el código. | Construir `notifications` y `notification_deliveries` genéricas: es otro módulo (CU-055/057), fuera de alcance. |
| Tabla `document_sequences` | P5 (decisión del usuario): consecutivo por organización y año sin choques entre transacciones concurrentes. | `MAX(manifest_number) + 1`: dos transacciones leen el mismo máximo y chocan con el UNIQUE. Una secuencia de PostgreSQL por organización: no se reinicia por año sin DDL y deja huecos al revertir. |
| Triggers de inmutabilidad | RN-MAN-017/019: defensa en profundidad si una ruta de código futura intenta reescribir. | Solo validación de aplicación: no protege contra un `update()` accidental. |

### Decisiones del usuario tras la revisión de seguridad del backend (2026-11-10, cuarta ronda)

- **M1 — EcoLink no firma**: el staff ve, descarga y reenvía, pero no firma en ningún rol (403). Solo firman el conductor (en sitio) y el Generador (en sitio o remoto).
- **Firma remota solo a nombre propio**: en modo REMOTE el firmante es la persona del propio usuario; no se acepta `person_id` de otro contacto (422).
- **B2 — Huella obligatoria en la firma remota**: `content_hash` es obligatorio en REMOTE (si difiere, 409). En sitio sigue opcional.
- **H1 + M2 + parte de B3 — Proteger el PDF guardado**: en producción la app no arranca si `MANIFEST_DISK` no es `s3`; la huella de los bytes del PDF (`pdf_sha256`) queda en `manifest_loads`, protegida por el trigger de inmutabilidad; el trigger también protege `signed_at` y `retention_until` una vez firmado; los envíos y sus destinatarios no se pueden borrar (sin `cascadeOnDelete`, trigger contra DELETE). Versionado/Object Lock del bucket queda como tarea de despliegue.
- **Marca de agua (pedido nuevo del usuario)**: el PDF lleva de fondo el logo de EcoLink, centrado, con opacidad casi transparente para no estorbar la lectura.
- **No aplicadas por decisión del usuario**: tope de reenvíos por manifiesto (M3) y revalidar que el destinatario siga activo (B1); enmascarar el número de documento ante la planta y el Gestor de la cadena (B4).
- **Aceptado**: el Generador autotransportador en cadena ve la planta, porque él mismo la lleva.
