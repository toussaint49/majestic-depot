<?php

namespace App\Http\Controllers;

use App\Filament\Resources\Inventories\Pages\EditInventory;
use App\Models\Depot;
use App\Models\StockLevel;
use App\Services\PackagingCapital;
use App\Support\CurrentTenant;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Fiche d'inventaire mensuel à imprimer (A4 portrait).
 *
 * Page 1 : casiers vides par format, puis récapitulatif par type de casier avec le théorique
 * du système et le capital emballages (casiers × valeur d'un casier).
 * Pages suivantes : casiers et packs pleins par produit, avec le stock théorique et la valeur.
 */
class InventorySheetController extends Controller
{
    public const EXTRA_ROWS = 6;

    public function __invoke(Request $request, string $tenant, PackagingCapital $capital): Response
    {
        abort_unless($request->user()->can('inventaires.view'), 403);

        $depot = Depot::find($request->integer('depot_id')) ?? Depot::where('is_active', true)->orderBy('id')->firstOrFail();
        $levels = StockLevel::where('depot_id', $depot->id)->get()->keyBy('product_id');

        $products = EditInventory::countableProducts()->map(function (array $p) use ($levels) {
            $level = $levels[$p['product']->id] ?? null;
            $qty = (int) ($level?->quantity ?? 0);
            $cost = (float) ($level?->avg_cost ?? 0) * $p['factor'];

            return [
                'group' => $p['group'],
                'name' => $p['product']->name,
                'unit' => $p['unit'],
                'expected' => $qty > 0 ? DailySheetController::crates($qty, $p['factor']) : '0',
                'cost' => $cost > 0 ? (int) round($cost) : null,
            ];
        })->groupBy('group');

        $crates = $capital->crates($depot);

        return Pdf::loadView('pdf.inventory-sheet', [
            'tenant' => app(CurrentTenant::class)->get(),
            'depot' => $depot,
            'formats' => $capital->formats(),
            'crates' => $crates,
            'products' => $products,
            'stockValue' => $capital->stockValue($depot),
            'extraRows' => self::EXTRA_ROWS,
        ])->setPaper('a4', 'portrait')->stream('fiche-inventaire-'.now()->format('Y-m').'.pdf');
    }
}
