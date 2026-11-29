<?php

namespace App\Filament\Gerant\Pages;

use App\Exceptions\CashSessionException;
use App\Exceptions\ExpenseException;
use App\Filament\Support\QuantityFields;
use App\Models\Depot;
use App\Models\Expense;
use App\Models\PaymentAccount;
use App\Services\ExpenseService;
use App\Support\Quantity;
use BackedEnum;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;

/** Dépense ou imprévu saisi par le gérant (carburant, crédit de communication, panne…). */
class NouvelleDepense extends Page
{
    protected string $view = 'filament.gerant.form-page';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedReceiptPercent;

    protected static ?string $navigationLabel = 'Dépense';

    protected static ?string $title = 'Nouvelle dépense';

    protected static ?int $navigationSort = 3;

    public ?array $data = [];

    public string $submitLabel = 'Enregistrer la dépense';

    public static function canAccess(): bool
    {
        return auth()->user()?->can('depenses.create') ?? false;
    }

    public function mount(): void
    {
        $this->form->fill();
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->components([
            Section::make()->schema([
                Select::make('category')->label('Type de dépense')->required()->options(Expense::CATEGORIES)->live(),
                TextInput::make('amount')->label('Montant (F)')->required()->integer()->minValue(1)
                    ->extraInputAttributes(['inputmode' => 'numeric']),
                TextInput::make('description')->label('Description')->maxLength(255)
                    ->placeholder('Ex. : réparation pneu du tricycle')
                    ->required(fn (Get $get) => in_array($get('category'), Expense::NEEDS_DESCRIPTION, true)),
                TextInput::make('beneficiary')->label('Payé à')->maxLength(255)->placeholder('Ex. : garagiste, station'),
                Select::make('payment_account_id')->label('Payé par')->required()
                    ->options(fn () => PaymentAccount::where('is_active', true)->orderBy('id')->pluck('name', 'id'))
                    ->default(fn () => PaymentAccount::where('kind', 'cash')->where('is_active', true)->value('id')),
                QuantityFields::depot()->hidden(fn () => Depot::where('is_active', true)->count() < 2),
            ]),
        ]);
    }

    public function save(): void
    {
        $data = $this->form->getState();
        $data['depot_id'] ??= Depot::where('is_active', true)->orderBy('id')->value('id');

        try {
            $expense = app(ExpenseService::class)->create($data);
        } catch (ExpenseException|CashSessionException $e) {
            Notification::make()->danger()->title('Dépense refusée')->body($e->getMessage())->persistent()->send();

            return;
        }

        Notification::make()->success()->title("Dépense {$expense->number} enregistrée")->body(Quantity::money($expense->amount))->send();
        $this->form->fill();
    }
}
