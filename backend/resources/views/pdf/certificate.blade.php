{{--
    Spec 021 (T016, research R8, FR-010, D-CER-05), con el formato de la spec
    029 (FR-006 a FR-008; Clarifications 5 a 10): certificado de tratamiento y
    disposición final en carta horizontal. Encabezado con el logo del gestor
    (o su razón social) y EcoLink pequeño; cabecera en grilla (gestor,
    generador y sede, número/emisión/QR, solicitud, transportador); residuos
    a todo el ancho sin corriente, peligrosidad ni método; las tres firmas
    lado a lado. Sin vigencia. Marca de agua en mosaico, "Página X de Y" (lo
    escribe PdfDocumentRenderer::renderPdf()), horas en hora de Bogotá y la
    huella de contenido en el pie. Todo texto pasa por {{ }}. Las únicas
    salidas sin escapar son los data-URI PNG (trazos recodificados con GD,
    logo del gestor recodificado con GD y QR) que arma el servidor.

    $portrait (variante para comparar; CertificatePdfRenderer::ORIENTATION):
    carta vertical con la misma grilla, columnas y tamaños ajustados al ancho
    (187,9 mm útiles) y la marca de agua vertical.
--}}
@php($kg = fn ($value) => \App\Services\Certificates\CertificatePdfRenderer::kg($value))
@php($date = fn ($value) => \App\Services\Certificates\CertificatePdfRenderer::date($value))
@php($local = fn ($value) => \App\Services\PdfDocumentRenderer::local($value))
@php($portrait = $portrait ?? false)
@php($columns = $portrait ? ['35%', '12%', '12.5%', '12.5%', '28%'] : ['31%', '11%', '11%', '11%', '36%'])
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Certificado {{ $snapshot['certificate_code'] ?? '' }}</title>
    <style>
        @page { margin: 26mm 14mm 22mm 14mm; }
        body { font-family: 'DejaVu Sans', sans-serif; font-size: 8.5pt; color: #1f2937; }
        header { position: fixed; top: -21mm; left: 0; right: 0; height: 18mm; border-bottom: 2px solid #15803d; }
        header .brand { position: absolute; left: 0; top: 0; }
        header .brand img.gestor { max-height: 12mm; max-width: 70mm; }
        header .brand .gestor-name { font-size: 13pt; font-weight: bold; color: #111827; }
        header .brand .via { font-size: 6.5pt; color: #6b7280; margin-top: 1mm; }
        header .brand .via img { height: 3.2mm; vertical-align: middle; }
        header .title { position: absolute; right: 0; top: 0; text-align: right; }
        header .title .name { font-size: 12pt; font-weight: bold; color: #15803d; }
        header .title .number { font-size: 11pt; font-weight: bold; }
        footer { position: fixed; bottom: -16mm; left: 0; right: 0; height: 12mm; border-top: 1px solid #9ca3af; font-size: 7pt; color: #4b5563; }
        table { width: 100%; border-collapse: collapse; }
        table.grid > tbody > tr > td { width: 33.33%; vertical-align: top; border: 1px solid #d1d5db; padding: 4px 6px; }
        .cell-title { font-size: 7.5pt; font-weight: bold; color: #15803d; text-transform: uppercase; letter-spacing: 0.3pt; margin-bottom: 2px; }
        .label { color: #6b7280; }
        .strong { font-weight: bold; }
        table.issue td { padding: 0; vertical-align: top; }
        .qr img { width: 24mm; height: 24mm; }
        h2 { font-size: 9pt; color: #15803d; margin: 8px 0 3px 0; }
        table.lines th { background: #ecfdf5; text-align: left; padding: 3px 4px; border: 1px solid #d1d5db; font-size: 8pt; }
        table.lines td { padding: 3px 4px; border: 1px solid #d1d5db; font-size: 8pt; }
        table.lines td.number, table.lines th.number { text-align: right; }
        table.lines tr.totals td { font-weight: bold; background: #f3f4f6; border-top: 2px solid #9ca3af; }
        .signatures { page-break-inside: avoid; margin-top: 4px; }
        table.signatures td { width: 33.33%; vertical-align: top; border: 1px solid #d1d5db; padding: 4px 6px; }
        .signature-image { height: 13mm; }
        .signature-image img { max-height: 12mm; max-width: 60mm; }
        .muted { color: #6b7280; }
        .hash { font-size: 7.5pt; letter-spacing: 0.3pt; }
        @if ($portrait)
        body { font-size: 7.8pt; }
        header .brand img.gestor { max-height: 11mm; max-width: 60mm; }
        header .brand .gestor-name { font-size: 11pt; max-width: 85mm; }
        header .title .name { font-size: 10pt; }
        header .title .number { font-size: 10pt; }
        table.grid > tbody > tr > td { padding: 3px 5px; }
        .cell-title { font-size: 7pt; }
        .qr img { width: 20mm; height: 20mm; }
        table.lines th, table.lines td { font-size: 7.4pt; padding: 2px 3px; }
        table.signatures td { padding: 3px 5px; }
        .signature-image { height: 12mm; }
        .signature-image img { max-height: 11mm; max-width: 52mm; }
        footer { font-size: 6.5pt; padding-right: 30mm; }
        .hash { font-size: 6.8pt; }
        table.grid > tbody > tr > td.issue-cell { width: 36%; }
        table.grid > tbody > tr > td.party-cell { width: 32%; }
        @endif
        .nowrap { white-space: nowrap; }
    </style>
</head>
<body class="{{ $portrait ? 'portrait' : 'landscape' }}">
{{-- Code-review 3: la marca de agua del tamaño de la hoja (apaisada en horizontal). --}}
@include('pdf.partials.watermark', ['marginTop' => '26mm', 'marginLeft' => '14mm', 'pageWidth' => $portrait ? '215.9mm' : '279.4mm', 'pageHeight' => $portrait ? '279.4mm' : '215.9mm'])
<header>
    <div class="brand">
        @if ($gestorLogoDataUri !== null)
            <img class="gestor" src="{!! $gestorLogoDataUri !!}" alt="{{ $snapshot['gestor']['legal_name'] ?? '' }}">
        @else
            <div class="gestor-name">{{ $snapshot['gestor']['legal_name'] ?? '' }}</div>
        @endif
        <div class="via">Emitido a través de EcoLink <img src="{{ $logoPath }}" alt="EcoLink"></div>
    </div>
    <div class="title">
        <div class="name">Certificado de tratamiento y disposición final</div>
        <div class="number">{{ $snapshot['certificate_code'] ?? '' }}</div>
    </div>
</header>

<footer>
    Huella de contenido: <span class="hash">{{ $groupedHash }}</span><br>
    Certificado {{ $snapshot['certificate_code'] ?? '' }} · Versión {{ $snapshot['version_number'] ?? 1 }} · Verificable en {{ $verificationUrl }}
</footer>

<main>
    <table class="grid">
        <tr>
            <td class="party-cell">
                <div class="cell-title">Gestor que emite</div>
                <div class="strong">{{ $snapshot['gestor']['legal_name'] ?? '' }}</div>
                <div><span class="label">NIT</span> {{ $snapshot['gestor']['tax_id'] ?? '—' }}</div>
            </td>
            <td class="party-cell">
                <div class="cell-title">Generador y sede</div>
                <div class="strong">{{ $snapshot['generator']['legal_name'] ?? '' }}</div>
                <div><span class="label">NIT</span> {{ $snapshot['generator']['tax_id'] ?? '—' }}</div>
                <div><span class="label">Sede</span> {{ $snapshot['branch']['name'] ?? '' }}</div>
                <div><span class="label">Dirección</span> {{ $snapshot['branch']['address'] ?? '—' }}</div>
            </td>
            <td class="issue-cell">
                <table class="issue">
                    <tr>
                        <td>
                            <div class="cell-title">Certificado</div>
                            <div><span class="label">Número</span> <span class="strong nowrap">{{ $snapshot['certificate_code'] ?? '' }}</span></div>
                            <div><span class="label">Emisión</span> <span class="nowrap">{{ $issuedAt }}</span></div>
                            <div><span class="label">Versión</span> {{ $snapshot['version_number'] ?? 1 }}</div>
                            @if (! empty($snapshot['replaces_code']))
                                <div><span class="label">Reemplaza a</span> {{ $snapshot['replaces_code'] }}</div>
                            @endif
                        </td>
                        <td class="qr" style="width: {{ $portrait ? '21mm' : '26mm' }}; text-align: right;">
                            <img src="{!! $qrDataUri !!}" alt="Código QR de verificación">
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
        <tr>
            <td>
                <div class="cell-title">Solicitud de servicio</div>
                <div class="strong">{{ $snapshot['service_request']['code'] ?? '—' }}</div>
                <div class="muted">Escanee el QR para verificar la autenticidad y el estado del certificado.</div>
            </td>
            <td colspan="2" style="width: 66.66%;">
                <div class="cell-title">Transportador</div>
                @forelse ($snapshot['carriers'] ?? [] as $carrier)
                    <div>
                        <span class="strong">{{ $carrier['legal_name'] ?? '' }}</span>
                        · <span class="label">NIT</span> {{ $carrier['tax_id'] ?? '—' }}
                        · <span class="label">{{ count($carrier['plates'] ?? []) === 1 ? 'Placa' : 'Placas' }}</span> {{ implode(', ', $carrier['plates'] ?? []) }}
                    </div>
                @empty
                    <div>—</div>
                @endforelse
            </td>
        </tr>
    </table>

    <h2>Residuos tratados</h2>
    <table class="lines">
        <thead>
            <tr><th style="width: {{ $columns[0] }};">Residuo</th><th class="number" style="width: {{ $columns[1] }};">Cantidad (kg)</th><th style="width: {{ $columns[2] }};">Tratado desde</th><th style="width: {{ $columns[3] }};">Tratado hasta</th><th style="width: {{ $columns[4] }};">Tratamiento</th></tr>
        </thead>
        <tbody>
            @foreach ($snapshot['items'] ?? [] as $item)
                <tr>
                    <td>{{ $item['waste_name'] ?? '' }}</td>
                    <td class="number">{{ $kg($item['quantity_kg'] ?? null) }}</td>
                    <td>{{ $date($item['treated_from'] ?? null) }}</td>
                    <td>{{ $date($item['treated_until'] ?? null) }}</td>
                    <td>{{ $item['treatment_name'] ?? '' }}</td>
                </tr>
            @endforeach
            <tr class="totals">
                <td>Total ({{ count($snapshot['items'] ?? []) }} {{ count($snapshot['items'] ?? []) === 1 ? 'residuo' : 'residuos' }})</td>
                <td class="number">{{ $kg($snapshot['total_kg'] ?? null) }}</td>
                <td colspan="3"></td>
            </tr>
        </tbody>
    </table>

    <div class="signatures">
        <h2>Firmas</h2>
        <table class="signatures">
            <tr>
                @foreach ($snapshot['signatures'] ?? [] as $signature)
                    <td>
                        <div class="cell-title">{{ $signature['label'] ?? '' }}</div>
                        <div class="signature-image">
                            @if (isset($signatureDataUris[$signature['slot']]))
                                <img src="{!! $signatureDataUris[$signature['slot']] !!}" alt="Firma de {{ $signature['label'] ?? '' }}">
                            @endif
                        </div>
                        <div class="strong">{{ $signature['name'] ?? '' }}</div>
                        <div>{{ $signature['document_type'] ?? '' }} {{ $signature['document_number'] ?? '' }}</div>
                        <div class="muted">Firmó: {{ $local($signature['signed_at'] ?? null) }}</div>
                    </td>
                @endforeach
            </tr>
        </table>
        <p class="muted" style="margin: 2px 0 0 0;">Firma electrónica simple: trazo, identidad, hora del servidor y huella del contenido de cada casilla (huella en el pie).</p>
    </div>
</main>
</body>
</html>
