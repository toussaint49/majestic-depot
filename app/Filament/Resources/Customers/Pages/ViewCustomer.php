<?php

namespace App\Filament\Resources\Customers\Pages;

use App\Exceptions\SaleException;
use App\Filament\Resources\Customers\CustomerResource;
use App\Filament\Support\SettlementAction;
use App\Models\Customer;
use App\Models\Depot;
use App\Services\SaleService;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;

class ViewCustomer extends ViewRecord
{
    protected static string $resource = CustomerResource::class;

    protected function getHeaderActions(): array
    {
        return [
            SettlementAction::forCustomer(),
            Action::make('openingDebt')->label('Crédit de départ')->icon(Heroicon::OutlinedFlag)->color('gray')
                ->visible(fn () => auth()->user()->can('ventes.create'))
                ->modalDescription('Ce que le client devait déjà avant la mise en service de l\'application. Ce n\'est pas une vente du mois : le bénéfice n\'en tient pas compte.')
                ->schema([
                    TextInput::make('amount')->label('Montant dû (FCFA)')->required()->integer()->minValue(1),
                    DatePicker::make('date')->label('Date de la dette')->default(today())->maxDate(today())->required(),
                    TextInput::make('notes')->label('Note')->maxLength(255),
                ])
                ->action(function (array $data, Customer $record) {
                    try {
                        $sale = app(SaleService::class)->recordOpeningDebt($record, (int) $data['amount'], Depot::where('is_active', true)->orderBy('id')->firstOrFail(), $data['date'], $data['notes'] ?? null);
                        Notification::make()->success()->title("Crédit de départ {$sale->number} enregistré")->send();
                    } catch (SaleException $e) {
                        Notification::make()->danger()->title('Refusé')->body($e->getMessage())->send();
                    }
                }),
            Action::make('statement')->label('Relevé PDF')->icon(Heroicon::OutlinedDocumentText)->color('gray')
                ->url(fn (Customer $record) => route('customers.statement', ['tenant' => filament()->getTenant()->slug, 'customer' => $record]))
                ->openUrlInNewTab(),
            EditAction::make(),
        ];
    }
}
