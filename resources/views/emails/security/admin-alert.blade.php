@php
    $title = __('security.mail.admin.subject', ['severity' => __("security.severity.{$severity}"), 'account' => $details['name']]);
    $t = fn (string $key, array $replace = []) => __("security.mail.admin.{$key}", $replace);
@endphp
<!doctype html>
<html lang="{{ app()->getLocale() }}">
<head><meta charset="utf-8"><title>{{ $title }}</title></head>
<body style="font-family: Arial, sans-serif; color: #111827; line-height: 1.6;">
    <p><strong>{{ $t('intro', ['count' => $details['attempts']]) }}</strong></p>
    <ul>
        <li>{{ $t('severity', ['severity' => __("security.severity.{$severity}")]) }}</li>
        <li>{{ $t('account', ['name' => $details['name'], 'email' => $details['email']]) }}</li>
        <li>{{ $t('latest', ['at' => $details['at'], 'timezone' => $details['timezone']]) }}</li>
        @if ($details['ip'])<li>{{ $t('ip', ['ip' => $details['ip']]) }}</li>@endif
        <li>{{ $details['until'] ? $t('locked', ['minutes' => $details['minutes'], 'until' => $details['until'], 'timezone' => $details['timezone']]) : $t('not_locked') }}</li>
        @if ($details['targeted_accounts'] > 1)<li>{{ $t('targeted', ['count' => $details['targeted_accounts']]) }}</li>@endif
        @if ($details['attempts'] >= config('auth_security.ip.permanent_block_at_attempt'))
            <li><strong>{{ $details['ip_blocked'] ? $t('ip_blocked') : $t('ip_not_blocked') }}</strong></li>
        @endif
    </ul>

    @if ($details['activity'])
        <p><strong>{{ $t('activity') }}</strong></p>
        <ul>
            @foreach ($details['activity'] as $line)
                <li>{{ $line['at'] }} · {{ $line['event'] }}@if ($line['ip']) · {{ $line['ip'] }}@endif</li>
            @endforeach
        </ul>
    @endif

    <p><a href="{{ \App\Filament\Pages\AccountSecurity::getUrl() }}" style="color: #ea580c; font-weight: bold;">{{ $t('link') }}</a></p>
    <p style="color: #6b7280; font-size: 13px;">{{ $t('footer') }}</p>
</body>
</html>
