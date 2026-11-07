# Quickstart: validar la spec 010

## Prerrequisitos
- Backend: `docker compose exec -T laravel.test php artisan migrate` (columnas, tablas y migración de datos). El worker `laravel.queue` debe estar arriba.
- Mailpit: http://localhost:8025, para ver los correos.
- Frontend: el dev server en :3000.
- Datos de la spec 009:
  - org 2 (Generador, con camilo.mendoza), org 3 EcoTrata (con hernan.castillo) y org 20 (con JoseCaribe);
  - las solicitudes 5 y 7 Aprobadas;
  - los conductores 6–8 de la org 2.
- Para probar el panel, crear y aprobar una solicitud de autotransporte nueva sin cita.

## Tests automatizados
- Backend, durante el desarrollo: `--filter="PlantReception|UnloadRequest|ManifestUnload|ReceptionSchedule"`.
- Frontend: `npx vitest run features/admin/unload-requests`.
- Al cerrar: la suite completa con `qa-test-runner`.

## Escenarios manuales

1. **US1, panel y arrastre** (hernan.castillo):
   - abrir "Calendario de Recepciones", Sede Bogotá: el panel muestra la solicitud pendiente con su fecha deseada;
   - al pasar el cursor por la tarjeta, se resalta esa hora;
   - arrastrarla al martes 08:00: nace una cita de 08:00 a 09:00 en Borrador;
   - estirarla hasta las 10:30 y luego moverla a las 09:00;
   - verificar que no se puede llevar al pasado ni dejarla de menos de 15 minutos;
   - como camilo, el detalle aún no muestra cita.
2. **US2, notificar**:
   - pulsar "Notificar agendamiento": la cita pasa a Programada;
   - en Mailpit aparece un correo por destinatario (el creador, Logística y los Administradores de la org 2 y el conductor), sin repetidos, con la hora en America/Bogota y el texto de desacuerdo;
   - como camilo, el detalle y el calendario muestran la cita en solo lectura.
3. **US2, cambio**:
   - mover la cita Programada: aparece la marca "Cambios sin notificar" y camilo ya ve la hora nueva;
   - notificar: el correo dice "modificada", con la hora anterior y la nueva, y la marca desaparece.
4. **Cadena**: con la solicitud 7 (Planta Barranquilla, JoseCaribe), notificar. El Subgestor (carolina.vargas) recibe el correo y ve la cita, pero no puede moverla.
5. **Cancelar**: quitar una cita Programada, con "Cancelar y notificar". Llega el correo de cancelación y la solicitud vuelve al panel.
6. **Manifiesto**: con la cita en Borrador no se puede iniciar el manifiesto; después de notificar, sí.
7. **Concurrencia**: abrir la misma cita en dos pestañas, moverla en una y luego en la otra. Debe aparecer el aviso y la recarga.
8. **Migración**: las citas viejas Confirmadas aparecen como Programadas y las Propuestas como Borrador. No quedan botones de contrapropuesta ni de confirmación en ninguna pantalla.
