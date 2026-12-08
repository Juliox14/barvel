<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="color-scheme" content="light dark">
<meta name="supported-color-schemes" content="light dark">
<title>{{ $heading }}</title>
<style>
:root { color-scheme: light dark; }
@media only screen and (max-width: 480px) {
    .barvel-edge { padding: 20px 12px !important; }
    .barvel-copy { padding: 24px 18px !important; }
    .barvel-heading { font-size: 26px !important; }
    .barvel-code { font-size: 32px !important; }
}
@media (prefers-color-scheme: dark) {
    .barvel-canvas { background-color: #111111 !important; }
    .barvel-card, .barvel-copy { background-color: #222222 !important; color: #f5f5f5 !important; border-color: #525252 !important; }
    .barvel-heading, .barvel-paragraph, .barvel-paragraph strong, .barvel-notice strong, .barvel-fact-value { color: #f5f5f5 !important; }
    .barvel-muted, .barvel-fact-label { color: #d4d4d4 !important; }
    .barvel-wordmark-light { display: none !important; }
    .barvel-wordmark-dark { display: inline-block !important; color: #f5f5f5 !important; }
    .barvel-code-block, .barvel-code { background-color: #30281a !important; color: #f5f5f5 !important; }
    .barvel-notice { background-color: #292929 !important; }
    .barvel-link { color: #f5f5f5 !important; }
    .barvel-envelope { background-color: transparent !important; }
    .barvel-icon { filter: brightness(1.8) !important; }
}
</style>
</head>
<body class="barvel-canvas" style="margin:0;padding:0;background-color:#f8f7f4;color:#141413;-webkit-text-size-adjust:100%;">
<table role="presentation" class="barvel-canvas" bgcolor="#f8f7f4" width="100%" cellpadding="0" cellspacing="0" style="width:100%;background-color:#f8f7f4;">
<tr><td class="barvel-edge" align="center" style="padding:36px 16px 24px;">
<!--[if mso]><table role="presentation" align="center" width="600" cellpadding="0" cellspacing="0"><tr><td><![endif]-->
<table role="presentation" class="barvel-card" align="center" width="100%" cellpadding="0" cellspacing="0" bgcolor="#ffffff" style="width:100%;max-width:600px;table-layout:fixed;background-color:#ffffff;border:1px solid #e5e4df;border-radius:12px;">
<tr><td class="barvel-copy" align="left" style="padding:32px 36px 28px;color:#141413;font-family:Arial,Helvetica,sans-serif;font-size:16px;line-height:1.55;overflow-wrap:anywhere;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr><td align="center" style="padding:0 0 24px;">
<img class="barvel-wordmark-light" src="{{ $logoUrl }}" width="120" height="50" alt="{{ $brandName }}" style="display:block;width:120px;height:50px;border:0;color:#141413;font-family:Arial,sans-serif;font-size:18px;font-weight:bold;">
<!--[if !mso]><!--><img class="barvel-wordmark-dark" src="{{ $darkLogoUrl }}" width="120" height="50" alt="" style="display:none;width:120px;height:50px;border:0;mso-hide:all;"><!--<![endif]-->
</td></tr></table>
@if ($envelopeIcon ?? false)
<table role="presentation" align="center" cellpadding="0" cellspacing="0" style="margin:0 auto 12px;"><tr><td class="barvel-envelope" align="center" width="48" height="48" style="width:48px;height:48px;background-color:#faf4e6;border-radius:12px;"><img class="barvel-icon" src="{{ $envelopeIcon }}" width="24" height="24" alt="" style="display:block;width:24px;height:24px;border:0;margin:auto;"></td></tr></table>
@endif
<h1 class="barvel-heading" style="margin:0 0 12px;color:#141413;font-family:Arial,Helvetica,sans-serif;font-size:30px;line-height:1.2;letter-spacing:-.5px;text-align:center;">{{ $heading }}</h1>
@if ($barbershopName)
<p class="barvel-paragraph" style="margin:0 0 18px;color:#52525b;text-align:center;">{{ $introLines[0] ?? 'Continúa con tu solicitud en' }} <strong style="color:#141413;">{{ $barbershopName }}</strong>.</p>
@foreach (array_slice($introLines, 1) as $line)
<p class="barvel-paragraph" style="margin:0 0 14px;color:#52525b;text-align:center;">{{ (string) $line }}</p>
@endforeach
@else
@foreach ($introLines as $line)
<p class="barvel-paragraph" style="margin:0 0 14px;color:#52525b;">{{ (string) $line }}</p>
@endforeach
@endif
@if ($facts ?? false)
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:22px 0 0;border-top:1px solid #e5e4df;">
@foreach ($facts as $label => $value)
<tr><td class="barvel-fact-label" style="padding:12px 12px 12px 0;border-bottom:1px solid #e5e4df;color:#52525b;font-size:14px;vertical-align:top;">{{ $label }}</td><td class="barvel-fact-value" align="right" style="padding:12px 0;border-bottom:1px solid #e5e4df;color:#141413;font-size:14px;font-weight:bold;vertical-align:top;">{{ $value }}</td></tr>
@endforeach
</table>
@endif
@if ($otp)
<table role="presentation" class="barvel-code-block" width="100%" cellpadding="0" cellspacing="0" style="margin:20px 0 0;background-color:#faf4e6;border-radius:10px;"><tr>
<td class="barvel-code" align="center" dir="ltr" bgcolor="#faf4e6" style="padding:18px 12px;border-radius:10px;background-color:#faf4e6;color:#141413;font-family:Consolas,'Courier New',monospace;font-size:36px;font-weight:bold;letter-spacing:8px;line-height:1.2;">{{ $otp }}</td>
</tr></table>
@if ($expirationMinutes)
<p class="barvel-muted" style="margin:8px 0 0;color:#52525b;font-size:14px;text-align:center;">@if ($clockIcon ?? false)<img class="barvel-icon" src="{{ $clockIcon }}" width="16" height="16" alt="" style="display:inline-block;width:16px;height:16px;vertical-align:middle;border:0;"> @endif Vence en {{ $expirationMinutes }} minutos.</p>
@endif
@endif
@if ($actionText && $actionUrl)
<table role="presentation" cellpadding="0" cellspacing="0" style="margin:22px 0;"><tr><td align="center" bgcolor="#171717" style="border-radius:6px;background-color:#171717;mso-padding-alt:14px 22px;"><a href="{{ $actionUrl }}" style="display:inline-block;padding:14px 22px;color:#ffffff;font-family:Arial,Helvetica,sans-serif;font-size:15px;font-weight:bold;line-height:1.25;text-decoration:none;">{{ $actionText }}</a></td></tr></table>
@endif
@if ($note ?? false)
<table role="presentation" class="barvel-notice" width="100%" cellpadding="0" cellspacing="0" style="margin:22px 0 0;background-color:#f5f4f1;border-radius:8px;"><tr><td class="barvel-muted" style="padding:14px 16px;color:#52525b;font-size:14px;line-height:1.5;">{{ $note }}</td></tr></table>
@endif
@foreach ($outroLines as $line)
<p class="barvel-paragraph" style="margin:14px 0 0;color:#52525b;">{{ (string) $line }}</p>
@endforeach
@if ($otp)
<table role="presentation" class="barvel-notice" width="100%" cellpadding="0" cellspacing="0" style="margin:22px 0 0;background-color:#f5f4f1;border-radius:8px;"><tr>
<td width="22" valign="middle" style="width:22px;padding:14px 10px 14px 14px;"><img class="barvel-icon" src="{{ $shieldIcon }}" width="22" height="22" alt="" style="display:block;width:22px;height:22px;border:0;"></td>
<td class="barvel-muted" style="padding:12px 14px 12px 0;color:#52525b;font-size:14px;line-height:1.5;"><strong style="color:#141413;">{{ $securityNotice ?? '¿No solicitaste esta verificación?' }}</strong><br>Puedes ignorar este correo.</td>
</tr></table>
@endif
@if ($actionText && $actionUrl)
<p class="barvel-muted" style="margin:20px 0 0;color:#52525b;font-size:13px;">Si el enlace no funciona, copia y pega esta dirección en tu navegador:<br><a class="barvel-link" href="{{ $actionUrl }}" style="color:#141413;word-break:break-all;overflow-wrap:anywhere;">{{ $actionUrl }}</a></p>
@endif
<p class="barvel-muted" style="margin:24px 0 0;padding-top:16px;border-top:1px solid #e5e4df;color:#71717a;font-size:13px;text-align:center;">{{ $brandName }} · Gestión de barberías</p>
</td></tr>
</table>
<!--[if mso]></td></tr></table><![endif]-->
</td></tr></table>
</body>
</html>
