# Quickstart: spec 028

## Preparación
- `cd backend && vendor/bin/sail artisan migrate && vendor/bin/sail artisan db:seed` (permisos, backfill de cantidades).
- Datos: un recorrido de un **Subgestor** con 3 generadores hacia una sede del gestor, mismo tratamiento (incineración), con cargue registrado; y otro de relación directa (gestor que recoge).

## Escenario 1 — Agrupado (ejemplo de referencia)
1. Pesar y cerrar el descargue del Subgestor en 1.500 kg (fuera de tolerancia). En el detalle de recepción el grupo aparece sugerido **Agrupado** con nombre propuesto.
2. Tratamientos → Pendientes: una fila "Agrupado Incineración · MDE-…", tope 1.500, distribución pendiente.
3. Tratar 100 kg (lunes) y 400 kg (martes), finalizar ambos. Saldo 1.000.
4. Acordar la conciliación en 1.545 → tope 1.545, saldo 1.045.
5. El Subgestor distribuye A 700, B 320, C 525 → nacen 3 borradores.
6. Bandeja → "Listos para emitir": solo B. A dice faltan 200; C faltan 25. Emitir B: fechas lunes–martes. Disponible 180.
7. Tratar 1.000 kg (jueves) → disponible 1.180. Emitir A (180 del martes + 520 del jueves → martes–jueves). Quedan 480; C necesita 525: cerrar 45 kg de saldo con justificación y emitir C (jueves). Certificado = tratado + cerrado = 1.545.
8. Revocar B: disponible +320; el nuevo borrador de B vuelve a necesitar 320.

## Escenario 2 — Por residuo y resumen de cantidades
1. Solicitud del generador con inicial 50 kg → resumen solo con inicial.
2. Recoger 48 kg → cargada 48 (historial COLLECTION).
3. Cerrar descargue sin Subgestor, grupo con 2 residuos cargados 60/40 pesado 110 → descargadas 66/44, conciliadas iguales (automáticas), distribuidas iguales (automática).
4. Tratar uno de ellos y emitir su certificado → tratada y certificada en el resumen.
5. Admin del transportador corrige la cargada con motivo → historial MANUAL. Intentar corregir la tratada → 422 `STAGE_NOT_CORRECTABLE`.

## Escenario 3 — Bordes
- Cambiar a Por residuo un grupo con un tratamiento → 422 `HANDLING_LOCKED`.
- Dos emisiones simultáneas del mismo agrupado con disponible para una → una 200, otra 422.
- Anular una distribución con tratamientos y sin certificados → permitido.
- Generador A no ve cantidades ni nombres de B o C.

## Pruebas
- Backend: `vendor/bin/sail artisan test --compact --filter='ReceivedLot|TreatmentExecution|Certificate|WasteQuantity|WeightDistribution|UnloadReception'`; luego `composer test` completo.
- Web: `npx vitest run features/admin/treatments features/admin/certificates features/admin/unload-receptions features/admin/service-requests`; `npx tsc --noEmit -p .`.
