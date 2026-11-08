@props([
    'logoSrc' => \App\Notifications\Support\MailLogo::url(),
    'preheader' => null,
])
@php
    $appName = config('app.name');
    $platformUrl = rtrim((string) config('app.frontend_url'), '/');
@endphp
<!DOCTYPE html PUBLIC "-//W3C//DTD XHTML 1.0 Transitional//EN" "http://www.w3.org/TR/xhtml1/DTD/xhtml1-transitional.dtd">
<html xmlns="http://www.w3.org/1999/xhtml" lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
<title>{{ $appName }}</title>
<meta name="viewport" content="width=device-width, initial-scale=1.0" />
<meta http-equiv="Content-Type" content="text/html; charset=UTF-8" />
<meta name="color-scheme" content="light">
<meta name="supported-color-schemes" content="light">
<style>
@media only screen and (max-width: 640px) {
.card, .footer { width: 100% !important; }
.content-cell { padding: 28px 22px !important; }
.header-cell { padding: 24px 22px 20px !important; }
}
@media only screen and (max-width: 500px) {
.button { width: 100% !important; }
.details-label, .details-value { display: block !important; width: 100% !important; }
.details-label { padding-bottom: 0 !important; border-bottom: 0 !important; }
}
</style>
{!! $head ?? '' !!}
</head>
<body>
@if (filled($preheader))
<div class="preheader" style="display: none; max-height: 0; overflow: hidden; mso-hide: all;">
{{ $preheader }}
</div>
@endif

<table class="wrapper" width="100%" cellpadding="0" cellspacing="0" role="presentation">
<tr>
<td align="center" class="wrapper-cell">

<!-- Tarjeta -->
<table class="card" align="center" width="600" cellpadding="0" cellspacing="0" role="presentation">
<!-- Encabezado -->
<tr>
<td class="header-cell" align="center">
<a href="{{ $platformUrl }}" target="_blank" rel="noopener" style="display: inline-block;">
<img src="{{ $logoSrc }}" class="logo" width="200" height="54" alt="{{ $appName }}">
</a>
</td>
</tr>
<tr>
<td class="accent-bar" height="4" style="font-size: 0; line-height: 0;">&nbsp;</td>
</tr>

<!-- Cuerpo -->
<tr>
<td class="content-cell">
{!! Illuminate\Mail\Markdown::parse($slot) !!}

{!! $subcopy ?? '' !!}
</td>
</tr>
</table>

<!-- Pie -->
<table class="footer" align="center" width="600" cellpadding="0" cellspacing="0" role="presentation">
<tr>
<td class="footer-cell" align="center">
<p class="footer-brand">{{ $appName }}</p>
<p>Software de gestión integral de residuos</p>
<p><a href="{{ $platformUrl }}" target="_blank" rel="noopener">Ir a la plataforma</a></p>
<p class="footer-legal">Este es un mensaje automático de {{ $appName }}; por favor no lo responda.<br>
Si recibió este correo por error, puede ignorarlo.</p>
<p class="footer-legal">© {{ date('Y') }} {{ $appName }}. Todos los derechos reservados.</p>
</td>
</tr>
</table>

</td>
</tr>
</table>
</body>
</html>
