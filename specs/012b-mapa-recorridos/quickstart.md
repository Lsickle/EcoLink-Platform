# Quickstart: validar la spec 012b

## Preparación

- **Backend**:
  - Levantarlo con `docker compose up -d` en `backend/`.
  - Correr migraciones: `docker compose exec -T laravel.test php artisan migrate --no-interaction`. El backfill de `leg_km_source = MANUAL` corre solo.
- **Worker**: reiniciarlo tras el cambio, con `docker compose restart laravel.queue`. Debe escuchar las colas `geo-routing` y `geo-geocode`: en `compose.yaml`, `queue:work --queue=geo-routing,geo-geocode,default`.
- **`backend/.env`**:
  - `ORS_API_KEY=<clave>`: la registra el usuario (ver `plan.md`, "Lo que hace el usuario");
  - `NOMINATIM_CONTACT_EMAIL=<correo real de contacto>`;
  - `GEOCODER_PROVIDER=nominatim`, `ROUTING_PROVIDER=ors` y `ROUTE_OPTIMIZER_PROVIDER=ors`;
  - después, `docker compose exec -T laravel.test php artisan config:clear`.
- **Frontend**:
  - `yarn install` (dependencias nuevas, una vez aprobadas) y `yarn dev` en `frontend/apps/next`;
  - `NEXT_PUBLIC_MAP_STYLE_URL=https://tiles.openfreemap.org/styles/liberty` en `frontend/apps/next/.env.local`;
  - si los estilos no se reflejan, ver la memoria `project_turbopack_stale_css_cache`.
- **Datos**: usuarios de `DemoUsersSeeder`. La base local tiene basura de factories (memoria `project_local_db_test_data`). Se reutilizan los datos del quickstart de la 012:
  - **Gestor G**: base Fontibón (Cl 17 # 100-20, Bogotá), plantas P1 (Mosquera) y P2 (Funza), vehículo V1 de 1000 kg / 10 m³; usuarios ADMINISTRADOR y LOGÍSTICA.
  - **Subgestor S** en cadena con G, con su base y su planta.
  - **Generadores**:
    - A y B, directos con G, con 3 sedes en Bogotá (Suba, Engativá y Kennedy, con direcciones reales tipo "Cl 80 # 70-15") y 1 sede en Chía;
    - C, en cadena con S.
  - **Solicitudes aprobadas**: 10 directas repartidas en dos zonas (6 en el norte de Bogotá y 4 en Kennedy/Fontibón), 1 exclusiva, 1 de cadena de C (S→G) y 1 delegada de C. Dos con franja de recogida estrecha (p. ej. 8:00–9:00).
  - Una sede con dirección rural difícil ("Vereda La Balsa, km 3"), para el caso "sin resultado".

## Pruebas automáticas

```bash
docker compose exec -T laravel.test php artisan test --compact --filter='BranchLocation|Geocod|RouteKm|SuggestOrder|GeoAdapter|CollectionRouteMap'
docker compose exec -T laravel.test php artisan test --compact --filter='CollectionRoute|Branch|SchedulingAuthorization'   # regresión de la 012
cd frontend/apps/next && yarn vitest run features/admin/maps features/admin/collection-routes features/admin/Branch
```

- Todos los tests Pest usan los proveedores `fake` (`phpunit.xml`); ninguno sale a internet.
- Los adaptadores reales (`NominatimGeocoder` y `OpenRouteService*`) se prueban con `Http::fake()` y respuestas grabadas, incluidos 429, 5xx y timeout.
- La suite completa (`composer test`, en paralelo) solo se corre al cerrar.

## Escenarios manuales (navegador)

1. **Confirmar la ubicación de una sede (US1, SC-001)**:
   - El ADMINISTRADOR de A abre una sede de Bogotá → "Ubicación" → "Sugerir punto" → aparece un marcador sugerido y el estado "Por confirmar".
   - Arrastra el marcador unas cuadras y pulsa "Confirmar" → queda "Confirmada · marcada a mano", con su nombre y la fecha.
   - Medir: menos de 30 s desde que abre el panel.
   - Con la sede rural, "Sugerir punto" responde "sin resultado", el mapa queda centrado en el municipio y se puede marcar a mano (US1-3).
   - Marcar un punto en Venezuela → advertencia "fuera de Colombia"; marcar uno en Tunja para una sede de Bogotá → "a 120 km del municipio". En los dos casos se puede confirmar después de aceptar el aviso (FR-007).
2. **Cambio de dirección (US1-4, FR-004)**:
   - Editar la dirección de la sede confirmada → vuelve a "Por confirmar".
   - El panel muestra la ubicación anterior como "no vigente" y, a los pocos segundos (cola), una sugerencia nueva.
   - El recorrido que la usa marca sus tramos como "sin calcular" y "falta confirmar la sede…".
3. **Organización que programa confirma (FR-006, opción B)**:
   - LOGÍSTICA de G abre "Sedes por confirmar", pestaña "Clientes" → ve las sedes de A y B con solicitudes que G programa, pero no las de C (cadena, la programa S).
   - Confirma una sede de B → queda registrado "confirmada por Gestor G".
   - Luego el ADMINISTRADOR de B la mueve y confirma → prevalece. LOGÍSTICA de G intenta moverla otra vez → aviso "La confirmó la organización dueña" (409).
   - LOGÍSTICA de G intenta `PUT /branches/{id}` de B → 403. Una sede de un Generador sin solicitudes de G → 404.
4. **Lote (US6, SC-006)**:
   - El staff de EcoLink lanza "Sugerir ubicaciones" sobre una organización con unas 20 sedes sin ubicación → la barra de progreso avanza a cerca de 1 por segundo.
   - Un segundo lanzamiento → "ya hay un lote en curso".
   - Al terminar, las sedes quedan "Por confirmar" o "Sin resultado"; **ninguna** "Confirmada".
   - Confirmar 3 desde el listado.
   - Mientras corre el lote, pedir una sugerencia individual → responde, o avisa "buscador ocupado, intente en unos segundos" sin romper nada.
5. **Km reales al guardar (US2, SC-002)**:
   - Recorrido de G en V1: base, 3 recolecciones y 1 descargue en P1, todos confirmados.
   - "Guardar" → los tramos muestran "calculando…" y, en menos de 10 s, km y duración con la etiqueta "calculado". El total deja de ser "parcial".
   - Con 20 paradas confirmadas, medir que todos los km lleguen en menos de 10 s.
6. **Manual frente a calculado (US2-2, US2-5, FR-010)**:
   - Escribir 15 km en el tramo 2 → etiqueta "manual". Guardar → se conserva.
   - Mover la parada 3 a la posición 1 y guardar → se recalculan los tramos calculados y el tramo manual sigue en 15.
   - "Recalcular este tramo" en el tramo manual → vuelve a "calculado".
7. **Parada sin ubicación (US2-3, US3-2, FR-011)**:
   - Agregar la recolección de la sede de Chía (sin confirmar) → no aparece en el mapa, la lista la marca "sin ubicación", los dos tramos que la tocan quedan vacíos, el total es "parcial" y aparece "Falta confirmar: Sede Chía" con el enlace "Confirmar ubicación".
   - Confirmarla desde ahí → los km se completan.
8. **Mapa del editor (US3, FR-012)**:
   - Abrir un recorrido de 5 paradas → base, marcadores numerados 1–5 (recolección y descargue con color e ícono distintos), plantas y la línea por carretera.
   - Arrastrar la parada 2 a la posición 4 → la numeración se actualiza al instante; la línea pasa a recta punteada en los tramos cambiados hasta guardar y recalcular.
   - Clic en un marcador → la parada se resalta en la lista; clic en la parada → el marcador se resalta.
   - Con lector de pantalla, la lista sigue siendo la vía principal: el mapa tiene `aria-label` y no atrapa el foco.
9. **Sugerir orden (US4, SC-003)**:
   - Recorrido de 8 recolecciones desordenadas a propósito (zigzag norte–sur) y 1 planta → "Sugerir orden" → en menos de 15 s ve el orden propuesto, los km actuales y los propuestos con la diferencia (menor) y los avisos.
   - "Descartar" → nada cambia.
   - "Aceptar" → la lista toma el orden, los km se marcan por recalcular y el recorrido queda "con cambios sin guardar". Guardar → km recalculados. Mover una parada a mano → se puede.
   - Con las dos recolecciones de franja estrecha imposibles de cumplir juntas → la propuesta las marca "llegaría después de su franja" y se puede aceptar igual (US4-4).
   - En un recorrido **Confirmado**, aceptar y guardar → aviso de reprogramación y los correos de la 012 (FR-019).
10. **Límites de Sugerir orden (US4-5, US4-6, FR-018)**:
    - Recorrido exclusivo → "no aplica, su orden es fijo".
    - Recorrido con 51 recolecciones confirmadas → "admite hasta 50".
    - Base sin ubicación → "confirme la ubicación de la base".
    - Con la sede de Chía sin confirmar → la propuesta la deja al final, marcada "sin ubicación".
    - Recorrido En ruta → el botón no aparece.
11. **Pendientes en el mapa (US5, FR-013)**:
    - En el panel de pendientes, "Ver en mapa" → las 10 directas aparecen como puntos (las "por confirmar", huecas) y las sin ubicación en la lista lateral.
    - Dibujar un rectángulo sobre el norte de Bogotá → quedan seleccionadas las 6 → "Agregar a recorrido nuevo" → el recorrido nace con esas 6.
    - Repetir con un polígono y con clic sobre puntos sueltos.
    - Filtrar por localidad → el mapa muestra solo lo filtrado.
12. **Solo lectura del Gestor de la cadena (FR-014, SC-005)**:
    - G abre el recorrido de S que incluye la solicitud de cadena de C → el mapa muestra solo la recolección de C y su planta, numeradas 1–2, **sin la base, sin línea y sin km**, y sin la recolección delegada.
    - Revisar en DevTools → Network que el JSON no trae coordenadas de otras paradas ni `leg_geometry`.
13. **Generador sin mapa (FR-014, D9/D10)**:
    - A y C abren su Solicitud de Cargue y su Solicitud de Descargue → sin mapa.
    - En DevTools, ningún JSON trae `latitude`, `longitude` ni `leg_geometry`. C no ve la planta.
14. **Sin clave de ORS**:
    - Vaciar `ORS_API_KEY`, `config:clear` y reiniciar el worker.
    - Abrir un recorrido → el mapa y los marcadores se ven; "Calcular km" y "Sugerir orden" aparecen deshabilitados con "No disponible (servicio de rutas sin configurar)"; los tramos se pueden escribir a mano; guardar y confirmar funcionan, y el estado del cálculo queda "No configurado".
    - "Sugerir punto" de una sede sigue funcionando: Nominatim no usa clave.
    - Revisar que la clave no aparece en ninguna respuesta ni en el HTML (con la clave puesta, buscarla en DevTools → Network y en el código fuente de la página: 0 coincidencias).
15. **Servicios caídos (FR-015, FR-022, SC-004)**:
    - Simular la caída con `NOMINATIM_BASE_URL=http://10.255.255.1` y `ORS_BASE_URL=http://10.255.255.1` (IP que no responde, provoca timeout) y `config:clear`.
    - En el navegador, bloquear `tiles.openfreemap.org` (DevTools → Network request blocking).
    - **Resultado esperado**:
      - el editor muestra "El mapa no está disponible" en lugar del mapa y la lista funciona;
      - guardar responde enseguida y los km quedan "Servicio de rutas no disponible";
      - "Sugerir orden" avisa "no disponible";
      - "Sugerir punto" avisa y permite marcar a mano, aunque sin mapa no se puede marcar, así que la sede queda "por confirmar" y el recorrido sigue igual;
      - armar, guardar, confirmar, poner En ruta, marcar Recogido o No recogido, Descargado y Finalizar funcionan de punta a punta.
    - Restaurar las URL y recalcular → los km llegan.
16. **Cuota agotada (edge case)**: con `ROUTING_PROVIDER=fake` y el modo `quota` del fake (variable `FAKE_ROUTING_MODE=quota`, solo en local), guardar → "Se agotó la cuota diaria del servicio gratuito; intente más tarde". Mientras dura el circuit breaker, "Calcular km" responde enseguida, sin esperar.
17. **Cambio de proveedor (SC-007)**: con `ROUTING_PROVIDER=fake` y `GEOCODER_PROVIDER=fake` → las mismas pantallas funcionan sin cambios. Las coordenadas confirmadas y los km ya guardados no cambian al cambiar de proveedor; solo se recalcula lo que se pida.
18. **Convivencia (decisión 7)**: el Calendario, el Tablero de Despacho, el mapa por localidad y el tablero de la 012 funcionan igual. Los km manuales de recorridos de la 012 siguen ahí, etiquetados "manual".
