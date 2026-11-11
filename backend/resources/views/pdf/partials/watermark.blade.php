{{--
    Marca de agua en mosaico (App\Services\PdfWatermark), reutilizable por los
    PDF de EcoLink. Un bloque fijo: dompdf lo repite detrás de cada página.
    Los márgenes del @page de la plantilla se compensan para cubrir la hoja
    carta completa, de borde a borde.

    Parámetros: $marginTop y $marginLeft, iguales a los del @page (ej. '28mm').
--}}
<div class="watermark" style="position: fixed; top: -{{ $marginTop }}; left: -{{ $marginLeft }}; width: 215.9mm; height: 279.4mm; z-index: -1;"><img src="{{ \App\Services\PdfWatermark::dataUri() }}" alt="" style="width: 215.9mm; height: 279.4mm;"></div>
