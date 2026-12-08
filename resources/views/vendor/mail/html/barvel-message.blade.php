<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="color-scheme" content="light dark">
<meta name="supported-color-schemes" content="light dark">
<title>{{ $heading }}</title>
<style>
@media only screen and (max-width: 480px) {
    .barvel-edge { padding: 16px 8px !important; }
    .barvel-copy { padding: 26px 20px !important; }
}
@media (prefers-color-scheme: dark) {
    .barvel-canvas { background-color: #111111 !important; }
    .barvel-card, .barvel-copy { background-color: #222222 !important; color: #f5f5f5 !important; }
    .barvel-heading, .barvel-paragraph { color: #f5f5f5 !important; }
    .barvel-muted { color: #d4d4d4 !important; }
    .barvel-code { background-color: #30281a !important; border-color: #755f30 !important; color: #ffdf91 !important; }
    .barvel-link { color: #ffdf91 !important; }
}
</style>
</head>
<body class="barvel-canvas" style="margin: 0; padding: 0; background-color: #f5f4f1;">
<table role="presentation" class="barvel-canvas" bgcolor="#f5f4f1" width="100%" cellpadding="0" cellspacing="0" style="background-color: #f5f4f1;">
<tr><td class="barvel-edge" align="center" style="padding: 28px 12px;">
<!--[if mso]><table role="presentation" align="center" width="600" cellpadding="0" cellspacing="0"><tr><td><![endif]-->
<table role="presentation" class="barvel-card" align="center" width="100%" cellpadding="0" cellspacing="0" bgcolor="#ffffff" style="width: 100%; max-width: 600px; table-layout: fixed; background-color: #ffffff;">
<tr><td align="left" bgcolor="#171717" style="padding: 14px 26px; border-bottom: 3px solid #d4a83b; background-color: #171717;">
<img src="{{ $logoUrl }}" width="128" height="53" alt="{{ $brandName }}" style="display: block; width: 128px; height: 53px; border: 0; color: #ffffff; font-family: Arial, sans-serif; font-size: 18px; font-weight: bold;">
</td></tr>
<tr><td class="barvel-copy" align="left" style="padding: 36px 32px; color: #262626; font-family: Arial, Helvetica, sans-serif; font-size: 16px; line-height: 1.55; overflow-wrap: anywhere;">
<h1 class="barvel-heading" style="margin: 0 0 20px; color: #171717; font-family: Arial, Helvetica, sans-serif; font-size: 26px; line-height: 1.25;">{{ $heading }}</h1>
@if ($greeting && $greeting !== $heading)
<p class="barvel-paragraph" style="margin: 0 0 14px;">{{ $greeting }}</p>
@endif
@if ($barbershopName)
<p class="barvel-paragraph" style="margin: 0 0 14px; font-weight: bold;">{{ $barbershopName }}</p>
@endif
@foreach ($introLines as $line)
<p class="barvel-paragraph" style="margin: 0 0 14px;">{{ (string) $line }}</p>
@endforeach
@if ($otp)
<table role="presentation" cellpadding="0" cellspacing="0" style="margin: 20px 0 10px;"><tr>
<td class="barvel-code" align="center" dir="ltr" bgcolor="#faf4e6" style="padding: 16px 14px 16px 20px; border: 1px solid #ead8ad; border-radius: 6px; color: #171717; background-color: #faf4e6; font-family: Consolas, 'Courier New', monospace; font-size: 32px; font-weight: bold; letter-spacing: 6px; line-height: 1.2;">{{ $otp }}</td>
</tr></table>
@if ($expirationMinutes)
<p class="barvel-muted" style="margin: 0 0 14px; color: #525252; font-size: 14px;">Este código vence en {{ $expirationMinutes }} minutos.</p>
@endif
@endif
@if ($actionText && $actionUrl)
<table role="presentation" cellpadding="0" cellspacing="0" style="margin: 22px 0;"><tr>
<td align="center" bgcolor="#171717" style="border: 1px solid #d4a83b; border-radius: 6px; background-color: #171717; mso-padding-alt: 14px 22px;">
<a href="{{ $actionUrl }}" style="display: inline-block; padding: 14px 22px; color: #ffdf91; font-family: Arial, Helvetica, sans-serif; font-size: 16px; font-weight: bold; line-height: 1.25; text-decoration: none;">{{ $actionText }}</a>
</td></tr></table>
@endif
@foreach ($outroLines as $line)
<p class="barvel-paragraph" style="margin: 0 0 14px;">{{ (string) $line }}</p>
@endforeach
<p class="barvel-muted" style="margin: 20px 0 0; color: #525252;">{{ $salutation ?: __('Regards,') }}<br>{{ $brandName }}</p>
@if ($actionText && $actionUrl)
<p class="barvel-muted" style="margin: 20px 0 0; color: #525252; font-size: 13px;">Si el botón no funciona, copia y pega este enlace en tu navegador:<br>
<a class="barvel-link" href="{{ $actionUrl }}" style="color: #765014; word-break: break-all; overflow-wrap: anywhere;">{{ $actionUrl }}</a></p>
@endif
</td></tr>
</table>
<!--[if mso]></td></tr></table><![endif]-->
<p class="barvel-muted" style="margin: 14px 0 0; color: #5d564c; font-family: Arial, Helvetica, sans-serif; font-size: 13px; line-height: 1.5;">{{ $brandName }} · Correo transaccional</p>
</td></tr>
</table>
</body>
</html>
