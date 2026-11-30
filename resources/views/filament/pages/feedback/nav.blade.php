@php
    use App\Filament\Pages\FeedbackResults;
    use App\Filament\Pages\FeedbackSubmissions;
    $scope = $this->scopeParams();
    $editions = \App\Models\Event::query()->whereHas('feedbackSurveys')->orderByDesc('date')->get(['id', 'name', 'date']);
@endphp

<div class="flex flex-col gap-4">
    <x-filament::tabs label="Feedback views">
        <x-filament::tabs.item tag="a" :href="FeedbackResults::getUrl($scope)" :active="$active === 'overview'" icon="heroicon-m-chart-bar">Overview</x-filament::tabs.item>
        <x-filament::tabs.item tag="a" :href="FeedbackSubmissions::getUrl($scope)" :active="$active === 'submissions'" icon="heroicon-m-queue-list">Individual submissions</x-filament::tabs.item>
    </x-filament::tabs>

    <div class="flex flex-col gap-4 rounded-xl bg-white p-4 ring-1 ring-gray-950/5 dark:bg-white/5 dark:ring-white/10 sm:flex-row sm:items-start sm:justify-between">
        <div class="flex items-center gap-3">
            <label for="feedback-edition" class="text-sm font-medium text-gray-950 dark:text-white">Edition</label>
            <x-filament::input.wrapper class="sm:w-64">
                <x-filament::input.select id="feedback-edition" wire:model.live="event">
                    @foreach ($editions as $edition)
                        <option value="{{ $edition->id }}">{{ $edition->name }}</option>
                    @endforeach
                </x-filament::input.select>
            </x-filament::input.wrapper>
        </div>
        <div class="flex gap-2" role="group" aria-label="Audience">
            <x-filament::button wire:click="$set('audience', 'students')" :color="$audience === 'students' ? 'primary' : 'gray'" size="sm">Students @isset($counts)({{ $counts['students'] }})@endisset</x-filament::button>
            <x-filament::button wire:click="$set('audience', 'companies')" :color="$audience === 'companies' ? 'primary' : 'gray'" size="sm">Companies @isset($counts)({{ $counts['companies'] }})@endisset</x-filament::button>
        </div>
    </div>
</div>
