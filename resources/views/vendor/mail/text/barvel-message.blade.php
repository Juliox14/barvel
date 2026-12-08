{{ $brandName }}

{{ $heading }}

@if ($barbershopName)
{{ $introLines[0] }} {{ $barbershopName }}.

@endif
@foreach ($barbershopName ? array_slice($introLines, 1) : $introLines as $line)
{{ $line }}

@endforeach
@if (! empty($facts))
@foreach ($facts as $label => $value)
{{ $label }}: {{ $value }}
@endforeach

@endif
@if (! empty($otp))
{{ $otp }}
@if (! empty($expirationMinutes))
Vence en {{ $expirationMinutes }} minutos.
@endif

@endif
@if ($actionText && $actionUrl)
{{ $actionText }}: {{ $actionUrl }}

@endif
@if (! empty($note))
{{ $note }}

@endif
@foreach ($outroLines as $line)
{{ $line }}

@endforeach
@if (! empty($otp))
{{ $securityNotice ?? '¿No solicitaste esta verificación?' }}
Puedes ignorar este correo.

@endif
@if ($actionText && $actionUrl)
Si el enlace no funciona, copia y pega esta dirección en tu navegador:
{{ $actionUrl }}

@endif
{{ $brandName }} · Gestión de barberías
