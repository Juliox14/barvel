<x-mail::barvel-message
    :brand-name="config('app.name', 'Barvel')"
    :logo-url="rtrim(config('app.url'), '/').'/images/logo.png'"
    :heading="($subject ?? null) ?: (($greeting ?? null) ?: (($level ?? null) === 'error' ? __('Whoops!') : __('Hello!')))"
    :greeting="$greeting ?? null"
    :intro-lines="$introLines ?? []"
    :outro-lines="$outroLines ?? []"
    :action-text="$actionText ?? null"
    :action-url="$actionUrl ?? null"
    :salutation="$salutation ?? null"
    :barbershop-name="$barbershopName ?? null"
    :otp="$otp ?? null"
    :expiration-minutes="$expirationMinutes ?? null"
/>
