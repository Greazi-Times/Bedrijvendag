@php
    $data = $this->ready ? $this->getData() : null;
    $response = $this->submission;
    $card = 'rounded-xl bg-white ring-1 ring-gray-950/5 dark:bg-white/5 dark:ring-white/10';
@endphp

<x-filament-panels::page wire:init="load">
    @if (! $data)
        @include('filament.pages.feedback.skeleton-submission')
    @else
    <div class="flex flex-wrap items-center justify-between gap-3">
        <x-filament::link :href="$data['backUrl']" icon="heroicon-m-arrow-left" size="sm">All submissions</x-filament::link>
        <div class="flex gap-2">
            <x-filament::button tag="a" :href="$data['previous']" :disabled="! $data['previous']" color="gray" size="sm" icon="heroicon-m-chevron-left" title="Newer submission">Previous</x-filament::button>
            <x-filament::button tag="a" :href="$data['next']" :disabled="! $data['next']" color="gray" size="sm" icon="heroicon-m-chevron-right" icon-position="after" title="Older submission">Next</x-filament::button>
        </div>
    </div>

    <dl class="{{ $card }} grid grid-cols-2 gap-x-6 gap-y-3 p-4 text-sm sm:grid-cols-5">
        @foreach ([
            'Reference' => '#'.$response->id,
            'Submitted' => $response->submitted_on->format('j M Y'),
            'Form' => ($response->survey->audience === 'students' ? 'Student' : 'Company').' · '.$response->survey->event->name,
            'Form version' => 'v'.$response->formVersion->version,
            'Answered' => $data['answered'].' questions',
        ] as $label => $value)
            <div><dt class="text-xs text-gray-500">{{ $label }}</dt><dd class="font-medium text-gray-950 dark:text-white">{{ $value }}</dd></div>
        @endforeach
    </dl>

    @foreach ($data['sections'] as $section)
        <section class="{{ $card }}">
            @if ($section['title'])
                <h2 class="border-b border-gray-200 px-4 py-2 text-sm font-semibold text-gray-950 dark:border-white/10 dark:text-white">{{ $section['title'] }}</h2>
            @endif
            <div class="divide-y divide-gray-100 dark:divide-white/5">
                @foreach ($section['fields'] as $row)
                    @php
                        $f = $row['field'];
                        $answers = $row['answers'];
                        $options = collect($f['options'] ?? [])->pluck('label', 'value');
                        $isHighlighted = $this->highlight === $f['key'];
                    @endphp
                    @if ($f['type'] === 'heading')
                        <h3 class="px-4 pb-1 pt-3 text-xs font-semibold uppercase tracking-wide text-gray-500">{{ $f['label'] }}</h3>
                    @else
                        <div @class(['px-4 py-3 text-sm', 'bg-warning-50 ring-2 ring-inset ring-warning-500 dark:bg-warning-500/10' => $isHighlighted]) id="q-{{ $f['key'] }}" wire:key="q-{{ $f['key'] }}">
                            <p class="text-xs text-gray-500">{{ $f['label'] }}</p>
                            <div class="mt-1">
                                @if ($answers->isEmpty())
                                    <span class="italic text-gray-400">Not answered</span>
                                @elseif ($f['type'] === 'rating')
                                    @php $a = $answers->first(); $max = (int) ($f['max'] ?? 5); @endphp
                                    @if ($a->value_number === null)
                                        <x-filament::badge color="gray">Not applicable</x-filament::badge>
                                    @else
                                        <span class="inline-flex items-center gap-2" role="img" aria-label="{{ $a->value_number }} out of {{ $max }}">
                                            <span class="flex gap-0.5">@foreach (range(1, $max) as $i)<span @class(['h-2.5 w-4 rounded-sm', 'bg-primary-500' => $i <= $a->value_number, 'bg-gray-200 dark:bg-white/10' => $i > $a->value_number])></span>@endforeach</span>
                                            <span class="font-medium text-gray-950 dark:text-white">{{ $a->value_number }} / {{ $max }}</span>
                                        </span>
                                    @endif
                                @elseif ($f['type'] === 'multiselect')
                                    <div class="flex flex-wrap gap-1">@foreach ($answers as $a)<x-filament::badge>{{ $options[$a->value_text] ?? $a->value_text }}</x-filament::badge>@endforeach</div>
                                @elseif (in_array($f['type'], ['radio', 'select'], true))
                                    <x-filament::badge>{{ $options[$answers->first()->value_text] ?? $answers->first()->value_text }}</x-filament::badge>
                                @elseif ($answers->first()->redacted_at)
                                    <span class="italic text-gray-500">Redacted</span>
                                @else
                                    <p class="max-w-prose whitespace-pre-line break-words text-gray-950 dark:text-white">{{ $answers->first()->value_text }}</p>
                                @endif
                            </div>
                        </div>
                    @endif
                @endforeach
            </div>
        </section>
    @endforeach
    @endif
</x-filament-panels::page>
