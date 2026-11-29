<?php

namespace App\Filament\Gerant\Pages;

use App\Exceptions\CashSessionException;
use App\Models\CashSession;
use App\Models\Depot;
use App\Models\Expense;
use App\Models\Payment;
use App\Models\PaymentAccount;
use App\Models\Sale;
use App\Services\CashSessionService;
use App\Support\Quantity;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;

/** Accueil du gérant : caisse, ventes et dépenses du jour. */
class Journee extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedHome;

    protected static ?string $navigationLabel = 'Ma journée';

    protected static ?string $title = 'Ma journée';

    protected static ?int $navigationSort = 1;

    protected static ?string $slug = 'journee';

    public static function canAccess(): bool
    {
        return auth()->user()?->can('ventes.view') ?? false;
    }

    private function depot(): Depot
    {
        return Depot::where('is_active', true)->orderBy('id')->firstOrFail();
    }

    private function session(): ?CashSession
    {
        return app(CashSessionService::class)->current($this->depot());
    }

    public function content(Schema $schema): Schema
    {
        $depot = $this->depot();
        $from = today();
        $sales = Sale::regular()->with('customer')->where('depot_id', $depot->id)->where('status', Sale::VALIDATED)
            ->where('occurred_at', '>=', $from)->orderByDesc('occurred_at')->get();
        $expenses = Expense::where('depot_id', $depot->id)->where('status', Expense::VALID)
            ->where('occurred_at', '>=', $from)->orderByDesc('occurred_at')->get();
        $accounts = PaymentAccount::orderBy('id')->pluck('name', 'id');
        $received = Payment::where('depot_id', $depot->id)->where('status', Payment::VALID)->where('occurred_at', '>=', $from)
            ->selectRaw('payment_account_id, sum(amount) as total')->groupBy('payment_account_id')->pluck('total', 'payment_account_id');
        $session = $this->session();

        return $schema->components([
            Section::make('Caisse')->schema([
                TextEntry::make('cash')->hiddenLabel()
                    ->state($session
                        ? "Ouverte depuis {$session->opened_at?->format('H:i')} (fond de caisse ".Quantity::money($session->opening_float).')'
                        : 'Caisse fermée. Ouvrez-la avant la première vente.')
                    ->color($session ? 'success' : 'warning')->weight('bold'),
            ]),
            Grid::make(['default' => 2, 'md' => 4])->schema([
                TextEntry::make('count')->label('Ventes')->state((string) $sales->count())->size('lg')->weight('bold'),
                TextEntry::make('sold')->label('Total vendu')->state(Quantity::money($sales->sum('total')))->size('lg')->weight('bold'),
                TextEntry::make('credit')->label('Dont crédit')->state(Quantity::money($sales->sum('credit_amount')))->color('warning'),
                TextEntry::make('spent')->label('Dépenses')->state(Quantity::money($expenses->sum('amount')))->color('danger'),
            ]),
            Section::make('Argent reçu aujourd\'hui')->schema([
                TextEntry::make('received')->hiddenLabel()->listWithLineBreaks()
                    ->state($received->isEmpty() ? ['Rien encore'] : $received->map(fn ($v, $id) => ($accounts[$id] ?? '?').' : '.Quantity::money($v))->values()->all()),
            ]),
            Section::make('Ventes du jour')->schema([
                RepeatableEntry::make('sales')->hiddenLabel()->columns(['default' => 2, 'md' => 4])
                    ->state($sales->map(fn (Sale $s) => [
                        'what' => $s->occurred_at->format('H:i').' · '.$s->number,
                        'who' => $s->customer?->name ?? 'Client comptoir',
                        'total' => Quantity::money($s->total),
                        'credit' => $s->credit_amount > 0 ? 'Crédit '.Quantity::money($s->credit_amount) : 'Payé',
                    ])->all())
                    ->schema([
                        TextEntry::make('what')->hiddenLabel(),
                        TextEntry::make('who')->hiddenLabel()->weight('bold'),
                        TextEntry::make('total')->hiddenLabel(),
                        TextEntry::make('credit')->hiddenLabel(),
                    ])
                    ->placeholder('Aucune vente aujourd\'hui.'),
            ]),
            Section::make('Dépenses du jour')->schema([
                RepeatableEntry::make('expenses')->hiddenLabel()->columns(['default' => 2, 'md' => 3])
                    ->state($expenses->map(fn (Expense $e) => [
                        'what' => $e->occurred_at->format('H:i').' · '.(Expense::CATEGORIES[$e->category] ?? $e->category),
                        'desc' => $e->description ?? '—',
                        'amount' => Quantity::money($e->amount),
                    ])->all())
                    ->schema([
                        TextEntry::make('what')->hiddenLabel(),
                        TextEntry::make('desc')->hiddenLabel(),
                        TextEntry::make('amount')->hiddenLabel()->weight('bold'),
                    ])
                    ->placeholder('Aucune dépense aujourd\'hui.'),
            ]),
        ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('sale')->label('Nouvelle vente')->icon(Heroicon::OutlinedShoppingCart)
                ->url(fn () => NouvelleVente::getUrl())->visible(fn () => NouvelleVente::canAccess()),
            Action::make('expense')->label('Nouvelle dépense')->icon(Heroicon::OutlinedReceiptPercent)->color('gray')
                ->url(fn () => NouvelleDepense::getUrl())->visible(fn () => NouvelleDepense::canAccess()),
            Action::make('credit')->label('Crédit remboursé')->icon(Heroicon::OutlinedBanknotes)->color('gray')
                ->url(fn () => EncaisserCredit::getUrl())->visible(fn () => EncaisserCredit::canAccess()),
            Action::make('open')->label('Ouvrir la caisse')->icon(Heroicon::OutlinedLockOpen)
                ->visible(fn () => ! $this->session() && auth()->user()->can('caisses.open'))
                ->schema([
                    TextInput::make('float')->label('Espèces dans la caisse (F)')->required()->integer()->minValue(0)
                        ->default(fn () => app(CashSessionService::class)->suggestedFloat()),
                    TextInput::make('reason')->label('Motif si différent du montant proposé'),
                ])
                ->action(function (array $data) {
                    try {
                        app(CashSessionService::class)->open($this->depot(), (int) $data['float'], $data['reason'] ?? null);
                        Notification::make()->success()->title('Caisse ouverte')->send();
                    } catch (CashSessionException $e) {
                        Notification::make()->danger()->title('Ouverture refusée')->body($e->getMessage())->persistent()->send();
                    }
                }),
            Action::make('close')->label('Clôturer la caisse')->icon(Heroicon::OutlinedLockClosed)->color('gray')
                ->visible(fn () => (bool) $this->session() && auth()->user()->can('caisses.close'))
                ->modalDescription('Comptez l\'argent réellement présent : espèces dans la caisse, soldes MoMo et OM.')
                ->schema(fn () => PaymentAccount::where('is_active', true)->orderBy('id')->get()
                    ->map(fn ($a) => TextInput::make("counted.{$a->id}")->label("{$a->name} compté (F)")->required()->integer()->minValue(0))
                    ->all())
                ->action(function (array $data) {
                    try {
                        $session = $this->session();
                        $expected = app(CashSessionService::class)->expected($session);
                        $counted = array_map('intval', $data['counted'] ?? []);
                        app(CashSessionService::class)->close($session, $counted + array_map(fn () => 0, $expected));
                        Notification::make()->success()->title('Caisse clôturée')->body('Le propriétaire vérifiera les écarts.')->send();
                    } catch (CashSessionException $e) {
                        Notification::make()->danger()->title('Clôture refusée')->body($e->getMessage())->persistent()->send();
                    }
                }),
        ];
    }
}
