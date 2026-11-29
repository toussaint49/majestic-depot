<?php

namespace App\Filament\Resources\Inventories\Pages;

use App\Filament\Resources\Inventories\InventoryResource;
use App\Filament\Support\QuantityFields;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;

class ListInventories extends ListRecords
{
    protected static string $resource = InventoryResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('sheet')->label('Fiche d\'inventaire à imprimer')->icon(Heroicon::OutlinedPrinter)->color('gray')
                ->schema([QuantityFields::depot()])
                ->action(fn (array $data) => $this->redirect(route('inventories.sheet', [
                    'tenant' => filament()->getTenant()->slug, 'depot_id' => $data['depot_id'],
                ]))),
            CreateAction::make()->label('Nouvel inventaire'),
        ];
    }
}
