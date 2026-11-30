{{--
    Marca de agua en mosaico (App\Services\PdfWatermark), reutilizable por los
    PDF de EcoLink. Un bloque fijo: dompdf lo repite detrás de cada página.
    Los márgenes del @page de la plantilla se compensan para cubrir la hoja
    completa, de borde a borde.

    Parámetros: $marginTop y $marginLeft, iguales a los del @page (ej. '28mm');
    opcionales $pageWidth y $pageHeight en mm (por defecto carta vertical,
    '215.9mm' × '279.4mm'; el certificado apaisado pasa '279.4mm' × '215.9mm').
--}}
@php
    $pageWidth ??= \App\Services\PdfWatermark::LETTER_WIDTH_MM.'mm';
    $pageHeight ??= \App\Services\PdfWatermark::LETTER_HEIGHT_MM.'mm';
@endphp
<div class="watermark" style="position: fixed; top: -{{ $marginTop }}; left: -{{ $marginLeft }}; width: {{ $pageWidth }}; height: {{ $pageHeight }}; z-index: -1;"><img src="{{ \App\Services\PdfWatermark::dataUri((float) $pageWidth, (float) $pageHeight) }}" alt="" style="width: {{ $pageWidth }}; height: {{ $pageHeight }};"></div>
