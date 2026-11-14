# Implementation Plan: Descargue por totales con peso recibido y tolerancia por gestor

**Branch**: `015-descargue-por-totales` (se trabaja sobre `main`) | **Date**: 2026-11-14 | **Spec**: [spec.md](spec.md)

**Input**: Feature specification from `/specs/015-descargue-por-totales/spec.md`

## Summary

En cada punto de descargue del recorrido se abre una **recepción**. Muestra lo que va a bordo para esa planta, agrupado por tratamiento y gestor.

La tripulación declara qué descarga de cada grupo: el total, o una parte con motivo. El peso recibido lo registra quien corresponde:
- **Planta que opera en EcoLink**: su personal de OPERACIONES. Se genera el manifiesto de descargue, lo firman en pantalla quien recibe y el conductor o el auxiliar, y queda como PDF inmutable.
- **Gestor externo**: la tripulación, que además sube el comprobante.

La tolerancia de cada gestor decide si el grupo queda pendiente de conciliación. Lo no descargado sigue a bordo para un punto posterior, o queda "pendiente de descargue". "Descargado" se reemplaza por este flujo.

## Technical Context

**Language/Version**: PHP 8.4 / Laravel 13; TypeScript, React 19, Next.js 16 + Solito.

**Primary Dependencies**: las existentes. Sin dependencias nuevas: se reutilizan dompdf (013), `signature_pad` (013) y `PdfWatermark`.

**Storage**: PostgreSQL 17:
- tres tablas nuevas (`unload_receptions`, `unload_reception_groups`, `unload_reception_group_items`) más `manifest_unload_signatures`;
- columnas nuevas en `manifest_unloads` y en `organization_business_roles`;
- disco `manifests` para el PDF y las firmas.

**Testing**: Pest 4 y Vitest. TDD obligatorio.

**Target Platform**: web, en escritorio y en el celular de la tripulación y de la planta.

**Project Type**: monorepo web (`backend/`, `frontend/apps/next`, `frontend/packages/app`).

**Performance Goals**: armar los grupos de un descargue con 50 residuos en menos de 1 s. PDF en menos de 2 s, como el de cargue.

**Constraints**:
- aislamiento entre organizaciones: la planta accede solo por su Solicitud de Descargue;
- inmutabilidad del manifiesto firmado;
- horas en America/Bogota;
- enmascarado de cadena y delegada (D9/D10).

**Scale/Scope**: 5 historias, unos 20 FR, unos 10 endpoints, 4 pantallas (recepción en el recorrido, recepciones de la planta, manifiesto de descargue y tolerancia en la organización) y la plantilla PDF.

## Constitution Check

| Principio | Estado |
|---|---|
| I. Esquema | ⚠️ Gap declarado: las tablas de recepción y las firmas de descargue no están en `esquema-bd`, que propone `weight_tickets`/`difference_tickets` con otro modelo (research R1). Se reutilizan los nombres de cantidades canónicos y se reflejan las tablas al cerrar. |
| II. Trazabilidad | ✅ CU-073/CU-074, RN-CNC-002/003/011/013/020, RN-193, decisiones y aclaraciones de la spec. |
| III. No reinterpretación | ✅ Decisiones 1–5 y aclaraciones 6–8. Supuestos señalados para confirmar: kg, 0 % sin configurar, retención de 5 años, tolerancia de la receptora en la delegada. |
| IV. TDD | ✅ |
| V. Seguridad | ⚠️ Obligatoria: una organización (la planta) escribe sobre una parada de otra (el transportador); hay archivos subidos por otra organización y firmas nuevas. Revisión después del backend. |

**Gate**: pasa, con el gap declarado y la revisión programada.

## Project Structure

```text
specs/015-descargue-por-totales/  plan.md · research.md (R1–R9) · data-model.md · contracts/api.md · quickstart.md · checklists/ · tasks.md

backend/
├── app/Models/{UnloadReception,UnloadReceptionGroup,UnloadReceptionGroupItem,ManifestUnloadSignature}.php
├── app/Services/UnloadReceptionBuilder.php        # grupos, a bordo y remanentes (R2, R3)
├── app/Services/UnloadReceptionService.php        # declarar, pesar, cerrar externo, tolerancia (R4, R5)
├── app/Services/ManifestUnloadIssuer.php          # snapshot, número MDE, PDF (R6)
├── app/Services/ManifestUnloadSignatureService.php (reescrito con imagen y orden)
├── app/Services/PdfDocumentRenderer.php           # extraído de ManifestLoadPdfRenderer (page_text, marca de agua, guardado con huella)
├── app/Policies/UnloadReceptionPolicy.php, ManifestUnloadPolicy.php
├── app/Http/Controllers/Api/Admin/{UnloadReceptionController,CollectionRouteController,OrganizationController,FileController}.php
├── app/Services/CollectionRouteCheckpoints.php    # depart de UNLOAD exige la recepción cerrada
├── database/migrations/2026_11_14_*               # tablas, columnas, trigger, secuencia
├── database/seeders/{PermissionSeeder,RolePermissionSeeder}.php
└── resources/views/pdf/manifest-unload.blade.php

frontend/apps/next/features/admin/
├── collection-routes/UnloadReceptionPanel.tsx      # declarar, externo, comprobante
├── unload-receptions/ (listado de la planta, detalle y pesaje)
├── manifest-unloads/ (detalle con firmas y PDF; reutiliza SignaturePad)
└── OrganizationDetailScreen.tsx                    # tolerancia junto al modo operativo
```

## Orden de construcción

1. **Base**: migraciones, modelos, permiso, columna de tolerancia, secuencia, extracción de `PdfDocumentRenderer` sin cambiar la 013 (su suite es la red).
2. **US1**: armado de grupos y recepción `OPEN`; `unload` → 410.
3. **US5**: tolerancia, con endpoint y pantalla mínima (la necesitan US2 y US3).
4. **US2**: declarar, pesar, manifiesto, firmas, PDF y cierre; salida exige `CLOSED`.
5. **US3**: modo externo con comprobante.
6. **US4**: parcial, remanente y pendientes de descargue.
7. **Seguridad**: revisión de `especialista-seguridad` y cierre de hallazgos.
8. **Web**.
9. **Cierre**: suites, `/code-review`, navegador, esquema y commit.

## Complexity Tracking

| Riesgo o complejidad | Por qué | Alternativa descartada |
|---|---|---|
| Tablas de recepción aparte de `manifest_unloads` | El gestor externo no tiene manifiesto en EcoLink; los grupos no son por residuo | Colgar todo de `manifest_unloads` |
| Reparto proporcional interno del parcial | Saber el remanente de cada recolección sin marcar residuo por residuo | Pedirle a la tripulación el detalle por residuo, que contradice la decisión 1 |
| Extraer `PdfDocumentRenderer` | Dos manifiestos con la misma plantilla base | Duplicar el renderizador de la 013 |
| Firmas con imagen para el descargue | Aclaración 6 | Mantener las marcas de tiempo de la Fase 5 |
