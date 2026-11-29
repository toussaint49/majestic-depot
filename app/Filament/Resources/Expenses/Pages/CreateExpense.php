<?php

namespace App\Filament\Resources\Expenses\Pages;

use App\Exceptions\CashSessionException;
use App\Exceptions\ExpenseException;
use App\Filament\Resources\Expenses\ExpenseResource;
use App\Services\ExpenseService;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateExpense extends CreateRecord
{
    protected static string $resource = ExpenseResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        try {
            return app(ExpenseService::class)->create($data);
        } catch (ExpenseException|CashSessionException $e) {
            Notification::make()->danger()->title('Dépense refusée')->body($e->getMessage())->persistent()->send();
            $this->halt();
        }
    }

    protected function getCreatedNotificationTitle(): ?string
    {
        return "Dépense {$this->getRecord()->number} enregistrée";
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
