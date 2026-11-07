# Quickstart: validar la spec 009

## Prerrequisitos
- `cd backend && vendor/bin/sail up -d`; `vendor/bin/sail artisan migrate --seed` (aplica la columna nueva, el estado `INTERMEDIARY_APPROVED` y las transiciones).
- Frontend: `cd frontend/apps/next && npm run dev`.
- Datos:
  - un Generador G con vínculo activo a un Gestor A y a un Subgestor S;
  - S con vínculo activo a un Gestor B;
  - un residuo Aprobado de G evaluado por A (directo);
  - otro residuo Aprobado de G evaluado por B en cadena con S;
  - un vehículo y un conductor activos de G.

## Tests automatizados
- Backend, filtrados (no toda la suite en TDD): `vendor/bin/sail artisan test --compact --filter=UnloadRequest`, más `--filter=ServiceRequest` para comprobar que la extracción de la elegibilidad (R6) no cambió nada.
- Frontend: `npx vitest run features/admin/unload-requests components/app-sidebar.test.tsx`.
- Antes de cerrar: `composer test` (en paralelo) y el agente `qa-test-runner`.

## Escenarios manuales (navegador, usuario de G)
1. **US1**:
   - En Servicios → Solicitudes de Descargue se ve el botón "Nueva solicitud de descargue".
   - Escoger A como destinatario: solo aparecen las sedes de A, con dirección. Solo aparece el residuo evaluado por A.
   - Guardar sin vehículo: queda en Borrador.
   - Enviar sin vehículo: el sistema pide vehículo y conductor.
   - Asignarlos y enviar: queda Enviada.
   - Como usuario de A: aprobar → queda Aprobada y se puede proponer la cita.
2. **US2**: con S como destinatario y una sede de S, la solicitud la decide S en un paso.
3. **US3**:
   - Con S como destinatario, el selector muestra las sedes de S y, en un grupo aparte, las de B con su nombre.
   - Escoger una sede de B: solo queda el residuo evaluado por B en cadena con S.
   - Enviar. Como usuario de B, no aparece "Aprobar".
   - Como usuario de S: aprobar → queda "Pendiente del Gestor".
   - Como usuario de B: aprobar → queda Aprobada.
4. **Bloqueos**:
   - Con cartera bloqueada entre G y A: no deja guardar ni enviar.
   - Revocar el vínculo S↔B con la solicitud en "Pendiente del Gestor": B no puede aprobar (422) y sí puede rechazar.
5. **Spec 006 vigente**: en Residuos Preaprobados y en Evaluaciones de Residuos, G sigue sin ver a B.
6. **FR-026**: confirmar una programación de recolección sigue creando su solicitud de descargue Enviada, como hoy.
