# Quickstart: validar solicitudes de evaluación

## Prerrequisitos

- Backend con Sail y migraciones aplicadas; frontend en `http://localhost:3000`.
- Datos:
  - Generador G1 con un Gestor directo GD (opera en EcoLink) y un Subgestor S vinculados.
  - S vinculado a un Gestor GE que opera en EcoLink y a un Gestor externo GX que no opera en EcoLink.
  - Un residuo Declarado de G1.
  - Usuarios: ADMINISTRADOR de G1, TÉCNICO AMBIENTAL de GD y de GE, ADMINISTRADOR u OPERACIONES de S.

## Tests

```bash
docker exec backend-laravel.test-1 php artisan test --filter=WasteEvaluationRequest
docker exec backend-laravel.test-1 php artisan test tests/Feature/Admin/WasteTreatmentApprovalControllerTest.php
cd frontend/apps/next && npx vitest run features/admin/waste && npx tsc --noEmit -p .
```

## Escenarios manuales

| # | Pasos | Esperado | Spec |
|---|---|---|---|
| 1 | G1 abre "Solicitar Evaluación" | Lista GD (Gestor) y S (Subgestor) con NIT; sin tratamientos; GE no aparece | US1-1/2 |
| 2 | G1 pide a GD | Residuo En Revisión; GD recibe un correo; GD ve la solicitud "pendiente de asignar tratamiento" | US1-4, US6-1 |
| 3 | GD asigna un tratamiento propio y aprueba técnicamente | Residuo Clasificado | US2 |
| 4 | G1 pide a S; S reenvía a GE | GE recibe un correo con S como solicitante | US3-2, US6-2 |
| 5 | GE asigna tratamiento | S recibe aviso; G1 ve "S" como evaluador en Tratamientos, nunca "GE" | US3-4, US4 |
| 6 | Otro residuo: G1 pide a S; S registra la delegada para GX | Evaluación delegada registrada; G1 ve a S | US3-5 |
| 7 | GE declina un reenvío | S recibe aviso y su solicitud vuelve a pendiente; G1 no recibe nada | US5-3 |
| 8 | GD declina una solicitud directa, sin otras evaluaciones | Residuo vuelve a Declarado; G1 recibe un correo con el motivo | US5-1 |
| 9 | Menú del Subgestor | "Gestores Externos Vinculados" | US7 |
| 10 | Un Gestor ajeno abre `/evaluation-requests/{id}` | 403 | FR-006 |
