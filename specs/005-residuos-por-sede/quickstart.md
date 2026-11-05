# Quickstart: validar Residuos por sede

## Prerrequisitos

- Backend arriba con Sail (`backend-laravel.test-1`) y migraciones aplicadas (`sail artisan migrate`).
- Frontend en `http://localhost:3000` (`cd frontend/apps/next && yarn dev`).
- Una organización Generador con **3 sedes activas** (A, B, C), al menos 2 residuos **aprobados** con aprobación de tratamiento viable con un Gestor, y un usuario con rol ADMINISTRADOR de esa organización. También un usuario de la misma organización sin `branches.update`.

## Tests automatizados

```bash
# Backend (filtrado, no la suite completa: ver memoria de tests en paralelo)
sail artisan test --filter=BranchWasteExclusion
sail artisan test --filter=ServiceRequestControllerTest
sail artisan test --filter=WasteBulkImport
sail artisan test --filter=WasteControllerTest

# Frontend
cd frontend/apps/next
npx vitest run features/admin/BranchDetailScreen.test.tsx features/admin/waste/WasteWizard.test.tsx features/admin/service-requests/ServiceRequestWizard.test.tsx
npx tsc --noEmit -p .
```

## Escenarios manuales

| # | Pasos | Resultado esperado | Spec |
|---|-------|--------------------|------|
| 1 | Como ADMINISTRADOR, Sedes → A → pestaña **Residuos** | Lista todos los residuos de la organización, todos "Aplica" | US1-1 |
| 2 | Excluir el residuo R1 en A | R1 "Excluido" en A; en B sigue "Aplica"; la pestaña Auditoría de A muestra el evento | US1-2, FR-010 |
| 3 | Volver a incluir R1 en A | R1 "Aplica" en A | US1-3 |
| 4 | Como usuario sin `branches.update`, abrir la pestaña | Ve los estados, sin botones de excluir ni incluir | US1-4 |
| 5 | Con R1 excluido de A: nueva solicitud con Sede Solicitante A | R1 no aparece entre los residuos disponibles | US2-1 |
| 6 | Misma solicitud, cambiar la sede a B | R1 aparece | US2-2 |
| 7 | Borrador con R1 en sede B, cambiar a A | Ítem R1 marcado como no aplicable; "Enviar" bloqueado | US2-4 |
| 8 | Asistente de declaración, recorrer los 3 pasos | Sin campo de sede ni ítem de sede; declara sin sede | US3-1 |
| 9 | Carga masiva: fila sin sede + fila con sede A | Residuo 1 aplica en A, B, C; residuo 2 solo en A (Excluido en B y C) | US4-2, US4-3 |
| 10 | Crear sede D | Pestaña Residuos de D: todos "Aplica", incluido el residuo 2 | US5-1 |
| 11 | Como admin de otra organización, `POST /api/admin/branches/{A}/wastes/{R1}/exclusion` | 403 | US1-6 |
