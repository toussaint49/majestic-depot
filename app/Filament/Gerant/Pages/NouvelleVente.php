<?php

namespace App\Filament\Gerant\Pages;

use App\Exceptions\CashSessionException;
use App\Exceptions\InsufficientStockException;
use App\Exceptions\MissingPackagingException;
use App\Exceptions\SaleException;
use App\Filament\Resources\Customers\CustomerResource;
use App\Filament\Resources\Sales\SaleResource;
use App\Filament\Support\QuantityFields;
use App\Models\Customer;
use App\Models\Depot;
use App\Models\PaymentAccount;
use App\Models\ProductUnit;
use App\Services\SaleService;
use App\Support\Quantity;
use BackedEnum;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Repeater;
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
 * Saisie d'une vente sur le téléphone du gérant, au moment où elle a lieu.
 * Même règles que partout ailleurs (SaleService) : vides obligatoires, crédit nominatif.
 */
class NouvelleVente extends Page
{
    protected string $view = 'filament.gerant.form-page';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShoppingCart;

    protected static ?string $navigationLabel = 'Vente';

    protected static ?string $title = 'Nouvelle vente';

    protected static ?int $navigationSort = 2;

    public ?array $data = [];

    public string $submitLabel = 'Enregistrer la vente';

    public static function canAccess(): bool
    {
        return auth()->user()?->can('ventes.create') ?? false;
    }

    public function mount(): void
    {
        $this->form->fill();
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->components([
            Section::make()->schema([
                Select::make('customer_id')->label('Client')->searchable()
                    ->getSearchResultsUsing(fn (string $search) => Customer::where('is_active', true)
                        ->where(fn ($q) => $q->where('name', 'like', "%$search%")->orWhere('phone', 'like', "%$search%"))
                        ->limit(30)->pluck('name', 'id'))
                    ->getOptionLabelUsing(fn ($value) => Customer::find($value)?->name)
                    ->createOptionForm(CustomerResource::formFields())
                    ->createOptionUsing(fn (array $data) => Customer::create($data)->getKey())
                    ->helperText('Tapez le nom. Obligatoire si le client ne paie pas tout.'),
                QuantityFields::depot()->hidden(fn () => Depot::where('is_active', true)->count() < 2),
            ]),

            Section::make('Produits')->schema([
                Repeater::make('lines')->hiddenLabel()->minItems(1)->defaultItems(1)->live()->reorderable(false)
                    ->addActionLabel('Ajouter un produit')->columns(2)
                    ->schema([
                        Select::make('product_unit_id')->label('Produit')->required()->searchable()->columnSpanFull()
                            ->options(fn () => SaleResource::unitOptions())->live(),
                        TextInput::make('quantity')->label('Quantité')->required()->integer()->minValue(1)->default(1)
                            ->live(debounce: 400)->extraInputAttributes(['inputmode' => 'numeric']),
                        TextInput::make('surcharge')->label('Majoration (F)')->integer()->minValue(0)->placeholder('0')
                            ->live(debounce: 400)->extraInputAttributes(['inputmode' => 'numeric']),
                        TextInput::make('surcharge_reason')->label('Motif de la majoration')->maxLength(255)->columnSpanFull()
                            ->visible(fn (Get $get) => (int) $get('surcharge') > 0)->required(fn (Get $get) => (int) $get('surcharge') > 0),
                        TextEntry::make('line_total')->hiddenLabel()->columnSpanFull()->weight('bold')
                            ->state(function (Get $get) {
                                $price = (int) ProductUnit::whereKey($get('product_unit_id'))->value('price') + max(0, (int) $get('surcharge'));

                                return $get('product_unit_id') ? 'Montant : '.Quantity::money($price * (int) $get('quantity')) : null;
                            }),
                    ]),
                TextEntry::make('total')->label('Total à payer')->size('lg')->weight('bold')
                    ->state(fn (Get $get) => Quantity::money(SaleResource::preview($get)['total'])),
            ]),

            Section::make('Emballages vides')
                ->visible(fn (Get $get) => SaleResource::preview($get)['empties'] !== [])
                ->schema([
                    TextEntry::make('empties')->label('Le client doit rendre')
                        ->state(fn (Get $get) => collect(SaleResource::preview($get)['empties'])->map(fn ($q, $n) => "$q × $n")->implode(' · ')),
                    Checkbox::make('empties_returned')->label('J\'ai reçu les vides')->accepted()
                        ->validationMessages(['accepted' => 'Sans les vides, pas de vente.']),
                ]),

            Section::make('Paiement')->columns(2)->schema([
                Select::make('payment_account_id')->label('Payé par')->required()
                    ->options(fn () => PaymentAccount::where('is_active', true)->orderBy('id')->pluck('name', 'id'))
                    ->default(fn () => PaymentAccount::where('kind', 'cash')->where('is_active', true)->value('id')),
                TextInput::make('amount')->label('Montant reçu (F)')->integer()->minValue(0)->live(debounce: 400)
                    ->extraInputAttributes(['inputmode' => 'numeric'])
                    ->helperText('Laissez vide si le client paie tout. 0 = tout à crédit.'),
                TextInput::make('reference')->label('Référence MoMo / OM')->columnSpanFull(),
                TextEntry::make('credit')->label('Reste à crédit')->columnSpanFull()->weight('bold')->color('warning')
                    ->visible(fn (Get $get) => filled($get('amount')) && (int) $get('amount') < SaleResource::preview($get)['total'])
                    ->state(fn (Get $get) => Quantity::money(max(0, SaleResource::preview($get)['total'] - (int) $get('amount')))),
            ]),
        ]);
    }

    public function save(): void
    {
        $data = $this->form->getState();
        $total = 0;
        foreach ($data['lines'] as $l) {
            $total += (int) $l['quantity'] * ((int) ProductUnit::whereKey($l['product_unit_id'])->value('price') + max(0, (int) ($l['surcharge'] ?? 0)));
        }
        $amount = filled($data['amount'] ?? null) ? (int) $data['amount'] : $total;

        try {
            $sale = app(SaleService::class)->create([
                'depot_id' => $data['depot_id'] ?? Depot::where('is_active', true)->orderBy('id')->value('id'),
                'customer_id' => $data['customer_id'] ?? null,
                'empties_returned' => (bool) ($data['empties_returned'] ?? true),
                'lines' => $data['lines'],
                'payments' => $amount > 0 ? [['payment_account_id' => $data['payment_account_id'], 'amount' => $amount, 'reference' => $data['reference'] ?? null]] : [],
                'notes' => '[saisi par le gérant]',
            ]);
        } catch (SaleException|MissingPackagingException|InsufficientStockException|CashSessionException $e) {
            Notification::make()->danger()->title('Vente refusée')->body($e->getMessage())->persistent()->send();

            return;
        }

        Notification::make()->success()->title("Vente {$sale->number} enregistrée")
            ->body('Total '.Quantity::money($sale->total).($sale->credit_amount > 0 ? ' · crédit '.Quantity::money($sale->credit_amount) : ''))->send();
        $this->form->fill();
    }
}
