<x-filament-panels::page>
    <form wire:submit="send" class="space-y-6">
        {{ $this->form }}

        <div class="flex justify-end">
            <x-filament::button type="submit" icon="heroicon-o-paper-airplane"
                wire:confirm="Send this email to your whole set?">
                Send to my set
            </x-filament::button>
        </div>
    </form>
</x-filament-panels::page>
