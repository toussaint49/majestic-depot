<?php

namespace App\Filament\Resources\PaymentAccounts;

use App\Filament\Resources\PaymentAccounts\Pages\ManagePaymentAccounts;
use App\Models\PaymentAccount;
use App\Services\AccountLedger;
use App\Support\Quantity;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\Rules\Unique;
use UnitEnum;

class PaymentAccountResource extends Resource
{
    protected static ?string $model = PaymentAccount::class;

    protected static bool $isScopedToTenant = false;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedWallet;

    protected static string|UnitEnum|null $navigationGroup = 'Trésorerie';

    protected static ?int $navigationSort = 1;

    protected static ?string $modelLabel = 'compte de paiement';

    protected static ?string $pluralModelLabel = 'comptes de paiement';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')->label('Nom')->required()->maxLength(255)
                ->unique(ignoreRecord: true, modifyRuleUsing: fn (Unique $rule) => $rule->where('tenant_id', filament()->getTenant()?->getKey())),
            Select::make('kind')->label('Type')->required()->options(PaymentAccount::KINDS),
            TextInput::make('number')->label('Numéro (marchand, compte…)')->maxLength(255),
            Toggle::make('is_active')->label('Actif')->default(true),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->withSum('transactions as balance', 'amount'))
            ->columns([
                TextColumn::make('name')->label('Compte'),
                TextColumn::make('kind')->label('Type')->formatStateUsing(fn ($state) => PaymentAccount::KINDS[$state] ?? $state),
                TextColumn::make('number')->label('Numéro')->placeholder('—'),
                TextColumn::make('balance')->label('Solde')->formatStateUsing(fn ($state) => Quantity::money((int) $state))->placeholder(Quantity::money(0)),
                IconColumn::make('is_active')->label('Actif')->boolean(),
            ])
            ->recordActions([
                Action::make('opening')->label('Solde de départ')->icon(Heroicon::OutlinedFlag)
                    ->visible(fn (PaymentAccount $record) => auth()->user()->can('parametres.update')
                        && ! $record->transactions()->where('type', 'opening')->exists())
                    ->modalDescription('Argent détenu sur ce compte au moment de la mise en service (une seule fois). Ce n\'est ni une vente ni un apport mensuel.')
                    ->schema([TextInput::make('amount')->label('Montant (FCFA)')->required()->integer()->minValue(0)])
                    ->action(function (array $data, PaymentAccount $record) {
                        app(AccountLedger::class)->setOpening($record, (int) $data['amount']);
                        Notification::make()->success()->title('Solde de départ enregistré')->send();
                    }),
                EditAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ManagePaymentAccounts::route('/')];
    }
}
