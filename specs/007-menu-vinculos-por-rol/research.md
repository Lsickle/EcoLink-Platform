# Research: Menú de vínculos comerciales por rol organizacional

Fecha: 2026-11-06. Hechos verificados en el código antes de decidir.

## R1. Una consulta en el servidor por perspectiva, no unir listas en el navegador

**Decision**: endpoint nuevo `GET /api/admin/linked-organizations?counterparty={gestores|generadores|subgestores}` que une en el servidor las dos fuentes de la perspectiva con `UNION ALL`, ordena por fecha de registro y pagina el resultado combinado (`fromSub(...)->paginate()`).

**Rationale**: las tres listas actuales ya paginan, de 15 en 15. Si el navegador pidiera dos listas paginadas y las juntara, la página 2 no sería la continuación de la 1, y el total sería falso. En el servidor se pagina una sola vez sobre el resultado combinado. Además, es el servidor el que decide qué fuentes aplican según los roles de la organización (FR-012, FR-015), no el navegador.

**Alternatives considered**:
- Pedir sin paginar (`per_page` grande) y unir en el navegador: rompe con organizaciones que tienen cientos de Generadores clientes y deja la regla de visibilidad en el cliente.
- Agregar un filtro `direction` a cada endpoint existente y mostrar dos tablas por pantalla: cumple el aislamiento, pero no da la lista única con la columna "Tipo de vínculo" que pidió el usuario.

## R2. Los tres endpoints existentes no cambian

**Decision**: `generator-gestor-relationships`, `generator-subgestor-relationships` y `subgestor-gestor-relationships` (index, store, revoke, show) quedan como están.

**Rationale**:
- Ya limitan cada lista a los vínculos donde la organización es parte, así que un Generador puro recibe cero vínculos Subgestor↔Gestor. FR-015 ya se cumple en ellos.
- Los usan las listas de EcoLink, el detalle de organización y el reenvío de solicitudes de la spec 006. FR-020 pide no cambiarles el comportamiento.
- Las acciones de registrar y revocar de las listas nuevas llaman a estos mismos endpoints, con sus políticas actuales (FR-016).

**Alternatives considered**: filtrar también las direcciones en los endpoints existentes según el rol organizacional. No agrega protección real, porque la organización ya es parte del vínculo, y arriesga romper el reenvío de la spec 006.

## R3. Fuentes por perspectiva y su condición

Una fuente entra solo si se cumplen dos cosas: la organización tiene el rol organizacional activo que la habilita (FR-012) y el usuario tiene el permiso `.read` de ese tipo de vínculo (FR-005). El personal de EcoLink no usa este endpoint, que responde 403 para staff (R7).

| Perspectiva | Fuente | Condición de la fila | Rol requerido | Proveedor (puede revocar) | Tipo de vínculo (`link_type`) |
|---|---|---|---|---|---|
| gestores | generator_gestor | `generator_organization_id = org` | GENERATOR | el Gestor (la contraparte) | `GENERATOR_OF_GESTOR` — "Usted es su Generador cliente" |
| gestores | subgestor_gestor | `subgestor_organization_id = org` | SUBGESTOR | la propia org | `SUBGESTOR_OF_GESTOR` — "Usted es su Subgestor" |
| generadores | generator_gestor | `gestor_organization_id = org` | GESTOR | la propia org | `CLIENT_AS_GESTOR` — "Su Generador cliente (como Gestor)" |
| generadores | generator_subgestor | `subgestor_organization_id = org` | SUBGESTOR | la propia org | `CLIENT_AS_SUBGESTOR` — "Su Generador cliente (como Subgestor)" |
| subgestores | generator_subgestor | `generator_organization_id = org` | GENERATOR | el Subgestor (la contraparte) | `GENERATOR_OF_SUBGESTOR` — "Usted es su Generador cliente" |
| subgestores | subgestor_gestor | `gestor_organization_id = org` | GESTOR | el Subgestor (la contraparte) | `SUBGESTOR_FOR_GESTOR` — "Trabaja con usted (usted es su Gestor)" |

`can_revoke` = la propia organización es el proveedor y el usuario tiene `<tipo>.revoke`. Es la misma regla que ya aplican las políticas (`revoke` exige que `gestor_organization_id` o `subgestor_organization_id` sea la organización del actor), así que el botón nunca promete algo que el servidor rechace.

## R4. Visibilidad del menú en el cliente con datos de `me()`

**Decision**: `me()` ya entrega `organization_business_roles`, los códigos activos (rol y pivote activos). Se agrega `organization_primary_business_role_code`, porque hoy solo viaja el *nombre* del principal. El sidebar:

- agrega a `SidebarNavItem` dos campos opcionales: `businessRoles?: string[]` (la entrada aparece si la organización tiene al menos uno) y `audience?: 'staff' | 'tenant'`;
- las tres entradas actuales pasan a `audience: 'staff'`; la tercera se renombra "Gestores/Subgestores Vinculados";
- las tres nuevas van con `audience: 'tenant'`, su `businessRoles` y `permission` como arreglo de los `.read` de sus fuentes (cualquiera basta, como ya hace `hasRequiredPermission` con arreglos);
- "Carga Masiva de Generadores" suma `businessRoles: ['GESTOR','SUBGESTOR']`;
- el orden según el rol principal (FR-006) se aplica dentro del grupo Organización con una función pura testeable.

**Rationale**: los códigos activos ya están en la sesión; no hace falta otra consulta. El menú solo decide qué mostrar; la seguridad la pone el endpoint (R1, R2).

**Alternatives considered**: comparar contra el nombre del rol principal ("Generador"). Es frágil: el nombre es editable y el código no.

## R5. Una pantalla parametrizada por contraparte

**Decision**: una ruta `app/(dashboard)/admin/linked-organizations/[counterparty]/page.tsx` y un componente `LinkedOrganizationsScreen` con `counterparty` como prop. Columnas: Organización, Tipo de vínculo, Fecha de registro, Estado, Acciones. Para Gestores externos, la misma marca que ya usa la lista Subgestor↔Gestor. Si `counterparty` no es válido, la página responde 404 (`notFound()`).

**Rationale**: las tres vistas son la misma tabla con otra fuente; triplicar pantallas repetiría el código de las tres actuales.

## R6. Registrar: reusar los diálogos actuales con el rol elegido

**Decision**: se exportan los tres `CreateRelationshipDialog` existentes, que hoy son funciones internas de cada pantalla, sin cambiarles la lógica. En la pantalla nueva:

- **Generadores**: si la organización es Gestor, ofrece "Registrar Generador cliente" con el diálogo Generador↔Gestor. Si es Subgestor, con el diálogo Generador↔Subgestor. Si es ambos, un selector previo "Registrar como: Gestor / Subgestor" (FR-018).
- **Gestores**: si la organización es Subgestor y el usuario tiene `subgestor_gestor_relationships.create`, ofrece el diálogo Subgestor↔Gestor.
- **Subgestores**: sin botón de registrar.

Para un usuario de una organización (no staff), los diálogos ya fijan su propia organización como proveedor, y el servidor también lo fuerza (anti role-smuggling), así que no hay campo de proveedor.

## R7. Personal de EcoLink

**Decision**: el endpoint nuevo responde 403 para el personal de EcoLink. Ellos siguen con las tres listas completas (FR-019). Así el endpoint solo tiene que resolver la perspectiva de una organización y no hay un caso staff sin organización.

## R8. Pruebas y seguridad

- **Pest**:
  - por perspectiva, para cada combinación de roles: solo Generador, solo Gestor, solo Subgestor, Gestor+Generador y Gestor+Subgestor;
  - aislamiento: no aparecen vínculos ajenos, ni los del Subgestor de un Generador;
  - permisos por fuente;
  - paginación del resultado combinado;
  - `can_revoke`;
  - 403 para staff;
  - 422 si `counterparty` no es válido.
- **Vitest**:
  - función de visibilidad y orden del menú;
  - pantalla nueva: columnas, botón de registrar por rol, selector de rol, revocar.
- **Revisión de seguridad** (principio V): endpoint nuevo entre organizaciones. Pasada de `especialista-seguridad` antes de cerrar.
