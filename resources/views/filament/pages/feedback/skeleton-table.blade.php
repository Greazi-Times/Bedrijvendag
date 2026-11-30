<div class="overflow-hidden rounded-xl bg-white ring-1 ring-gray-950/5 dark:bg-white/5 dark:ring-white/10" role="status" aria-label="Loading submissions">
    <div class="flex gap-4 border-b border-gray-200 p-4 dark:border-white/10"><x-feedback.skeleton class="h-9 w-64" /><x-feedback.skeleton class="ms-auto h-9 w-9" /></div>
    @foreach (range(1, 8) as $i)
        <div class="flex items-center gap-6 border-b border-gray-100 px-4 py-4 last:border-0 dark:border-white/5">
            <x-feedback.skeleton class="h-4 w-14" /><x-feedback.skeleton class="h-4 w-24" /><x-feedback.skeleton class="h-5 w-16 !rounded-full" /><x-feedback.skeleton class="hidden h-4 w-32 sm:block" /><x-feedback.skeleton class="ms-auto h-4 w-16" />
        </div>
    @endforeach
</div>
