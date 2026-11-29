# Quickstart: spec 027

## Preparación
- `vendor/bin/sail artisan migrate && vendor/bin/sail artisan db:seed --class=PermissionSeeder && … RolePermissionSeeder && … NotificationEventSeeder` (o `db:seed`).
- Sede 34 (S12 Planta Mosquera P1) con el diseño de la 026 (Piso 1, "Bodega RESPEL" 20×12 dividida) y un espacio en litros; un descargue cerrado en esa sede con un grupo Agrupado y otro Por residuo (spec 028).

## Escenario 1 — Ubicar, buscar y trasladar
1. s12-g-admin abre Sede → Inventario: espacios en verde 0 %; "Por ubicar" muestra el agrupado (una fila) y los residuos del otro grupo.
2. Arrastrar el agrupado a un espacio de 1.000 kg con 300 kg → 30 %, verde; por ubicar baja 300.
3. Ubicar 200 kg más hasta 75 % → aviso amarillo en la campana; seguir a 92 % → aviso rojo; otro ingreso en rojo → sin aviso.
4. Intentar 200 kg en un espacio con 100 kg libres → `CAPACITY_EXCEEDED`.
5. Buscar un generador del agrupado → aparece la ubicación; elegirla cambia de piso y resalta.
6. Seleccionar dos espacios → columna dividida; arrastrar 100 kg de uno a otro → modal, traslado, historial.

## Escenario 2 — Tratar desde el mapa y desde Pendientes
1. Arrastrar 200 kg del agrupado (sin distribución) a "Tratar" → nuevo tratamiento con 200 kg; el espacio baja 200.
2. Desde Pendientes, crear un tratamiento con un residuo almacenado → pide "¿De qué espacio sale?".
3. Anular el tratamiento del paso 1 → los 200 kg vuelven al espacio (o a Por ubicar si no caben).
4. Tratar 300 kg de otro residuo sin almacenarlo → su "Por ubicar" baja 300.

## Escenario 3 — Salidas y bloqueos
1. Merma de 5 kg con justificación → espacio baja 5; sin justificación → 422.
2. Entrega a otro gestor de 50 kg → resumen del residuo recibido: entregada 50.
3. Intentar rediseñar (026) el espacio con residuos → `SPACE_HAS_STOCK`; cambiar el modo del grupo (028) → `HANDLING_LOCKED`.
4. qa-operaciones-g opera; un Técnico ambiental solo ve; s12-a-admin (generador) → 404.

## Pruebas
- Backend: `--filter='Storage|ReceivedLot|TreatmentExecution|Notification'` y luego `composer test`.
- Web: `npx vitest run features/admin/storage features/admin/treatments`; `npx tsc --noEmit -p .`.
