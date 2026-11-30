<div class="flex flex-col gap-4" role="status" aria-label="Loading submission">
    <x-feedback.skeleton class="h-16 w-full" />
    @foreach (range(1, 2) as $s)
        <div class="space-y-4 rounded-xl bg-white p-4 ring-1 ring-gray-950/5 dark:bg-white/5 dark:ring-white/10">
            <x-feedback.skeleton class="h-4 w-40" />
            @foreach (range(1, 4) as $q)
                <div class="space-y-2"><x-feedback.skeleton class="h-3 w-1/3" /><x-feedback.skeleton class="h-5 w-2/3" /></div>
            @endforeach
        </div>
    @endforeach
</div>
