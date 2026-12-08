{{ $brandName }}

{{ $heading }}
@if ($greeting && $greeting !== $heading)

{{ $greeting }}
@endif

@if (! empty($barbershopName))
{{ $barbershopName }}
@endif

@foreach ($introLines as $line)
{{ $line }}

@endforeach
@if (! empty($otp))
Código de verificación: {{ $otp }}
@if (! empty($expirationMinutes))
Vigencia: {{ $expirationMinutes }} minutos.
@endif

@endif
@if ($actionText && $actionUrl)
{{ $actionText }}: {{ $actionUrl }}

@endif
@foreach ($outroLines as $line)
{{ $line }}

@endforeach
{{ $salutation ?: __('Regards,') }}
{{ $brandName }}

{{ $brandName }} · Correo transaccional
