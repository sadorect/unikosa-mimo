<div class="space-y-3 text-sm">
    <dl class="grid grid-cols-3 gap-x-4 gap-y-1">
        <dt class="text-gray-500">When</dt>
        <dd class="col-span-2">{{ $record->created_at->toDayDateTimeString() }}</dd>
        <dt class="text-gray-500">Area</dt>
        <dd class="col-span-2">{{ $record->log_name }}@if ($record->event) · {{ $record->event }}@endif</dd>
        <dt class="text-gray-500">By</dt>
        <dd class="col-span-2">{{ $record->causer?->name ?? 'System' }}</dd>
    </dl>

    @if ($lines)
        <div class="border-t border-gray-200 dark:border-white/10 pt-3">
            <dl class="grid grid-cols-3 gap-x-4 gap-y-1">
                @foreach ($lines as $label => $value)
                    <dt class="text-gray-500 break-words">{{ $label }}</dt>
                    <dd class="col-span-2 break-words">{{ $value }}</dd>
                @endforeach
            </dl>
        </div>
    @else
        <p class="text-gray-500">No further details were recorded.</p>
    @endif
</div>
