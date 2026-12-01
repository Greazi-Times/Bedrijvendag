@php($title = __('security.mail.reset.subject'))
<!doctype html>
<html lang="{{ app()->getLocale() }}">
<head><meta charset="utf-8"><title>{{ $title }}</title></head>
<body style="font-family: Arial, sans-serif; color: #111827; line-height: 1.6;">
    <p>{{ __('security.mail.reset.intro') }}</p>
    <p><a href="{{ $url }}" style="color: #ea580c; font-weight: bold;">{{ __('security.mail.reset.button') }}</a></p>
    <p>{{ __('security.mail.reset.expires', ['minutes' => $minutes]) }}</p>
    <p>{{ __('security.mail.reset.ignore') }}</p>
    <p>{{ __('security.mail.regards') }}<br>{{ __('security.mail.team') }}</p>
</body>
</html>
