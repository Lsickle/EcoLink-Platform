<?php

/*
|--------------------------------------------------------------------------
| dompdf endurecido -- spec 013 (research R1.4, T005)
|--------------------------------------------------------------------------
|
| Dependencias aprobadas por el usuario el 2026-11-10: barryvdh/laravel-dompdf
| 3.1.2 y dompdf/dompdf ^3.1.6 (parches de los CVE de julio de 2026).
|
| El único documento que se genera es el manifiesto de cargue
| (`resources/views/pdf/manifest-load.blade.php`). Nada que escriba un usuario
| llega como HTML (todo pasa por `{{ }}`) y las firmas entran como data-URI de
| PNG recodificados con GD (`SignatureImageValidator`). Aun así:
|
|   - sin PHP, sin JavaScript y sin recursos remotos (SSRF);
|   - `chroot` solo a `resources/pdf`: un `file://` fuera de ahí (por ejemplo
|     `/etc/passwd` o el `.env`) no se lee (LFI);
|   - protocolos permitidos: solo `data://` y `file://`;
|   - DejaVu Sans (tildes, ñ, €, °), sin subsetting por rendimiento. dompdf carga sus fuentes
|     incluidas desde `vendor/dompdf/dompdf/lib/fonts` por su propio
|     registro de fuentes, no como recurso `file://`, así que el chroot no las
|     bloquea (verificado por `tests/Feature/Pdf/DompdfHardeningTest.php`).
|
| `font_dir`/`font_cache` y `temp_dir` son directorios escribibles de
| `storage/` (con su `.gitignore`).
*/

return [

    'show_warnings' => false,

    'public_path' => null,

    'convert_entities' => true,

    'options' => [
        'font_dir' => storage_path('fonts'),
        'font_cache' => storage_path('fonts'),
        'temp_dir' => storage_path('app/dompdf-tmp'),

        'chroot' => [resource_path('pdf')],

        'allowed_protocols' => [
            'data://' => ['rules' => []],
            'file://' => ['rules' => []],
        ],

        'artifactPathValidation' => null,
        'log_output_file' => null,

        // Prueba en el navegador (2026-11-10): con subsetting cada PDF tardaba ~5 s
        // (php-font-lib subsetea cada familia); sin él ~1 s y < 1 MB con DejaVu
        // Sans y Bold enteras (la plantilla ya no usa DejaVu Sans Mono).
        'enable_font_subsetting' => false,
        'pdf_backend' => 'CPDF',
        'default_media_type' => 'print',
        'default_paper_size' => 'letter',
        'default_paper_orientation' => 'portrait',
        'default_font' => 'DejaVu Sans',
        'dpi' => 96,

        'enable_php' => false,
        'enable_javascript' => false,
        'enable_remote' => false,
        'allowed_remote_hosts' => null,

        'font_height_ratio' => 1.1,
        'enable_html5_parser' => true,
    ],

];
