<x-filament-panels::page>
    @include('filament.pages.security.nav', ['active' => 'ips'])

    <p class="text-sm text-gray-500">Blocked addresses cannot sign in or request password resets. The public website, company pages and feedback forms are not affected. Private and internal addresses are never blocked.</p>

    {{ $this->table }}
</x-filament-panels::page>
