# Quickstart: validar la spec 015

## Preparación

- Sail arriba, migraciones y seeders: `cd backend && docker compose exec -T laravel.test php artisan migrate --seed --no-interaction`. Debe quedar sembrado el permiso `unload_receptions.weigh` para OPERACIONES y ADMINISTRADOR.
- `yarn dev` en `frontend/apps/next`. Mailpit en http://localhost:8025.
- Datos (escenario S12 y cuentas QA de la 014, memoria `project_local_db_test_data`):
  - **Transportador G**: `s12-g-log` (LOGÍSTICA), `qa-conductor1` / `qa-auxiliar1` (contraseña `Password1`).
  - **Planta de EcoLink**: una organización que opera en la plataforma, con un usuario OPERACIONES y una tolerancia del 2 %.
  - **Gestor de referencia**: por ejemplo "Tratamientos del Caribe", con una tolerancia del 3 % configurada por el staff.
  - **Recorrido de G**: tres recolecciones de dos generadores, residuos con dos tratamientos y un descargue en cada planta.

## Pruebas automáticas

```bash
cd backend && docker compose exec -T laravel.test php artisan test --compact --filter='UnloadReception|ManifestUnload|UnloadTolerance|RouteCheckpoint'
cd frontend/apps/next && yarn vitest run features/admin/collection-routes features/admin/unload-receptions features/admin/manifest-unloads
```

## Escenarios

1. **Grupos (US1)**: al llegar a la planta, la recepción muestra los grupos tratamiento + gestor, con kg, residuos y generadores. La suma coincide con lo recogido para esa planta. Lo de otra planta aparece como "sigue a bordo".
2. **Planta de EcoLink, dentro de la tolerancia (US2)**:
   - el conductor declara el total;
   - OPERACIONES ve la recepción en "Recepciones por registrar" y registra 102 kg sobre 100;
   - se genera MDE-2026-000001 sin marca de conciliación;
   - firman OPERACIONES y el conductor;
   - el PDF trae la marca de agua, "Página X de Y", los grupos y la hora de Bogotá;
   - la parada queda Descargado y la salida se permite.
3. **Fuera de la tolerancia (US2)**: con 103 kg sobre 100, el manifiesto se genera igual, con "Pendiente de conciliación", y aparece en el listado de conciliación.
4. **Salida bloqueada (aclaración 8)**: antes del peso, o antes de las firmas, la salida devuelve 422 `RECEPTION_NOT_CLOSED` con lo que falta.
5. **Transportador no pesa (FR-005)**: `s12-g-log` intenta `weigh` → 403.
6. **Gestor externo (US3)**:
   - declarar y registrar 204 kg sobre 200 sin comprobante → 422 `RECEIPT_REQUIRED`;
   - subir el PDF → se cierra sin conciliación (3 %);
   - no se genera manifiesto de EcoLink;
   - el PDF subido se descarga;
   - un `.exe` o un archivo de más de 10 MB se rechaza.
7. **Parcial (US4)**:
   - declarar 60 de 100 sin motivo → 422;
   - con motivo → quedan 40 kg a bordo;
   - en el siguiente descargue de la misma receptora se ofrecen esos 40 kg;
   - sin otro descargue, al finalizar el recorrido aparecen en "Pendientes de descargue".
8. **Tolerancia (US5)**:
   - el ADMINISTRADOR de la planta de EcoLink cambia al 5 %;
   - el staff configura la del gestor de referencia;
   - un gestor de referencia no puede configurarla él mismo;
   - un descargue ya cerrado conserva el 2 %;
   - −1 o 101 → 422.
9. **Retirado (FR-016)**: `POST …/unload` → 410.
10. **Aislamiento (FR-018)**:
    - la planta no ve las otras paradas del recorrido;
    - otra organización recibe 403 en la recepción, el manifiesto y el comprobante;
    - en cadena o delegada no aparece lo que esa planta no debe ver.
