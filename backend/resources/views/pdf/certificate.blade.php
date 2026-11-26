{{--
    Spec 021 (T016, research R8, FR-010, D-CER-05) -- certificado de
    tratamiento y disposición final, sobre la base de los manifiestos (spec
    013/015): marca de agua en mosaico, "Página X de Y" (lo escribe
    PdfDocumentRenderer::renderPdf() con page_text), horas en hora de Bogotá,
    firma sin partir entre páginas y la huella de contenido en el pie.
    Todo texto pasa por {{ }}. Las únicas salidas sin escapar son los data-URI
    de la firma (PNG recodificado con GD) y del QR, que arma el servidor.
--}}
@php($kg = fn ($value) => \App\Services\Certificates\CertificatePdfRenderer::kg($value))
@php($date = fn ($value) => \App\Services\Certificates\CertificatePdfRenderer::date($value))
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Certificado {{ $snapshot['certificate_code'] ?? '' }}</title>
    <style>
        @page { margin: 28mm 14mm 22mm 14mm; }
        body { font-family: 'DejaVu Sans', sans-serif; font-size: 9pt; color: #1f2937; }
        header { position: fixed; top: -22mm; left: 0; right: 0; height: 18mm; border-bottom: 2px solid #15803d; }
        header img { height: 12mm; }
        header .title { position: absolute; right: 0; top: 0; text-align: right; }
        header .title .name { font-size: 12pt; font-weight: bold; color: #15803d; }
        header .title .number { font-size: 11pt; font-weight: bold; }
        footer { position: fixed; bottom: -16mm; left: 0; right: 0; height: 12mm; border-top: 1px solid #9ca3af; font-size: 7.5pt; color: #4b5563; }
        h2 { font-size: 10pt; color: #15803d; margin: 10px 0 4px 0; border-bottom: 1px solid #d1d5db; }
        table { width: 100%; border-collapse: collapse; }
        table.data td { padding: 2px 4px; vertical-align: top; }
        table.data td.label { width: 34%; color: #4b5563; }
        table.lines th { background: #ecfdf5; text-align: left; padding: 3px; border: 1px solid #d1d5db; font-size: 8pt; }
        table.lines td { padding: 3px; border: 1px solid #d1d5db; font-size: 8pt; }
        table.lines td.number { text-align: right; }
        table.lines tr.totals td { font-weight: bold; background: #f3f4f6; border-top: 2px solid #9ca3af; }
        .signature-block { page-break-inside: avoid; }
        table.signature td { vertical-align: top; padding: 4px; border: 1px solid #d1d5db; }
        .signature-image img { max-height: 22mm; max-width: 80mm; }
        .qr img { width: 34mm; height: 34mm; }
        .muted { color: #6b7280; }
        .hash { font-size: 8pt; letter-spacing: 0.3pt; }
    </style>
</head>
<body>
@include('pdf.partials.watermark', ['marginTop' => '28mm', 'marginLeft' => '14mm'])
<header>
    <img src="{{ $logoPath }}" alt="EcoLink 360">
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
    <h2>Certificado</h2>
    <table class="data">
        <tr><td class="label">Número</td><td>{{ $snapshot['certificate_code'] ?? '' }}</td></tr>
        <tr><td class="label">Fecha de emisión</td><td>{{ $issuedAt }}</td></tr>
        <tr><td class="label">Vigente hasta</td><td>{{ $expiresOn }}</td></tr>
        @if (! empty($snapshot['replaces_code']))
            <tr><td class="label">Reemplaza a</td><td>{{ $snapshot['replaces_code'] }}</td></tr>
        @endif
        <tr><td class="label">Solicitud de servicio</td><td>{{ $snapshot['service_request']['code'] ?? '—' }}</td></tr>
    </table>

    <h2>Gestor que emite</h2>
    <table class="data">
        <tr><td class="label">Razón social</td><td>{{ $snapshot['gestor']['legal_name'] ?? '' }}</td></tr>
        <tr><td class="label">NIT</td><td>{{ $snapshot['gestor']['tax_id'] ?? '—' }}</td></tr>
    </table>

    <h2>Generador</h2>
    <table class="data">
        <tr><td class="label">Razón social</td><td>{{ $snapshot['generator']['legal_name'] ?? '' }}</td></tr>
        <tr><td class="label">NIT</td><td>{{ $snapshot['generator']['tax_id'] ?? '—' }}</td></tr>
        <tr><td class="label">Sede</td><td>{{ $snapshot['branch']['name'] ?? '' }}</td></tr>
        <tr><td class="label">Dirección de la sede</td><td>{{ $snapshot['branch']['address'] ?? '—' }}</td></tr>
    </table>

    <h2>Residuos tratados</h2>
    <table class="lines">
        <thead>
            <tr><th>Residuo</th><th>Corriente</th><th>Peligrosidad</th><th>Cantidad (kg)</th><th>Tratado desde</th><th>Tratado hasta</th><th>Tratamiento</th><th>Método de disposición final</th></tr>
        </thead>
        <tbody>
            @foreach ($snapshot['items'] ?? [] as $item)
                <tr>
                    <td>{{ $item['waste_name'] ?? '' }}</td>
                    <td>{{ $item['streams'] ?? '—' }}</td>
                    <td>{{ $item['hazard'] ?? '—' }}</td>
                    <td class="number">{{ $kg($item['quantity_kg'] ?? null) }}</td>
                    <td>{{ $date($item['treated_from'] ?? null) }}</td>
                    <td>{{ $date($item['treated_until'] ?? null) }}</td>
                    <td>{{ $item['treatment_name'] ?? '' }}</td>
                    <td>{{ $item['disposal_method'] ?? '' }}</td>
                </tr>
            @endforeach
            <tr class="totals">
                <td colspan="3">Total ({{ count($snapshot['items'] ?? []) }} {{ count($snapshot['items'] ?? []) === 1 ? 'residuo' : 'residuos' }})</td>
                <td class="number">{{ $kg($snapshot['total_kg'] ?? null) }}</td>
                <td colspan="4"></td>
            </tr>
        </tbody>
    </table>

    <div class="signature-block">
        <h2>Responsable técnico</h2>
        <table class="signature">
            <tr>
                <td style="width: 62%;">
                    <div class="signature-image"><img src="{!! $signatureDataUri !!}" alt="Firma"></div>
                    {{ $snapshot['signer']['name'] ?? '' }}<br>
                    {{ $snapshot['signer']['document_type'] ?? '' }} {{ $snapshot['signer']['document_number'] ?? '' }}<br>
                    Firmó: {{ $issuedAt }}
                </td>
                <td class="qr" style="width: 38%; text-align: center;">
                    <img src="{!! $qrDataUri !!}" alt="Código QR de verificación"><br>
                    <span class="muted">Escanee para verificar la autenticidad y el estado del certificado.</span>
                </td>
            </tr>
        </table>
        <p class="muted">Huella de contenido: <span class="hash">{{ $groupedHash }}</span>. Firma electrónica simple: trazo, identidad, hora del servidor y huella del contenido.</p>
    </div>
</main>
</body>
</html>
