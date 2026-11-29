<x-filament-panels::page>
    <form wire:submit="save" class="grid gap-6">
        {{ $this->form }}

        <x-filament::button type="submit" size="xl" class="w-full">
            {{ $this->submitLabel }}
        </x-filament::button>
    </form>
</x-filament-panels::page>
