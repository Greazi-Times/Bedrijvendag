<div class="flex flex-col gap-4">
    <x-filament::tabs label="Security views">
        @if (\App\Filament\Pages\AccountSecurity::canAccess())
            <x-filament::tabs.item tag="a" :href="\App\Filament\Pages\AccountSecurity::getUrl()" :active="$active === 'accounts'" icon="heroicon-m-lock-closed">Accounts</x-filament::tabs.item>
        @endif
        @if (\App\Filament\Pages\IpBlocks::canAccess())
            <x-filament::tabs.item tag="a" :href="\App\Filament\Pages\IpBlocks::getUrl()" :active="$active === 'ips'" icon="heroicon-m-globe-alt">IP blocks</x-filament::tabs.item>
        @endif
    </x-filament::tabs>

    <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
        @foreach ($this->cards() as $card)
            <div class="rounded-xl bg-white p-4 ring-1 ring-gray-950/5 dark:bg-white/5 dark:ring-white/10">
                <p class="text-sm text-gray-500 dark:text-gray-400">{{ $card['label'] }}</p>
                <p class="mt-1 text-3xl font-semibold {{ $card['value'] > 0 && $card['color'] === 'danger' ? 'text-danger-600' : ($card['value'] > 0 && $card['color'] === 'warning' ? 'text-warning-600' : 'text-gray-950 dark:text-white') }}">{{ $card['value'] }}</p>
            </div>
        @endforeach
    </div>
</div>
