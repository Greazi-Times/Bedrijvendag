@php
    use App\Models\AuditLog;

    $tz = config('audit.display_timezone');
    $logs = AuditLog::query()->where(fn ($q) => $q->where('ip_address', $block->ip)->orWhere('properties->blocked_ip', $block->ip))->latest('id')->limit(50)->get();
    $accounts = AuditLog::query()->where('ip_address', $block->ip)->where('event', 'auth.login.failed')->get()
        ->map(fn ($log) => $log->subject_label ?: ($log->properties->get('identifier') ?? 'unknown'))->unique()->take(50);
@endphp

<div class="space-y-6 text-sm">
    <p>{{ $block->reason }}@if ($block->unblocked_at) · lifted {{ $block->unblocked_at->timezone($tz)->format('d-m-Y H:i') }}@if ($block->unblock_reason): {{ $block->unblock_reason }}@endif @endif</p>

    <div>
        <h3 class="mb-2 font-semibold">Accounts targeted from this address</h3>
        <p class="text-gray-500">{{ $accounts->isEmpty() ? 'None recorded.' : $accounts->implode(', ') }}</p>
    </div>

    <div>
        <h3 class="mb-2 font-semibold">Events (latest 50)</h3>
        <table class="w-full text-left">
            <tbody>
                @forelse ($logs as $log)
                    <tr class="border-t border-gray-200 dark:border-white/10">
                        <td class="py-1 pr-3 whitespace-nowrap">{{ $log->created_at->timezone($tz)->format('d-m-Y H:i') }}</td>
                        <td class="pr-3">{{ $log->event }}</td>
                        <td class="pr-3">{{ $log->severity }}</td>
                        <td>{{ $log->description }}</td>
                    </tr>
                @empty
                    <tr><td class="py-2 text-gray-500">No events.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
