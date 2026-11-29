<?php

namespace App\Filament\Gerant\Pages;

use App\Exceptions\CashSessionException;
use App\Exceptions\SaleException;
use App\Models\Customer;
use App\Models\Depot;
use App\Models\PaymentAccount;
use App\Services\PaymentService;
use App\Support\Quantity;
use BackedEnum;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;

/**
 * Remboursement d'un crédit : ce n'est pas une vente (déjà comptée le jour de la sortie de la
 * boisson) mais un encaissement qui réduit la dette du client, en commençant par la plus ancienne.
 */
class EncaisserCredit extends Page
{
    protected string $view = 'filament.gerant.form-page';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBanknotes;

    protected static ?string $navigationLabel = 'Crédit remboursé';

    protected static ?string $title = 'Encaisser un crédit';

    protected static ?int $navigationSort = 4;

    public ?array $data = [];

    public string $submitLabel = 'Enregistrer le remboursement';

    public static function canAccess(): bool
    {
        return auth()->user()?->can('paiements.create') ?? false;
    }

    public function mount(): void
    {
        $this->form->fill();
    }

    /** @return array<int, string> clients qui doivent de l'argent */
    private function debtors(): array
    {
        return Customer::query()->withBalances()->where('is_active', true)->get()
            ->filter(fn ($c) => $c->balance_due > 0)->sortBy('name')
            ->mapWithKeys(fn ($c) => [$c->id => "{$c->name} — doit ".Quantity::money($c->balance_due)])->all();
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->components([
            Section::make()->schema([
                Select::make('customer_id')->label('Client')->required()->searchable()->live()
                    ->options(fn () => $this->debtors())
                    ->noSearchResultsMessage('Aucun client avec un crédit.'),
                TextEntry::make('due')->label('Il doit')->weight('bold')->color('warning')
                    ->visible(fn (Get $get) => filled($get('customer_id')))
                    ->state(fn (Get $get) => Quantity::money(Customer::find($get('customer_id'))?->balance() ?? 0)),
                TextInput::make('amount')->label('Montant reçu (F)')->required()->integer()->minValue(1)
                    ->extraInputAttributes(['inputmode' => 'numeric']),
                Select::make('payment_account_id')->label('Payé par')->required()
                    ->options(fn () => PaymentAccount::where('is_active', true)->orderBy('id')->pluck('name', 'id'))
                    ->default(fn () => PaymentAccount::where('kind', 'cash')->where('is_active', true)->value('id')),
                TextInput::make('reference')->label('Référence MoMo / OM'),
            ]),
        ]);
    }

    public function save(): void
    {
        $data = $this->form->getState();

        try {
            $payment = app(PaymentService::class)->recordCustomerPayment(
                Customer::findOrFail($data['customer_id']),
                PaymentAccount::findOrFail($data['payment_account_id']),
                (int) $data['amount'],
                reference: $data['reference'] ?? null,
                depot: Depot::where('is_active', true)->orderBy('id')->first(),
            );
        } catch (SaleException|CashSessionException $e) {
            Notification::make()->danger()->title('Remboursement refusé')->body($e->getMessage())->persistent()->send();

            return;
        }

        $left = Customer::find($data['customer_id'])->balance();
        Notification::make()->success()->title("Remboursement {$payment->number} enregistré")
            ->body('Reste dû : '.Quantity::money($left))->send();
        $this->form->fill();
    }
}
