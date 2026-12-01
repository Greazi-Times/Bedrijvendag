<x-filament-panels::page>
    @include('filament.pages.security.nav', ['active' => 'accounts'])

    <p class="text-sm text-gray-500">Failed attempts are kept for {{ config('auth_security.history_ttl_hours') }} hours after the latest failure. Blocking an administrator-chosen account is separate from automatic lockouts and survives password resets.</p>

    {{ $this->table }}
</x-filament-panels::page>
