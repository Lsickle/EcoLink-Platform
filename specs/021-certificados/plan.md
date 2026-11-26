# Implementation Plan: Certificados de tratamiento y disposición

**Branch**: `main` (sin rama propia) | **Date**: 2026-11-25 | **Spec**: [spec.md](spec.md)

**Input**: Feature specification from `specs/021-certificados/spec.md`

## Summary

Cuando todo lo de una solicitud de servicio que le toca a un gestor está recibido y con distribución confirmada (spec 020), el sistema crea un **borrador de certificado** por solicitud y gestor. El gestor completa la fecha de tratamiento y el método de disposición de cada residuo, firma en pantalla y el certificado queda **Emitido** con número global `CER-AAAA-NNNNNN`, PDF inmutable y QR de verificación pública. Con Subgestor, el certificado pasa por él (habilitar, retener, pedir corrección) antes de llegar al generador. Se puede revocar con motivo, lo que genera una nueva versión; mientras haya uno emitido vigente, la distribución no se puede anular (ECO-441). En descargues a gestor externo, la transportadora sube el certificado del tercero.

**Diseño técnico**:
- **Tablas nuevas**: `certificate_statuses`, `certificates`, `certificate_items`, `certificate_item_sources`, `certificate_delivery_events`, `certificate_downloads`, `certificate_verifications`, `third_party_certificates` (data-model).
- **Estado**: motor de workflow, flujo único `CERTIFICATE` (DRAFT → ISSUED → REVOKED). La entrega es una columna aparte (`delivery_status`), no un estado del motor.
- **Disponibilidad**: `CertificateReadiness` en un job en cola después de confirmar una distribución (manual o automática) y un comando de backfill (R2).
- **Subgestor**: sale de la solicitud (`counterparty_organization_id` con flujo CHAIN/DELEGATED), lo que resuelve varias transportadoras por solicitud (R4).
- **Emisión**: firma con `SignatureImageValidator`, número con `DocumentSequence` sobre la organización plataforma, PDF con `PdfDocumentRenderer`, QR con librería nueva (R12), token de verificación aleatorio guardado como hash (R8, R9).
- **Público**: primer endpoint sin sesión, con limitador propio y respuesta idéntica para lo no encontrado; página pública en Next fuera del dashboard.
- **Avisos**: eventos por permiso con listener de correo (como la 020), para la futura bandeja.

## Technical Context

**Language/Version**: PHP 8.4 / Laravel 13; TypeScript, React 19, Next.js 16 + Solito

**Primary Dependencies**:
- motor de workflow (D-WF-06), `SecurityEventLogger`, `OrganizationNotifier`, `CodedConflict`/`CodedUnprocessable`;
- `barryvdh/laravel-dompdf` con `PdfDocumentRenderer`, `SignatureImageValidator`, `DocumentSequence`, `StoredFileWriter`;
- **nueva**: `chillerlan/php-qrcode` 6.0.1, salida PNG por GD (R12; confirmada por el usuario el 2026-11-25).

**Storage**: PostgreSQL 17, ocho tablas nuevas con triggers; PDF y firmas en el disco de documentos (`manifests`); certificado del tercero en el disco de archivos.

**Testing**: Pest (Feature y Unit) y Vitest + Testing Library

**Target Platform**: API `/api/admin`, API pública `/api/public`, web `apps/next` (incluida una página pública)

**Project Type**: monorepo web

**Performance Goals**: emisión (PDF + QR) < 5 s; verificación pública < 1 s en servidor (SC-005 < 3 s de punta a punta); bandejas paginadas ≤ 50 sin N+1.

**Constraints**: numeración sin huecos (secuencia en la transacción de emisión); PDF inmutable; 404 idéntico interno y público; correos después del commit; nunca exponer datos de personas en la verificación.

**Scale/Scope**: decenas de certificados por gestor y mes; certificados de 1 a 30 residuos.

## Constitution Check

| Principio | Estado |
|---|---|
| I. Esquema como fuente de verdad | ✅ Se consultó `esquema-bd` (`certificates`, `certificate_statuses`, `waste_treatment_executions`, `document_sequences`). El desvío (sin ejecución de tratamiento) está aprobado por el usuario (Clarification 1) y se documenta en R1; `esquema-bd` se actualiza al cerrar. |
| II. Trazabilidad | ✅ CU-042 a CU-045, RN-121–140, RTX-002/004, D-CER-01/02/04/05, ECO-441, CER-28 en la spec; tests con `spec 021 FR-xxx`. |
| III. No reinterpretación silenciosa | ✅ 27 aclaraciones del usuario; desvíos del canon en la tabla de Trazabilidad de la spec. El Subgestor por solicitud (R4) y la fecha de recepción (R5) son decisiones técnicas que no cambian reglas. |
| IV. TDD | ✅ Tareas test primero. |
| V. Revisión de seguridad | ✅ Obligatoria: primer endpoint público (enumeración, límites, datos expuestos), aislamiento multi-tenant, matriz-hija (RN-188, nueva), firma y PDF, subida del certificado del tercero. |

**Re-check post-diseño**: sin violaciones. Dependencia nueva (QR) verificada por `stack-advisor`; confirmada por el usuario.

## Project Structure

### Documentation (this feature)

```text
specs/021-certificados/
├── plan.md
├── research.md
├── data-model.md
├── quickstart.md
├── contracts/api.md
├── checklists/requirements.md
└── tasks.md            # /speckit-tasks
```

### Source Code (repository root)

```text
backend/
├── database/migrations/2026_11_25_00000{1..8}_*.php       # tablas, triggers, CHECK de document_sequences, trigger ECO-441
├── database/seeders/{CertificateStatus,CertificateWorkflow}Seeder.php (+ DatabaseSeeder, PermissionSeeder, RolePermissionSeeder)
├── database/factories/Certificate*Factory.php, ThirdPartyCertificateFactory.php
├── app/Models/{Certificate,CertificateStatus,CertificateItem,CertificateItemSource,CertificateDeliveryEvent,CertificateDownload,CertificateVerification,ThirdPartyCertificate}.php
├── app/Policies/{Certificate,ThirdPartyCertificate}Policy.php
├── app/Services/Certificates/
│   ├── CertificateReadiness.php          # ¿solicitud lista para el gestor?; crea el borrador
│   ├── CertificateDraftBuilder.php       # residuos, cantidades, fuentes, método precargado, first_received_on
│   ├── CertificateService.php            # guardar, emitir, revocar + nueva versión, descartar borrador
│   ├── CertificateDeliveryService.php    # habilitar, retener, corrección, respuesta
│   ├── CertificateWorkflowService.php
│   ├── CertificatePdfRenderer.php        # + resources/views/pdf/certificate.blade.php
│   ├── CertificateQrCode.php             # envoltorio de la librería de QR
│   ├── CertificateVerificationService.php
│   ├── CertificateInboxQuery.php
│   └── ThirdPartyCertificateService.php
├── app/Jobs/PrepareCertificates.php
├── app/Events/Certificate{PendingEnablement,Available,CorrectionRequested,CorrectionAnswered}.php + Listeners + Notifications
├── app/Console/Commands/BackfillCertificates.php
├── app/Http/Controllers/Api/Admin/{Certificate,ThirdPartyCertificate}Controller.php
├── app/Http/Controllers/Api/Public/CertificateVerificationController.php
├── app/Http/Requests/Admin/{SaveCertificate,IssueCertificate,CertificateNote,RevokeCertificate,StoreThirdPartyCertificate}Request.php
├── app/Http/Resources/{Certificate,CertificateRow,PublicCertificate,ThirdPartyCertificate}Resource.php
├── app/Services/WeightDistribution/WeightDistributionService.php   # assertNotCertified + descartar borradores
├── app/Services/WeightDistribution/WeightDistributionReadiness.php # despacho de PrepareCertificates
├── app/Providers/AppServiceProvider.php                            # limitador certificate-verify
├── routes/api.php
└── tests/Feature/Certificates/*.php, tests/Support/CertificateScenario.php

frontend/
├── packages/app/features/admin/{certificateApi,certificateTypes}.ts (+ test)
├── packages/app/features/public/certificateVerificationApi.ts (+ test)
├── apps/next/app/(dashboard)/admin/certificates/{page.tsx,[uuid]/page.tsx}
├── apps/next/app/verificar/[token]/page.tsx                         # pública
├── apps/next/features/admin/certificates/{CertificatesInboxScreen,CertificateScreen,CertificateItemsForm,CertificateSignDialog,DeliveryActions,RevokeDialog,ThirdPartyCertificatePanel}.tsx (+ tests)
├── apps/next/features/public/CertificateVerificationScreen.tsx (+ test)
└── apps/next/config/sidebar-nav.tsx                                 # "Certificados" en el grupo Certificados
```

**Structure Decision**: la del monorepo, siguiendo el patrón de la spec 020 (servicio, policy, motor, resource, job, evento) y el de las specs 013/015 para PDF y firma.

## Fases

1. **Base**: migraciones y triggers; catálogo, workflow y servicio del motor; permisos; modelos y factories; policy (con RN-188 limitado a certificados); escenario de test; librería de QR.
2. **US1 (MVP)**: Readiness + DraftBuilder + job y enganches; guardar borrador; emitir (firma, número, PDF, QR, token); pantalla de borrador y firma.
3. **US2**: entrega (habilitar, retener, corrección y respuesta), eventos y correos, bandejas por perspectiva, descarga registrada, matriz-hija.
4. **US3**: revocación + nueva versión; ECO-441 en la distribución (servicio y trigger); descarte de borradores.
5. **US4**: verificación pública (endpoint, limitador, registro, página Next).
6. **US5**: certificado del tercero.
7. **Cierre**: backfill; revisión de seguridad (obligatoria); `/code-review`; navegador; `esquema-bd`, OneDrive y Notion con permiso; memoria; commit cuando el usuario lo pida.

## Complexity Tracking

| Desvío | Por qué | Alternativa descartada |
|---|---|---|
| `certificates` sin `waste_treatment_execution_id` | El módulo Tratamientos no existe; decisión del usuario (Clarification 1) | FK nullable en el DDL documentado: deja una columna obligatoria del canon vacía siempre |
| `delivery_status` fuera del motor | El usuario eligió solo 3 estados (Clarification 7) y la entrega por Subgestor tiene su propio ciclo | Más estados en el motor: contradice la decisión |
| Token cifrado además de su hash | Enlazar "Reemplazado" a la versión vigente (US4-3) sin guardar el token en claro | Solo hash: no se puede enlazar |
| Ocho tablas | Trazabilidad (fuentes de cada cantidad), auditoría de entrega, descargas (RN-136) y verificaciones separadas | Metadatos JSON: no se pueden consultar ni proteger con triggers |
