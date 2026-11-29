<?php

namespace App\Services;

use App\Enums\PackagingMovementType;
use App\Enums\StockMovementType;
use App\Models\Depot;
use App\Models\Expense;
use App\Models\PackagingMovement;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\Sale;
use App\Models\SaleLine;
use App\Models\StockMovement;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Bilan d'une période (un mois en général) :
 * bénéfice net = (ventes − coût d'achat des produits vendus) − dépenses − casse.
 * Un ravitaillement n'est pas une charge : il ne pèse sur le bénéfice qu'au moment de la vente.
 */
class MonthlyReport
{
    public function __construct(private PackagingCapital $capital) {}

    /** @return array<string, mixed> */
    public function compute(Carbon $from, Carbon $to, ?Depot $depot = null): array
    {
        $sales = Sale::regular()->where('status', Sale::VALIDATED)->whereBetween('occurred_at', [$from, $to])
            ->when($depot, fn ($q) => $q->where('depot_id', $depot->id));
        $saleIds = (clone $sales)->select('id');

        $lines = SaleLine::whereIn('sale_id', $saleIds);
        $revenue = (int) (clone $sales)->sum('total');
        $cost = (float) (clone $lines)->sum(DB::raw('base_quantity * unit_cost'));
        $gross = $revenue - $cost;

        $expensesByCategory = Expense::where('status', Expense::VALID)->whereBetween('occurred_at', [$from, $to])
            ->when($depot, fn ($q) => $q->where('depot_id', $depot->id))
            ->selectRaw('category, sum(amount) as total')->groupBy('category')->orderByDesc('total')->pluck('total', 'category')
            ->map(fn ($v) => (int) $v);
        $expenses = (int) $expensesByCategory->sum();

        $stockLoss = (float) StockMovement::where('type', StockMovementType::Loss->value)->whereBetween('occurred_at', [$from, $to])
            ->when($depot, fn ($q) => $q->where('depot_id', $depot->id))
            ->sum(DB::raw('-quantity * unit_cost'));
        $packagingLoss = (int) PackagingMovement::join('packaging_types', 'packaging_types.id', '=', 'packaging_movements.packaging_type_id')
            ->where('packaging_movements.type', PackagingMovementType::Loss->value)->whereBetween('packaging_movements.occurred_at', [$from, $to])
            ->when($depot, fn ($q) => $q->where('packaging_movements.depot_id', $depot->id))
            ->sum(DB::raw('-packaging_movements.quantity * packaging_types.unit_value'));
        $breakage = $stockLoss + $packagingLoss;

        // Ventes par produit, en casiers (conditionnement principal) et en valeur.
        $perProduct = (clone $lines)->selectRaw('product_id, product_name, sum(base_quantity) as qty, sum(line_total) as total, sum(base_quantity * unit_cost) as cost')
            ->groupBy('product_id', 'product_name')->get();
        $factors = ProductUnit::whereIn('product_id', $perProduct->pluck('product_id'))->where('is_active', true)
            ->selectRaw('product_id, max(factor) as f')->groupBy('product_id')->pluck('f', 'product_id');
        $groups = [];
        $products = $perProduct->map(function ($r) use ($factors, &$groups) {
            $factor = max(1, (int) ($factors[$r->product_id] ?? 1));
            $crates = round((int) $r->qty / $factor, 1);
            $group = $this->capital->crateOf(Product::find($r->product_id))?->name ?? 'Packs et sans emballage';
            $groups[$group] = ($groups[$group] ?? 0) + $crates;

            return [
                'product_id' => $r->product_id,
                'name' => $r->product_name,
                'crates' => $crates,
                'revenue' => (int) $r->total,
                'margin' => (int) round($r->total - $r->cost),
            ];
        })->sortByDesc('revenue')->values();
        arsort($groups);

        $customers = (clone $sales)->whereNotNull('customer_id')->with('customer:id,name')
            ->selectRaw('customer_id, count(*) as n, sum(total) as total, sum(credit_amount) as credit')
            ->groupBy('customer_id')->orderByDesc('total')->limit(10)->get()
            ->map(fn ($r) => ['name' => $r->customer?->name, 'sales' => (int) $r->n, 'total' => (int) $r->total, 'credit' => (int) $r->credit]);

        return [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'sales_count' => (clone $sales)->count(),
            'revenue' => $revenue,
            'cost_of_sales' => (int) round($cost),
            'gross_margin' => (int) round($gross),
            'expenses' => $expenses,
            'expenses_by_category' => $expensesByCategory->all(),
            'breakage' => (int) round($breakage),
            'net_profit' => (int) round($gross - $expenses - $breakage),
            'crates_sold' => round($products->sum('crates'), 1),
            'crates_by_group' => $groups,
            'products' => $products->all(),
            'customers' => $customers->all(),
        ];
    }
}
