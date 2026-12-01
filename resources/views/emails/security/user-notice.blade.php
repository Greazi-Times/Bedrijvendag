@php
    $title = __("security.mail.user.{$kind}.subject");
    $contact = config('mail.contact_to.address');
    $t = fn (string $key, array $replace = []) => __("security.mail.user.{$kind}.{$key}", $replace);
@endphp
<!doctype html>
<html lang="{{ app()->getLocale() }}">
<head><meta charset="utf-8"><title>{{ $title }}</title></head>
<body style="font-family: Arial, sans-serif; color: #111827; line-height: 1.6;">
    <p>{{ __('security.mail.greeting', ['name' => $name]) }}</p>

    @if ($kind === 'failed')
        <p>{{ $t('intro') }}</p>
        <ul>
            <li>{{ $t('attempts', ['count' => $details['attempts']]) }}</li>
            <li>{{ $t('latest', ['at' => $details['at'], 'timezone' => $details['timezone']]) }}</li>
            @if ($details['ip'])<li>{{ $t('ip', ['ip' => $details['ip']]) }}</li>@endif
        </ul>
        <p>{{ $details['locked'] ? $t('locked', ['until' => $details['until'], 'timezone' => $details['timezone']]) : $t('not_locked') }}</p>
        @if (! empty($details['ip_blocked']))<p><strong>{{ $t('ip_blocked') }}</strong></p>@endif
        <p>{{ $t('reset', ['link' => route('filament.dashboard.auth.password-reset.request')]) }}</p>
        <p>{{ $t('secure', ['contact' => $contact]) }}</p>
        <p style="color: #6b7280; font-size: 13px;">{{ $t('no_password') }}</p>
    @elseif ($kind === 'blocked')
        <p>{{ $t('intro') }}{{ $details['until'] ? $t('until', ['until' => $details['until'], 'timezone' => $details['timezone']]) : $t('indefinite') }}</p>
        <p>{{ $t('contact', ['contact' => $contact]) }}</p>
    @else
        <p>{{ $t('intro') }}</p>
        <p>{{ $t('contact', ['contact' => $contact]) }}</p>
    @endif

    <p>{{ __('security.mail.regards') }}<br>{{ __('security.mail.team') }}</p>
</body>
</html>
