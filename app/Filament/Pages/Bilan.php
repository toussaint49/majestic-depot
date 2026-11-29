<?php

namespace App\Filament\Pages;

use App\Models\Depot;
use App\Models\Expense;
use App\Models\PaymentAccount;
use App\Services\AccountLedger;
use App\Services\MonthlyReport;
use App\Services\PackagingCapital;
use App\Support\Quantity;
use BackedEnum;
use Filament\Forms\Components\Select;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Pages\Page;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Carbon;

/** Bilan du mois pour le propriétaire : bénéfice net, meilleurs produits et clients, capital. */
class Bilan extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChartBar;

    protected static ?string $navigationLabel = 'Bilan du mois';

    protected static ?string $title = 'Bilan du mois';

    protected static ?int $navigationSort = -1;

    public ?string $month = null;

    public static function canAccess(): bool
    {
        return auth()->user()?->can('rapports.view') ?? false;
    }

    public function mount(): void
    {
        $this->month ??= now()->format('Y-m');
    }

    /** @return array<string, string> les 12 derniers mois */
    private function months(): array
    {
        $months = [];
        for ($i = 0; $i < 12; $i++) {
            $m = now()->startOfMonth()->subMonths($i);
            $months[$m->format('Y-m')] = ucfirst($m->translatedFormat('F Y'));
        }

        return $months;
    }

    public function content(Schema $schema): Schema
    {
        $from = Carbon::createFromFormat('Y-m-d', ($this->month ?: now()->format('Y-m')).'-01')->startOfMonth();
        $r = app(MonthlyReport::class)->compute($from, $from->copy()->endOfMonth());
        $money = fn ($v) => Quantity::money($v);
        $depot = Depot::where('is_active', true)->orderBy('id')->first();
        $capital = app(PackagingCapital::class);
        $crates = $depot ? $capital->crates($depot) : collect();
        $stockValue = $depot ? $capital->stockValue($depot) : 0;
        $cashTotal = PaymentAccount::where('is_active', true)->get()->sum(fn ($a) => app(AccountLedger::class)->balance($a));

        return $schema->components([
            Select::make('month')->label('Mois')->options($this->months())->live()->selectablePlaceholder(false),

            Section::make('Bénéfice')->schema([
                Grid::make(['default' => 2, 'lg' => 3])->schema([
                    TextEntry::make('revenue')->label('Ventes')->state($money($r['revenue']))->size('lg')->weight('bold')
                        ->belowContent($r['sales_count'].' vente(s) · '.$r['crates_sold'].' casiers/packs'),
                    TextEntry::make('cost')->label('Prix d\'achat des produits vendus')->state($money($r['cost_of_sales'])),
                    TextEntry::make('gross')->label('Marge brute')->state($money($r['gross_margin']))->weight('bold'),
                    TextEntry::make('expenses')->label('Dépenses')->state($money($r['expenses']))->color('danger'),
                    TextEntry::make('breakage')->label('Casse et pertes')->state($money($r['breakage']))->color('danger'),
                    TextEntry::make('net')->label('Bénéfice net')->state($money($r['net_profit']))->size('lg')->weight('bold')
                        ->color($r['net_profit'] >= 0 ? 'success' : 'danger')
                        ->belowContent('Marge brute − dépenses − casse'),
                ]),
            ]),

            Grid::make(['default' => 1, 'lg' => 2])->schema([
                Section::make('Casiers vendus par fournisseur')->schema([
                    TextEntry::make('groups')->hiddenLabel()->listWithLineBreaks()
                        ->state($r['crates_by_group'] ? collect($r['crates_by_group'])->map(fn ($n, $g) => "$g : $n")->values()->all() : ['Aucune vente']),
                ]),
                Section::make('Dépenses par catégorie')->schema([
                    TextEntry::make('exp')->hiddenLabel()->listWithLineBreaks()
                        ->state($r['expenses_by_category']
                            ? collect($r['expenses_by_category'])->map(fn ($v, $c) => (Expense::CATEGORIES[$c] ?? $c).' : '.$money($v))->values()->all()
                            : ['Aucune dépense']),
                ]),
            ]),

            Section::make('Produits les plus vendus')->schema([
                RepeatableEntry::make('products')->hiddenLabel()->columns(['default' => 2, 'lg' => 4])->placeholder('Aucune vente ce mois-ci.')
                    ->state(collect($r['products'])->take(15)->map(fn ($p) => [
                        'name' => $p['name'], 'crates' => $p['crates'].' casiers/packs', 'revenue' => $money($p['revenue']), 'margin' => 'Marge '.$money($p['margin']),
                    ])->all())
                    ->schema([
                        TextEntry::make('name')->hiddenLabel()->weight('bold'),
                        TextEntry::make('crates')->hiddenLabel(),
                        TextEntry::make('revenue')->hiddenLabel(),
                        TextEntry::make('margin')->hiddenLabel()->color('success'),
                    ]),
            ]),

            Section::make('Meilleurs clients')->schema([
                RepeatableEntry::make('customers')->hiddenLabel()->columns(['default' => 2, 'lg' => 4])->placeholder('Aucune vente nominative ce mois-ci.')
                    ->state(collect($r['customers'])->map(fn ($c) => [
                        'name' => $c['name'], 'sales' => $c['sales'].' achat(s)', 'total' => $money($c['total']),
                        'credit' => $c['credit'] > 0 ? 'Dont crédit '.$money($c['credit']) : 'Payé comptant',
                    ])->all())
                    ->schema([
                        TextEntry::make('name')->hiddenLabel()->weight('bold'),
                        TextEntry::make('sales')->hiddenLabel(),
                        TextEntry::make('total')->hiddenLabel(),
                        TextEntry::make('credit')->hiddenLabel(),
                    ]),
            ]),

            Section::make('Capital aujourd\'hui')->description('Valeur de ce que possède le dépôt à cet instant.')->schema([
                Grid::make(['default' => 2, 'lg' => 4])->schema([
                    TextEntry::make('cap_pkg')->label('Emballages ('.$crates->sum('total').' casiers)')->state($money($crates->sum('value'))),
                    TextEntry::make('cap_stock')->label('Stock de boissons (prix d\'achat)')->state($money($stockValue)),
                    TextEntry::make('cap_cash')->label('Argent (caisse + MoMo + OM)')->state($money($cashTotal)),
                    TextEntry::make('cap_total')->label('Total')->weight('bold')->size('lg')
                        ->state($money($crates->sum('value') + $stockValue + $cashTotal)),
                ]),
            ]),
        ]);
    }
}
