<?php

namespace App\Filament\Resources\Sales\Pages;

use App\Filament\Resources\Sales\SaleResource;
use App\Filament\Support\QuantityFields;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\DatePicker;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;

class ListSales extends ListRecords
{
    protected static string $resource = SaleResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('dailySheet')->label('Fiche de ventes à imprimer')->icon(Heroicon::OutlinedPrinter)->color('gray')
                ->schema([
                    DatePicker::make('date')->label('Date de la fiche')->default(today())->required(),
                    QuantityFields::depot(),
                ])
                ->action(fn (array $data) => $this->redirect(route('sales.daily-sheet', [
                    'tenant' => filament()->getTenant()->slug, 'date' => $data['date'], 'depot_id' => $data['depot_id'],
                ]))),
            CreateAction::make()->label('Nouvelle vente'),
        ];
    }
}
