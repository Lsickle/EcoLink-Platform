# Quickstart: validar la carga masiva de residuos en Excel

## Prerrequisitos

- Contenedores arriba (`docker compose up -d` en `backend/`).
- Frontend en `frontend/apps/next` (`yarn dev`) solo para la verificación manual.
- Un usuario de un Generador con al menos una sede activa, y un usuario de un Subgestor o Gestor con relación activa con ese Generador.

## Pruebas automáticas

```bash
# Backend: plantilla, carga y la carga de Generadores (protege el refactor del lector compartido)
cd backend
docker compose exec -T laravel.test php artisan test --compact --filter="WasteBulkImport|GeneratorBulkImport"

# Frontend: pantalla y cliente de API
cd frontend/apps/next
yarn vitest run features/admin/WasteBulkImportScreen.test.tsx
```

Resultados esperados (ver `contracts/api.md` y `data-model.md`):

- La plantilla de un Generador lista solo sus sedes activas y los valores activos de cada catálogo; los obligatorios llevan `*` rojo y cada encabezado tiene nota.
- Un Subgestor sin relación activa recibe 403 al pedir la plantilla o al cargar para ese Generador.
- Una fila completa crea un residuo en Borrador con sus clasificaciones; una fila incompleta se reporta con su número y lo que falta.
- "kilogramo" y "Metro Cubico" se reconocen como "Kilogramo" y "Metro Cúbico".
- Un CSV, un Excel sin la hoja "Residuos", una fórmula, un zip inflado y una celda en XFD se tratan como en la carga de Generadores.
- Más de 1000 filas: se procesan 1000 y el resultado avisa del resto.

## Verificación manual en el navegador

1. Carga Masiva de Residuos → "Declarar para" un Generador vinculado → descargar la plantilla.
2. Abrir el Excel: comprobar las listas de sede, categoría, unidad, frecuencia y estado físico, el `*` rojo y las notas.
3. Llenar dos filas (una completa y otra sin categoría) y subir el archivo: se crea un residuo y la otra fila aparece con su número y motivo.
4. Abrir el residuo creado y declararlo sin editarlo.
