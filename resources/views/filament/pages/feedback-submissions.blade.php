<x-filament-panels::page wire:init="load">
    @include('filament.pages.feedback.nav', ['active' => 'submissions'])

    <p class="text-sm text-gray-500">Submissions are anonymous: only the day, the form and the answers are stored. Search looks through written answers.</p>

    @if (! $this->ready)
        @include('filament.pages.feedback.skeleton-table')
    @else
        <div wire:loading wire:target="event,audience">@include('filament.pages.feedback.skeleton-table')</div>
        <div wire:loading.remove wire:target="event,audience">{{ $this->table }}</div>
    @endif
</x-filament-panels::page>
