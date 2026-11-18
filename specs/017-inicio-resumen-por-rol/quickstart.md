# Quickstart: validar la spec 017

## Requisitos

- Backend arriba (`sail up`) y frontend en `http://localhost:3000`.
- Datos de prueba locales S12 (specs 012–016). Contraseñas: cuentas `s12-*` → `password`; cuentas `qa-*` → `Password1`.
- Para la suite completa del backend, apagar antes `next dev` (memoria del equipo).

## Pruebas automáticas

```bash
cd backend && ./vendor/bin/sail artisan test --filter=HomeSummary
cd backend && ./vendor/bin/sail artisan test --filter=AwaitingDecision
cd frontend/apps/next && npx vitest run features/home
```

Qué deben cubrir (ver contracts/api.md):
- una tarjeta por permiso, módulo, audiencia y perspectiva, incluida su ausencia cuando no aplica;
- `count` = `total` del listado del `href` para el mismo usuario (SC-002);
- aislamiento: conteos de una organización con datos de otras dos (SC-003);
- una tarjeta que falla devuelve `unavailable` y las demás siguen (FR-009);
- equivalencia del scope `awaitingDecisionBy` con la regla PHP de `pending_decider_organization_id` en los escenarios de cadena.

## Escenarios en el navegador

| # | Cuenta | Qué verificar |
|---|---|---|
| 1 | `s12-g-log` | Logística: recorridos de hoy con desglose, por programar, descargues por resolver. Cada clic abre la vista con el mismo número. |
| 2 | `s12-g-admin` | Gestor: cargue y descargue por aprobar, evaluaciones por responder y citas de hoy. El clic abre la lista con "Esperando mi decisión". |
| 3 | `s12-s-admin` | Subgestor: en una solicitud de descargue de cadena aún sin su aprobación, le cuenta a él y no al Gestor. |
| 4 | `s12-a-admin` | Generador: cargues y descargues en curso con borradores aparte, y evaluaciones en espera. Si su rol tiene permisos de Logística u Operaciones, ve esas tarjetas (aclaración 26). |
| 5 | `qa-operaciones-g` | Planta: recepciones por registrar. |
| 6 | `qa-conductor1` | Entra directo a Mis recorridos (redirección vigente); en Inicio ve "Mis recorridos de hoy". |
| 7 | Staff de EcoLink | Solo solicitudes de invitación, organizaciones por revisar y conservación vencida. |
| 8 | Cualquiera | Modo claro y oscuro; a 390 px sin desplazamiento horizontal (SC-005). Tarjetas en cero atenuadas con "Al día". |
| 9 | Cualquiera | Con el backend devolviendo `unavailable` en una tarjeta, esa muestra "No disponible" y "Reintentar"; el resto se ve. |

Tiempo de carga: Inicio con sus tarjetas en menos de 2 s con los datos locales (SC-004).
