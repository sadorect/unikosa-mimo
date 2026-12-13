<x-filament-panels::page>
    <x-filament::section>
        <x-slot name="heading">Member funnel</x-slot>
        <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
            @foreach ($this->funnel() as $stat)
                <div class="rounded-lg border border-gray-200 p-4 dark:border-white/10">
                    <div class="text-sm text-gray-500 dark:text-gray-400">{{ $stat['label'] }}</div>
                    <div class="mt-1 text-2xl font-semibold">{{ $stat['value'] }}</div>
                    <div class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ $stat['note'] }}</div>
                </div>
            @endforeach
        </div>
    </x-filament::section>

    <form wire:submit="save" class="space-y-6">
        {{ $this->form }}

        <div class="flex flex-wrap justify-end gap-3">
            <x-filament::button color="gray" icon="heroicon-o-paper-airplane" wire:click="sendTest" type="button">
                Send the test to me
            </x-filament::button>
            <x-filament::button type="submit" icon="heroicon-o-check">
                Save switches
            </x-filament::button>
        </div>
    </form>

    <x-filament::section>
        <x-slot name="heading">Emails sent in the last 30 days</x-slot>
        @php($stats = $this->stepStats())
        @if (empty($stats))
            <p class="text-sm text-gray-500">None yet.</p>
        @else
            <table class="w-full text-sm">
                <thead><tr class="text-left text-gray-500"><th class="py-1">Email</th><th class="py-1 text-right">Sent</th><th class="py-1 text-right">Clicked</th></tr></thead>
                <tbody>
                    @foreach ($stats as $row)
                        <tr class="border-t border-gray-100 dark:border-white/5">
                            <td class="py-1">{{ $row['label'] }}</td>
                            <td class="py-1 text-right">{{ $row['sent'] }}</td>
                            <td class="py-1 text-right">{{ $row['clicked'] }} @if($row['sent'])({{ round($row['clicked'] / $row['sent'] * 100) }}%)@endif</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </x-filament::section>
</x-filament-panels::page>
