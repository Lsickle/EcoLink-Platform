# Quickstart: validar la aprobación técnica del Subgestor y los estados independientes

## Prerrequisitos

- Contenedores arriba y frontend en `yarn dev`.
- Ningún proceso `artisan test` huérfano en el contenedor antes de correr los tests.
- Migración aplicada (`php artisan migrate`).

## Tests automatizados

```bash
docker exec backend-laravel.test-1 php artisan test --compact --filter="WasteTreatmentApproval|WasteEvaluationRequest|ServiceRequest|PreapprovedTreatmentInheritance|WasteController"
cd frontend/apps/next && npx vitest run features/admin/waste features/admin/service-requests
cd frontend/apps/next && npx tsc --noEmit -p .
```

Al cerrar, correr la suite backend completa (`php artisan test --parallel`) y después Vitest completo, uno tras otro.

## Verificación en el navegador

Diana (Gestor) y Ricardo (Subgestor) entran con la contraseña de desarrollo del seeder. La sesión del Generador la abre el usuario.

1. **Directa** (Generador → EcoTrata):
   - Diana asigna el tratamiento y aprueba lo técnico.
   - El residuo queda Aprobado, sin ver "Aprobar Residuo".
   - El estado comercial sigue en Borrador.
   - El residuo aparece en el asistente de solicitud de servicio.
2. **Cadena** (Generador → Logística Verde → EcoTrata):
   - Ricardo reenvía y Diana asigna el tratamiento.
   - Ricardo no ve "Aprobar Técnico" todavía.
   - Diana aprueba lo técnico: el residuo queda Clasificado, no aparece en el asistente y Ricardo recibe el correo.
   - Ricardo aprueba su técnico: el residuo queda Aprobado.
3. **Comercial independiente**:
   - En la cadena, Ricardo registra su precio y aprueba su comercial.
   - Diana pone la suya en negociación.
   - El estado del residuo no cambia.
   - Cada uno ve y edita solo lo suyo.
4. **Vista del Generador**:
   - En el detalle del residuo ve "Evaluación técnica" y "Evaluación comercial" por separado.
   - La comercial es la de Ricardo.
   - Mientras falta la aprobación de Ricardo, ve "En evaluación del Subgestor".
   - En ninguna respuesta de red aparecen datos de EcoTrata.
5. **Rechazo del Subgestor**: con el técnico de Diana aprobado, Ricardo rechaza con un motivo y el residuo vuelve a Declarado si no tiene otro trabajo activo.
