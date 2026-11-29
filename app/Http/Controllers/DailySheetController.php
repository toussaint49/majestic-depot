<?php

namespace App\Http\Controllers;

use App\Enums\PackagingMovementType;
use App\Enums\StockMovementType;
use App\Models\Depot;
use App\Models\PackagingMovement;
use App\Models\PackagingType;
use App\Models\PaymentAccount;
use App\Models\Product;
use App\Models\StockMovement;
use App\Support\CurrentTenant;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\Response;

/**
 * Fiche de vente journalière à imprimer pour le gérant (A4 paysage, 2 pages).
 *
 * Page 1 : une ligne par vente (client, produit, casier / demi, majoration, paiement, vides).
 * Page 2 : stock du matin pré-rempli depuis le système, arrivages du jour, stock du soir à
 * compter, vides et caisse comptés. Ces trois comptages permettent les contrôles croisés :
 * ventes = matin + arrivages − soir ; vides reçus = bouteilles vendues ; argent = ventes × prix.
 */
class DailySheetController extends Controller
{
    public const SALE_ROWS = 17;

    public function __invoke(Request $request, string $tenant): Response
    {
        abort_unless($request->user()->can('ventes.view'), 403);

        $date = $request->filled('date') ? Carbon::parse((string) $request->query('date')) : today();
        $start = $date->copy()->startOfDay();
        $end = $date->copy()->endOfDay();
        $depot = Depot::find($request->integer('depot_id')) ?? Depot::where('is_active', true)->orderBy('id')->firstOrFail();

        $products = Product::where('is_active', true)
            ->with(['units' => fn ($q) => $q->where('is_active', true)->orderByDesc('factor')])
            ->orderBy('name')->get()
            ->filter(fn (Product $p) => $p->units->where('factor', '>', 1)->isNotEmpty());

        $opening = StockMovement::where('depot_id', $depot->id)->where('occurred_at', '<', $start)
            ->selectRaw('product_id, sum(quantity) as qty')->groupBy('product_id')->pluck('qty', 'product_id');
        $arrivals = StockMovement::where('depot_id', $depot->id)->whereBetween('occurred_at', [$start, $end])
            ->whereIn('type', [StockMovementType::PurchaseIn->value, StockMovementType::TransferIn->value])
            ->selectRaw('product_id, sum(quantity) as qty')->groupBy('product_id')->pluck('qty', 'product_id');

        $rows = $products->map(function (Product $p) use ($opening, $arrivals) {
            $main = $p->units->sortByDesc('factor')->first();
            $half = $p->units->first(fn ($u) => $u->factor * 2 === $main->factor);

            return [
                'name' => $p->name,
                'unit' => $main->name,
                'price' => $main->price,
                'half_price' => $half?->price,
                'opening' => self::crates((int) ($opening[$p->id] ?? 0), $main->factor),
                'arrivals' => isset($arrivals[$p->id]) ? self::crates((int) $arrivals[$p->id], $main->factor) : '',
            ];
        })->values();

        $packagingOpening = PackagingMovement::where('depot_id', $depot->id)->where('occurred_at', '<', $start)
            ->selectRaw('packaging_type_id, sum(quantity) as qty')->groupBy('packaging_type_id')->pluck('qty', 'packaging_type_id');
        $packagingOut = PackagingMovement::where('depot_id', $depot->id)->whereBetween('occurred_at', [$start, $end])
            ->where('type', PackagingMovementType::SupplierOut->value)
            ->selectRaw('packaging_type_id, sum(quantity) as qty')->groupBy('packaging_type_id')->pluck('qty', 'packaging_type_id');
        $packaging = PackagingType::where('is_active', true)->orderBy('name')->get()->map(fn ($t) => [
            'name' => $t->name,
            'opening' => (int) ($packagingOpening[$t->id] ?? 0),
            'out' => isset($packagingOut[$t->id]) ? -(int) $packagingOut[$t->id] : '',
        ]);

        return Pdf::loadView('pdf.daily-sheet', [
            'tenant' => app(CurrentTenant::class)->get(),
            'depot' => $depot,
            'date' => $date,
            'rows' => $rows,
            'packaging' => $packaging,
            'accounts' => PaymentAccount::where('is_active', true)->orderBy('id')->pluck('name'),
            'saleRows' => self::SALE_ROWS,
        ])->setPaper('a4', 'landscape')->stream('fiche-ventes-'.$date->format('Y-m-d').'.pdf');
    }

    /** Quantité de base exprimée en casiers (« 12 », « 12,5 », « 3 + 4 btl »). */
    public static function crates(int $base, int $factor): string
    {
        $whole = intdiv($base, $factor);
        $rest = $base % $factor;
        if ($rest === 0) {
            return (string) $whole;
        }
        if ($rest * 2 === $factor) {
            return $whole.',5';
        }

        return $whole.' + '.$rest.' btl';
    }
}
