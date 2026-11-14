{{--
    Spec 013 -- plantilla del manifiesto de cargue (FR-009, FR-010, research R1.4).
    v2 (2026-11-11): marca de agua en mosaico, "Página X de Y", totales de Kg y m³
    y bloque de firmas sin partir entre páginas.
    v3 (spec 014, FR-012, FR-027): "Hora de llegada al punto" y "Hora de
    generación del manifiesto" en vez de "Fecha y hora de la recolección";
    todas las horas en hora de Bogotá (no la zona de la instantánea).
    Aclaración 41 (T061a, M5): en un reemplazo la misma hora (`collected_at`,
    la de la recolección original) se rotula "Hora de recolección".
    Propuesta estándar, ajustable cuando haya un formato oficial (decisión 7).
    Todo texto pasa por {{ }}. Las únicas salidas sin escapar son los data-URI
    de las firmas, que arma el servidor desde PNG recodificados con GD.
    CSS 2.1 en línea, tablas con <thead> y pie fijo (dompdf, sin flex ni grid).
--}}
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Manifiesto de cargue {{ $snapshot['manifest_number'] ?? '' }}</title>
    <style>
        @page { margin: 28mm 14mm 22mm 14mm; }
        body { font-family: 'DejaVu Sans', sans-serif; font-size: 9pt; color: #1f2937; }
        header { position: fixed; top: -22mm; left: 0; right: 0; height: 18mm; border-bottom: 2px solid #15803d; }
        header img { height: 12mm; }
        header .title { position: absolute; right: 0; top: 0; text-align: right; }
        header .title .name { font-size: 13pt; font-weight: bold; color: #15803d; }
        header .title .number { font-size: 11pt; font-weight: bold; }
        footer { position: fixed; bottom: -16mm; left: 0; right: 0; height: 12mm; border-top: 1px solid #9ca3af; font-size: 7.5pt; color: #4b5563; }
        h2 { font-size: 10pt; color: #15803d; margin: 10px 0 4px 0; border-bottom: 1px solid #d1d5db; }
        table { width: 100%; border-collapse: collapse; }
        table.data td { padding: 2px 4px; vertical-align: top; }
        table.data td.label { width: 34%; color: #4b5563; }
        table.lines th { background: #ecfdf5; text-align: left; padding: 3px; border: 1px solid #d1d5db; font-size: 8pt; }
        table.lines td { padding: 3px; border: 1px solid #d1d5db; }
        table.lines td.number { text-align: right; }
        table.lines tr.totals td { font-weight: bold; background: #f3f4f6; border-top: 2px solid #9ca3af; }
        /* v2: el título, las firmas y la nota van siempre juntos en una misma página. */
        .signatures-block { page-break-inside: avoid; }
        table.signatures td { width: 50%; vertical-align: top; padding: 4px; border: 1px solid #d1d5db; }
        .signature-image { height: 22mm; }
        .signature-image img { max-height: 22mm; max-width: 80mm; }
        .muted { color: #6b7280; }
        .remote { color: #92400e; font-weight: bold; }
        /* Sin DejaVu Sans Mono: cada familia extra suma ~1,5 s y ~300 KB al PDF. */
        .hash { font-size: 8pt; letter-spacing: 0.3pt; }
    </style>
</head>
<body>
{{-- Marca de agua: el logo en mosaico a 30° sobre toda la hoja (márgenes = los del @page). --}}
@include('pdf.partials.watermark', ['marginTop' => '28mm', 'marginLeft' => '14mm'])
<header>
    <img src="{{ $logoPath }}" alt="EcoLink 360">
    <div class="title">
        <div class="name">EcoLink 360 · Manifiesto de cargue</div>
        <div class="number">{{ $snapshot['manifest_number'] ?? '' }}</div>
    </div>
</header>

<footer>
    Huella del documento: <span class="hash">{{ $groupedHash }}</span><br>
    Manifiesto {{ $snapshot['manifest_number'] ?? '' }} · Transportador {{ $snapshot['carrier']['legal_name'] ?? '' }} · Plantilla {{ $templateVersion }}{{-- "Página X de Y" lo escribe ManifestLoadPdfRenderer::renderPdf() con page_text. --}}
</footer>

<main>
    <h2>Generador</h2>
    <table class="data">
        <tr><td class="label">Razón social</td><td>{{ $snapshot['generator']['legal_name'] ?? '' }}</td></tr>
        <tr><td class="label">NIT</td><td>{{ $snapshot['generator']['tax_id'] ?? '' }}</td></tr>
        <tr><td class="label">Sede de recolección</td><td>{{ $snapshot['branch']['name'] ?? '' }}</td></tr>
        <tr><td class="label">Dirección</td><td>{{ collect([$snapshot['branch']['address'] ?? null, $snapshot['branch']['municipality'] ?? null])->filter()->implode(', ') }}</td></tr>
        <tr><td class="label">Hora de llegada al punto</td><td>{{ $arrivedAt }}</td></tr>
        <tr><td class="label">{{ $isReplacement ? 'Hora de recolección' : 'Hora de generación del manifiesto' }}</td><td>{{ $collectedAt }}</td></tr>
    </table>

    <h2>Transporte</h2>
    <table class="data">
        <tr><td class="label">Transportador</td><td>{{ $snapshot['carrier']['legal_name'] ?? '' }} · NIT {{ $snapshot['carrier']['tax_id'] ?? '' }}</td></tr>
        <tr><td class="label">Vehículo (placa)</td><td>{{ $snapshot['vehicle']['plate_number'] ?? '' }}</td></tr>
        <tr><td class="label">Conductor</td><td>{{ $snapshot['driver']['full_name'] ?? '' }} · {{ $snapshot['driver']['document_type'] ?? '' }} {{ $snapshot['driver']['document_number'] ?? '' }}</td></tr>
        @if (! empty($snapshot['plant_masked']) || empty($snapshot['destination_plant']))
            <tr><td class="label">Planta de destino</td><td>asignada por el transportador</td></tr>
        @else
            <tr><td class="label">Planta de destino</td><td>{{ $snapshot['destination_plant']['name'] ?? '' }} · {{ $snapshot['destination_plant']['address'] ?? '' }}</td></tr>
        @endif
    </table>

    <h2>Residuos</h2>
    <table class="lines">
        <thead>
            <tr><th>#</th><th>Residuo</th><th>Corriente</th><th>Peligrosidad</th><th>Cantidad real</th><th>Unidad</th><th>Kg</th><th>m³</th></tr>
        </thead>
        <tbody>
            @foreach ($snapshot['lines'] ?? [] as $line)
                <tr>
                    <td>{{ $line['line_number'] ?? '' }}</td>
                    <td>
                        {{ $line['waste']['name'] ?? '' }}
                        @if (! empty($line['waste']['code']))
                            <br><span class="muted">{{ $line['waste']['code'] }}</span>
                        @endif
                        {{-- Spec 014 (US5, FR-033): residuo agregado en el punto. --}}
                        @if (! empty($line['added_on_site']))
                            <br><span class="muted">Incluido en sitio a solicitud del Generador</span>
                        @endif
                    </td>
                    <td>{{ $line['classification']['stream'] ?? '—' }}</td>
                    <td>{{ empty($line['classification']['hazard']) ? '—' : implode(', ', $line['classification']['hazard']) }}</td>
                    <td class="number">{{ \App\Services\ColombianNumber::format($line['quantity'] ?? null) ?? '' }}</td>
                    <td>{{ $line['unit'] ?? '' }}</td>
                    <td class="number">{{ \App\Services\ColombianNumber::format($line['actual_weight_kg'] ?? null) ?? '—' }}</td>
                    <td class="number">{{ \App\Services\ColombianNumber::format($line['actual_volume_m3'] ?? null) ?? '—' }}</td>
                </tr>
            @endforeach
            <tr class="totals">
                <td colspan="6">Total ({{ $totals['count'] }} {{ $totals['count'] === 1 ? 'residuo' : 'residuos' }})</td>
                <td class="number">{{ \App\Services\ColombianNumber::format($totals['weight_kg']) ?? '—' }}</td>
                <td class="number">{{ \App\Services\ColombianNumber::format($totals['volume_m3']) ?? '—' }}</td>
            </tr>
        </tbody>
    </table>

    <div class="signatures-block">
    <h2>Firmas</h2>
    <table class="signatures">
        <tr>
            @foreach ($signatures as $signature)
                <td>
                    <strong>{{ $signature['label'] }}</strong><br>
                    <div class="signature-image"><img src="{!! $signature['image_data_uri'] !!}" alt="Firma"></div>
                    {{ $signature['signer_name'] }}<br>
                    {{ $signature['signer_document_type'] }} {{ $signature['signer_document_number'] }}@if (! $signature['is_registered_contact']) <span class="muted">(no registrado como contacto)</span>@endif<br>
                    Firmó: {{ $signature['signed_at_local'] }}
                    @if ($signature['capture_mode'] === 'REMOTE' && $signature['role'] === 'DRIVER')
                        {{-- Spec 014 (T068, aclaración 32): firma remota del transportador en un reemplazo. --}}
                        <br><span class="remote">Firma remota del transportador por {{ $signature['recorded_by_name'] }}</span>, {{ $signature['signed_at_local'] }}
                    @elseif ($signature['capture_mode'] === 'REMOTE')
                        <br><span class="remote">Firmado de forma remota por {{ $signature['recorded_by_name'] }}</span>, {{ $signature['signed_at_local'] }}
                    @endif
                </td>
            @endforeach
        </tr>
    </table>

    <p class="muted">Huella del documento: <span class="hash">{{ $groupedHash }}</span>. Firma electrónica simple: trazo, identidad declarada, hora del servidor y huella del contenido.</p>
    </div>
</main>
</body>
</html>
