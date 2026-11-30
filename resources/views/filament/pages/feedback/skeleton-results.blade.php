@php $card = 'rounded-xl bg-white p-4 ring-1 ring-gray-950/5 dark:bg-white/5 dark:ring-white/10'; @endphp
<div class="flex flex-col gap-y-8" role="status" aria-label="Loading feedback">
    <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
        @foreach (range(1, 4) as $i)
            <div class="{{ $card }} space-y-3"><x-feedback.skeleton class="h-3 w-24" /><x-feedback.skeleton class="h-8 w-16" /><x-feedback.skeleton class="h-3 w-32" /></div>
        @endforeach
    </div>
    <div class="grid gap-4 lg:grid-cols-3">
        @foreach (range(1, 3) as $i)
            <div class="{{ $card }} space-y-3"><x-feedback.skeleton class="h-4 w-32" /><x-feedback.skeleton class="h-24 w-full" /></div>
        @endforeach
    </div>
    <div class="space-y-3">
        <x-feedback.skeleton class="h-5 w-28" />
        @foreach (range(1, 5) as $i)
            <div class="{{ $card }} flex items-center justify-between gap-4"><x-feedback.skeleton class="h-4 w-1/2" /><x-feedback.skeleton class="h-4 w-24" /></div>
        @endforeach
    </div>
</div>
