<?php

namespace App\Filament\Resources\Expenses;

use App\Filament\Resources\Expenses\Pages\CreateExpense;
use App\Filament\Resources\Expenses\Pages\ListExpenses;
use App\Filament\Resources\Expenses\Pages\ViewExpense;
use App\Filament\Support\QuantityFields;
use App\Models\Expense;
use App\Models\PaymentAccount;
use App\Support\Quantity;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\Summarizers\Sum;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use UnitEnum;

class ExpenseResource extends Resource
{
    protected static ?string $model = Expense::class;

    protected static bool $isScopedToTenant = false;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedReceiptPercent;

    protected static string|UnitEnum|null $navigationGroup = 'Trésorerie';

    protected static ?int $navigationSort = 1;

    protected static ?string $modelLabel = 'dépense';

    protected static ?string $pluralModelLabel = 'dépenses';

    protected static ?string $recordTitleAttribute = 'number';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make()->columns(3)->schema([
                Select::make('category')->label('Catégorie')->required()->options(Expense::CATEGORIES)->live(),
                TextInput::make('amount')->label('Montant (FCFA)')->required()->integer()->minValue(1),
                Select::make('payment_account_id')->label('Payé depuis')->required()
                    ->options(fn () => PaymentAccount::where('is_active', true)->orderBy('id')->pluck('name', 'id'))
                    ->default(fn () => PaymentAccount::where('kind', 'cash')->where('is_active', true)->value('id')),
                TextInput::make('description')->label('Description')->maxLength(255)->columnSpan(2)
                    ->placeholder('Ex. : réparation pneu du tricycle')
                    ->required(fn ($get) => in_array($get('category'), Expense::NEEDS_DESCRIPTION, true)),
                TextInput::make('beneficiary')->label('Bénéficiaire')->maxLength(255)->placeholder('Ex. : gérant, chargeur, garagiste'),
                QuantityFields::depot(),
                DateTimePicker::make('occurred_at')->label('Date')->default(now())->required(),
            ]),
        ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make()->columns(4)->schema([
                TextEntry::make('number')->label('N°'),
                TextEntry::make('category')->label('Catégorie')->formatStateUsing(fn ($state) => Expense::CATEGORIES[$state] ?? $state),
                TextEntry::make('amount')->label('Montant')->formatStateUsing(fn ($state) => Quantity::money($state)),
                TextEntry::make('status')->label('Statut')->badge()
                    ->formatStateUsing(fn ($state) => $state === Expense::CANCELLED ? 'Annulée' : 'Valide')
                    ->color(fn ($state) => $state === Expense::CANCELLED ? 'gray' : 'success'),
                TextEntry::make('account.name')->label('Payé depuis'),
                TextEntry::make('beneficiary')->label('Bénéficiaire')->placeholder('—'),
                TextEntry::make('depot.name')->label('Dépôt'),
                TextEntry::make('occurred_at')->label('Date')->dateTime('d/m/Y H:i'),
                TextEntry::make('description')->label('Description')->placeholder('—')->columnSpan(2),
                TextEntry::make('user.name')->label('Saisie par')->placeholder('—'),
                TextEntry::make('cancel_reason')->label('Motif d\'annulation')->visible(fn (Expense $record) => ! $record->isValid()),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('occurred_at', 'desc')
            ->columns([
                TextColumn::make('number')->label('N°')->searchable(),
                TextColumn::make('occurred_at')->label('Date')->dateTime('d/m/Y H:i')->sortable(),
                TextColumn::make('category')->label('Catégorie')->badge()->formatStateUsing(fn ($state) => Expense::CATEGORIES[$state] ?? $state),
                TextColumn::make('description')->label('Description')->limit(40)->searchable()->placeholder('—'),
                TextColumn::make('beneficiary')->label('Bénéficiaire')->toggleable()->placeholder('—'),
                TextColumn::make('account.name')->label('Payé depuis')->toggleable(),
                TextColumn::make('amount')->label('Montant')->alignEnd()
                    ->formatStateUsing(fn ($state, Expense $record) => Quantity::money($state).($record->isValid() ? '' : ' (annulée)'))
                    ->color(fn (Expense $record) => $record->isValid() ? null : 'gray')
                    ->summarize(Sum::make()->label('Total valide')
                        ->query(fn ($query) => $query->where('status', Expense::VALID))
                        ->formatStateUsing(fn ($state) => Quantity::money($state))),
            ])
            ->filters([
                SelectFilter::make('category')->label('Catégorie')->options(Expense::CATEGORIES),
                Filter::make('month')->label('Période')
                    ->schema([
                        DatePicker::make('from')->label('Du')->default(now()->startOfMonth()),
                        DatePicker::make('until')->label('Au'),
                    ])
                    ->query(fn (Builder $query, array $data) => $query
                        ->when($data['from'] ?? null, fn ($q, $d) => $q->where('occurred_at', '>=', $d))
                        ->when($data['until'] ?? null, fn ($q, $d) => $q->where('occurred_at', '<', Carbon::parse($d)->addDay()))),
                SelectFilter::make('status')->label('Statut')->options([Expense::VALID => 'Valides', Expense::CANCELLED => 'Annulées'])->default(Expense::VALID),
            ])
            ->recordActions([ViewAction::make()]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListExpenses::route('/'),
            'create' => CreateExpense::route('/create'),
            'view' => ViewExpense::route('/{record}'),
        ];
    }
}
