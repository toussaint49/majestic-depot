<?php

namespace App\Filament\Resources\Expenses\Pages;

use App\Exceptions\CashSessionException;
use App\Exceptions\ExpenseException;
use App\Filament\Resources\Expenses\ExpenseResource;
use App\Models\Expense;
use App\Services\ExpenseService;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;

class ViewExpense extends ViewRecord
{
    protected static string $resource = ExpenseResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('cancel')->label('Annuler la dépense')->icon(Heroicon::OutlinedXCircle)->color('danger')
                ->visible(fn (Expense $record) => auth()->user()->can('cancel', $record))
                ->requiresConfirmation()
                ->modalDescription('L\'argent revient sur le compte. La dépense reste visible comme « Annulée ».')
                ->schema([TextInput::make('reason')->label('Motif')->required()->maxLength(255)])
                ->action(function (array $data, Expense $record) {
                    try {
                        app(ExpenseService::class)->cancel($record, $data['reason']);
                        Notification::make()->success()->title("Dépense {$record->number} annulée")->send();
                        $this->refreshFormData(['status', 'cancel_reason']);
                    } catch (ExpenseException|CashSessionException $e) {
                        Notification::make()->danger()->title('Annulation refusée')->body($e->getMessage())->persistent()->send();
                    }
                }),
        ];
    }
}
