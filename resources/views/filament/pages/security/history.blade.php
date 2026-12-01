@php
    use App\Models\AuditLog;
    use App\Models\ManualAccountBlock;

    $tz = config('audit.display_timezone');
    $logs = AuditLog::query()->where('subject_type', $user->getMorphClass())->where('subject_id', $user->id)
        ->whereIn('log_name', ['auth', 'security'])->latest('id')->limit(50)->get();
    $blocks = ManualAccountBlock::query()->with(['blockedBy', 'unblockedBy'])->where('user_id', $user->id)->latest('id')->limit(10)->get();
@endphp

<div class="space-y-6 text-sm">
    <div>
        <h3 class="mb-2 font-semibold">Manual blocks</h3>
        @forelse ($blocks as $block)
            <p class="py-1">
                {{ $block->created_at->timezone($tz)->format('d-m-Y H:i') }}: blocked by {{ $block->blockedBy?->name ?? 'unknown' }}
                ({{ $block->expires_at ? 'until '.$block->expires_at->timezone($tz)->format('d-m-Y H:i') : 'until unblocked' }}), reason: {{ $block->reason }}.
                @if ($block->unblocked_at)
                    Unblocked {{ $block->unblocked_at->timezone($tz)->format('d-m-Y H:i') }} by {{ $block->unblockedBy?->name ?? 'unknown' }}@if ($block->unblock_reason): {{ $block->unblock_reason }}@endif.
                @endif
            </p>
        @empty
            <p class="text-gray-500">None.</p>
        @endforelse
    </div>

    <div>
        <h3 class="mb-2 font-semibold">Sign-in security events (latest 50)</h3>
        <table class="w-full text-left">
            <thead><tr class="text-gray-500"><th class="py-1 pr-3">Time</th><th class="pr-3">Event</th><th class="pr-3">Severity</th><th class="pr-3">IP address</th><th>Description</th></tr></thead>
            <tbody>
                @forelse ($logs as $log)
                    <tr class="border-t border-gray-200 dark:border-white/10">
                        <td class="py-1 pr-3 whitespace-nowrap">{{ $log->created_at->timezone($tz)->format('d-m-Y H:i') }}</td>
                        <td class="pr-3">{{ $log->event }}</td>
                        <td class="pr-3">{{ $log->severity }}</td>
                        <td class="pr-3">{{ $log->ip_address }}</td>
                        <td>{{ $log->description }}</td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="py-2 text-gray-500">No events.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
