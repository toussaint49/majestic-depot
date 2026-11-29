<?php

namespace App\Filament\Resources\Inventories;

use App\Filament\Resources\Inventories\Pages\CreateInventory;
use App\Filament\Resources\Inventories\Pages\EditInventory;
use App\Filament\Resources\Inventories\Pages\ListInventories;
use App\Filament\Resources\Inventories\Pages\ViewInventory;
use App\Filament\Support\QuantityFields;
use App\Models\Inventory;
use App\Models\InventoryLine;
use App\Services\InventoryService;
use App\Support\Quantity;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use UnitEnum;

class InventoryResource extends Resource
{
    protected static ?string $model = Inventory::class;

    protected static bool $isScopedToTenant = false;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentCheck;

    protected static string|UnitEnum|null $navigationGroup = 'Stock';

    protected static ?int $navigationSort = 3;

    protected static ?string $modelLabel = 'inventaire';

    protected static ?string $pluralModelLabel = 'inventaires';

    protected static ?string $recordTitleAttribute = 'number';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make()->columns(2)->schema([
                QuantityFields::depot()->disabledOn('edit'),
                DateTimePicker::make('counted_at')->label('Date du comptage')->default(now())->required(),
                Textarea::make('notes')->label('Notes')->columnSpanFull(),
            ]),
            Section::make('1. Casiers vides (emballages)')
                ->description('Comptez les casiers vides par format. Les casiers pleins sont comptés avec les boissons, plus bas. Notez les bouteilles manquantes ou cassées dans les casiers vides.')
                ->visibleOn('edit')
                ->schema([
                    Repeater::make('empties')->hiddenLabel()
                        ->addable(false)->deletable(false)->reorderable(false)
                        ->table([
                            TableColumn::make('Format')->width('50%'),
                            TableColumn::make('Casiers vides'),
                            TableColumn::make('Bouteilles manquantes / cassées'),
                        ])
                        ->schema([
                            TextInput::make('label')->hiddenLabel()->disabled(),
                            TextInput::make('empty_crates')->hiddenLabel()->integer()->minValue(0),
                            TextInput::make('missing_bottles')->hiddenLabel()->integer()->minValue(0),
                            Hidden::make('crate_type_id'),
                            Hidden::make('bottle_type_id'),
                            Hidden::make('bottles_per_crate'),
                        ]),
                ]),
            Section::make('2. Boissons (casiers et packs pleins)')
                ->description('Laissez vide un produit non compté. Mettez 0 pour un produit absent. Le prix d\'achat d\'un casier n\'est utile que pour un produit encore sans stock (inventaire de départ) : il sert à calculer les bénéfices.')
                ->visibleOn('edit')
                ->schema([
                    Repeater::make('counts')->hiddenLabel()
                        ->addable(false)->deletable(false)->reorderable(false)
                        ->table([
                            TableColumn::make('Produit')->width('40%'),
                            TableColumn::make('Casiers / packs pleins'),
                            TableColumn::make('Bouteilles en plus'),
                            TableColumn::make('Prix d\'achat d\'un casier (F)'),
                        ])
                        ->schema([
                            TextInput::make('label')->hiddenLabel()->disabled(),
                            TextInput::make('crates')->hiddenLabel()->integer()->minValue(0),
                            TextInput::make('bottles')->hiddenLabel()->integer()->minValue(0),
                            TextInput::make('crate_cost')->hiddenLabel()->integer()->minValue(0),
                            Hidden::make('product_id'),
                            Hidden::make('factor'),
                        ]),
                ]),
        ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make()->columns(4)->schema([
                TextEntry::make('number')->label('N°'),
                TextEntry::make('depot.name')->label('Dépôt'),
                TextEntry::make('status')->label('Statut')->badge()->formatStateUsing(fn ($state) => Inventory::STATUSES[$state] ?? $state),
                TextEntry::make('counted_at')->label('Comptage')->dateTime('d/m/Y H:i'),
                TextEntry::make('validator.name')->label('Validé par')->placeholder('—'),
                TextEntry::make('validated_at')->label('Validé le')->dateTime('d/m/Y H:i')->placeholder('—'),
                TextEntry::make('notes')->label('Notes')->placeholder('—')->columnSpanFull(),
            ]),
            Section::make('Emballages vides')->visible(fn (Inventory $record) => ! empty($record->packaging_summary))->schema([
                RepeatableEntry::make('packaging_summary')->hiddenLabel()->columns(5)->schema([
                    TextEntry::make('name')->label('Emballage'),
                    TextEntry::make('expected')->label('Théorique'),
                    TextEntry::make('counted')->label('Compté'),
                    TextEntry::make('difference')->label('Écart')
                        ->formatStateUsing(fn ($state) => ($state > 0 ? '+' : '').$state)
                        ->color(fn ($state) => $state < 0 ? 'danger' : ($state > 0 ? 'success' : null)),
                    TextEntry::make('value')->label('Valeur de l\'écart')
                        ->formatStateUsing(fn ($state) => $state === null ? null : Quantity::money($state))->placeholder('—'),
                ]),
            ]),
            RepeatableEntry::make('lines')->label('Boissons')->columns(5)->schema([
                TextEntry::make('product.name')->label('Produit'),
                TextEntry::make('expected_quantity')->label('Théorique')->placeholder('—')
                    ->formatStateUsing(fn ($state, InventoryLine $r) => Quantity::format($r->product, (int) $state)),
                TextEntry::make('counted_quantity')->label('Compté')
                    ->formatStateUsing(fn ($state, InventoryLine $r) => Quantity::format($r->product, (int) $state)),
                TextEntry::make('difference')->label('Écart')->placeholder('—')
                    ->formatStateUsing(fn ($state, InventoryLine $r) => ($state > 0 ? '+' : '').Quantity::format($r->product, (int) $state))
                    ->color(fn ($state) => $state < 0 ? 'danger' : ($state > 0 ? 'success' : null)),
                TextEntry::make('value')->label('Valeur de l\'écart')
                    ->state(fn (InventoryLine $r) => $r->difference === null ? null : Quantity::money($r->difference * (float) $r->unit_cost))->placeholder('—'),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('number')->label('N°')->searchable(),
                TextColumn::make('depot.name')->label('Dépôt'),
                TextColumn::make('counted_at')->label('Comptage')->dateTime('d/m/Y H:i')->sortable(),
                TextColumn::make('lines_count')->label('Produits')->counts('lines'),
                TextColumn::make('status')->label('Statut')->badge()
                    ->formatStateUsing(fn ($state) => Inventory::STATUSES[$state] ?? $state)
                    ->color(fn ($state) => match ($state) {
                        Inventory::VALIDATED => 'success', Inventory::CANCELLED => 'gray', default => 'warning'
                    }),
            ])
            ->recordActions([ViewAction::make(), EditAction::make()]);
    }

    public static function validateAction(): Action
    {
        return Action::make('validate')->label('Valider l\'inventaire')->icon(Heroicon::OutlinedCheckBadge)->color('success')
            ->visible(fn (Inventory $record) => auth()->user()->can('validate', $record))
            ->requiresConfirmation()
            ->modalDescription('Les écarts seront passés en ajustement de stock. Un inventaire validé ne peut plus être modifié.')
            ->action(function (Inventory $record) {
                if ($record->lines()->doesntExist() && $record->packagingLines()->doesntExist()) {
                    Notification::make()->warning()->title('Aucune ligne à valider')->send();

                    return;
                }
                app(InventoryService::class)->validate($record);
                Notification::make()->success()->title('Inventaire validé')->send();
            });
    }

    public static function getPages(): array
    {
        return [
            'index' => ListInventories::route('/'),
            'create' => CreateInventory::route('/create'),
            'view' => ViewInventory::route('/{record}'),
            'edit' => EditInventory::route('/{record}/edit'),
        ];
    }
}
