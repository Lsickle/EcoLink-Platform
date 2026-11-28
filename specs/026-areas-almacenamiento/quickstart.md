# Quickstart: spec 026

```bash
cd backend && ./vendor/bin/sail artisan migrate && ./vendor/bin/sail artisan db:seed --class=PermissionSeeder && ./vendor/bin/sail artisan db:seed --class=RolePermissionSeeder
docker compose exec -T laravel.test php artisan test --compact --filter='StorageArea|StorageFloor|StorageLayout|BranchLocation'
```

Navegador (Administrador de un gestor, sede con planta):
1. Sede → "Áreas de almacenamiento" → crear Piso 1 → área rectangular 20 × 12 m → dividir y arrastrar líneas → guardar → recargar: igual.
2. Forma libre: mover y agregar vértices; elipse: cambiar diámetros.
3. Umbrales inválidos → rechazo; capacidad y unidad por espacio.
4. Dos pestañas editando la misma área → la segunda recibe aviso de cambio.
5. Operaciones de la misma organización: solo lectura. Otra organización: 404.
6. Los muelles (citas de recepción) siguen igual.
