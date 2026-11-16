{{--
    Spec 015 (US2, T021, aclaración 6, FR-014, research R6) -- plantilla v1 del
    manifiesto de descargue MDE, con la base del manifiesto de cargue v2/v3
    (spec 013/014): marca de agua en mosaico, "Página X de Y" (lo escribe
    PdfDocumentRenderer::renderPdf() con page_text), totales, firmas sin
    partir entre páginas y todas las horas en hora de Bogotá.
    D9/D10: solo lo de esta planta (grupos por tratamiento y gestor), sin
    Generadores, sus sedes ni otras paradas del recorrido.
    Todo texto pasa por {{ }}. Las únicas salidas sin escapar son los data-URI
    de las firmas, que arma el servidor desde PNG recodificados con GD.
--}}
@php($kg = fn ($value) => \App\Services\ManifestUnloadPdfRenderer::kg($value))
@php($percent = fn ($value) => \App\Services\ManifestUnloadPdfRenderer::percent($value))
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Manifiesto de descargue {{ $snapshot['manifest_number'] ?? '' }}</title>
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
        .signatures-block { page-break-inside: avoid; }
        table.signatures td { width: 50%; vertical-align: top; padding: 4px; border: 1px solid #d1d5db; }
        .signature-image { height: 22mm; }
        .signature-image img { max-height: 22mm; max-width: 80mm; }
        .muted { color: #6b7280; }
        .conciliation { color: #b45309; font-weight: bold; }
        .hash { font-size: 8pt; letter-spacing: 0.3pt; }
    </style>
</head>
<body>
@include('pdf.partials.watermark', ['marginTop' => '28mm', 'marginLeft' => '14mm'])
<header>
    <img src="{{ $logoPath }}" alt="EcoLink 360">
    <div class="title">
        <div class="name">EcoLink 360 · Manifiesto de descargue</div>
        <div class="number">{{ $snapshot['manifest_number'] ?? '' }}</div>
    </div>
</header>

<footer>
    Huella del documento: <span class="hash">{{ $groupedHash }}</span><br>
    Manifiesto {{ $snapshot['manifest_number'] ?? '' }} · Planta {{ $snapshot['plant']['name'] ?? '' }} · Plantilla {{ $templateVersion }}
</footer>

<main>
    <h2>Planta receptora</h2>
    <table class="data">
        <tr><td class="label">Gestor que recibe</td><td>{{ $snapshot['receiving_organization']['legal_name'] ?? '' }} · NIT {{ $snapshot['receiving_organization']['tax_id'] ?? '' }}</td></tr>
        <tr><td class="label">Planta</td><td>{{ $snapshot['plant']['name'] ?? '' }}</td></tr>
        <tr><td class="label">Dirección</td><td>{{ $snapshot['plant']['address'] ?? '—' }}</td></tr>
        <tr><td class="label">Hora de llegada al punto</td><td>{{ $arrivedAt }}</td></tr>
        <tr><td class="label">Hora del registro del peso</td><td>{{ $weighedAt }}</td></tr>
    </table>

    <h2>Transporte</h2>
    <table class="data">
        <tr><td class="label">Transportador</td><td>{{ $snapshot['carrier']['legal_name'] ?? '' }} · NIT {{ $snapshot['carrier']['tax_id'] ?? '' }}@if (! empty($snapshot['receiver_is_carrier'])) <strong>(Receptora = transportador)</strong>@endif</td></tr>
        <tr><td class="label">Recorrido</td><td>{{ $snapshot['route']['route_code'] ?? '' }}</td></tr>
        <tr><td class="label">Vehículo (placa)</td><td>{{ $snapshot['vehicle']['plate_number'] ?? '' }}</td></tr>
        <tr><td class="label">Conductor</td><td>{{ $snapshot['driver']['full_name'] ?? '' }} · {{ $snapshot['driver']['document_type'] ?? '' }} {{ $snapshot['driver']['document_number'] ?? '' }}</td></tr>
    </table>

    {{-- Spec 016 (decisión 2, R5): transbordos del recorrido; el descargue lo hace el vehículo nuevo. Sin el motivo (aclaración 10). --}}
    @if (! empty($snapshot['transfers']))
        <h2>Transbordo</h2>
        <table class="data">
            @foreach ($snapshot['transfers'] as $transfer)
                <tr>
                    <td class="label">{{ \App\Services\PdfDocumentRenderer::local($transfer['at'] ?? null) }}</td>
                    <td>De {{ $transfer['from_plate'] ?? '—' }} a {{ $transfer['to_plate'] ?? '—' }} · Conductor: {{ $transfer['new_driver_name'] ?? '—' }}</td>
                </tr>
            @endforeach
        </table>
    @endif

    <h2>Descargue por tratamiento y gestor</h2>
    <table class="lines">
        <thead>
            <tr><th>Tratamiento · Gestor</th><th>Residuos / Generadores</th><th>Cargado (kg)</th><th>Declarado (kg)</th><th>Recibido (kg)</th><th>Diferencia</th><th>Tolerancia</th></tr>
        </thead>
        <tbody>
            @foreach ($snapshot['groups'] ?? [] as $group)
                <tr>
                    <td>
                        {{ $group['treatment']['name'] ?? '' }}<br><span class="muted">{{ $group['gestor']['legal_name'] ?? '' }}</span>
                        @if (! empty($group['partial_reason']))
                            <br><span class="muted">Parcial: {{ $group['partial_reason'] }}</span>
                        @endif
                        @if (! empty($group['missing_weight_count']))
                            <br><span class="muted">Comparación incompleta: {{ $group['missing_weight_count'] }} sin peso</span>
                        @endif
                        @if (! empty($group['requires_conciliation']))
                            <br><span class="conciliation">Pendiente de conciliación</span>
                        @endif
                    </td>
                    <td class="number">{{ $group['waste_count'] ?? 0 }} / {{ $group['generator_count'] ?? 0 }}</td>
                    <td class="number">{{ $kg($group['loaded_weight_kg'] ?? null) }}</td>
                    <td class="number">{{ $kg($group['declared_unload_kg'] ?? null) }}</td>
                    <td class="number">{{ $kg($group['received_weight_kg'] ?? null) }}</td>
                    <td class="number">{{ $kg($group['discrepancy_kg'] ?? null) }}<br>{{ $percent($group['discrepancy_percentage'] ?? null) }}</td>
                    <td class="number">{{ $percent($group['tolerance_percent'] ?? null) }}</td>
                </tr>
            @endforeach
            <tr class="totals">
                <td colspan="2">Total ({{ count($snapshot['groups'] ?? []) }} {{ count($snapshot['groups'] ?? []) === 1 ? 'grupo' : 'grupos' }})</td>
                <td class="number">{{ $kg($totals['loaded']) }}</td>
                <td class="number">{{ $kg($totals['declared']) }}</td>
                <td class="number">{{ $kg($totals['received']) }}</td>
                <td class="number">{{ $kg($totals['discrepancy']) }}</td>
                <td></td>
            </tr>
        </tbody>
    </table>
    @if (! empty($snapshot['requires_conciliation']))
        <p class="conciliation">Este descargue quedó pendiente de conciliación: al menos una diferencia supera la tolerancia.</p>
    @endif

    <div class="signatures-block">
    <h2>Firmas</h2>
    <table class="signatures">
        <tr>
            @forelse ($signatures as $signature)
                <td>
                    <strong>{{ $signature['label'] }}</strong><br>
                    <div class="signature-image"><img src="{!! $signature['image_data_uri'] !!}" alt="Firma"></div>
                    {{ $signature['signer_name'] ?? '' }}<br>
                    {{ $signature['signer_document_type'] ?? '' }} {{ $signature['signer_document_number'] ?? '' }}<br>
                    Firmó: {{ $signature['signed_at_local'] }}
                </td>
            @empty
                <td class="muted">Sin firmas.</td>
            @endforelse
        </tr>
    </table>

    <p class="muted">Huella del documento: <span class="hash">{{ $groupedHash }}</span>. Firma electrónica simple: trazo, identidad, hora del servidor y huella del contenido.</p>
    </div>
</main>
</body>
</html>
