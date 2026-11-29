<?php

namespace App\Services;

use App\Models\Depot;
use App\Models\PackagingLevel;
use App\Models\PackagingType;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\StockLevel;
use Illuminate\Support\Collection;

/**
 * Les emballages sont le capital du dépôt : ils ne sont jamais consignés ni prêtés, ils
 * tournent entre les clients, le dépôt et les fournisseurs. Un casier existe soit vide
 * (stock d'emballages), soit plein (dans le stock de boissons).
 *
 * Un « format » est un couple casier + bouteille (ex. Casier 12 SABC + Bouteille 65cl SABC),
 * déduit des emballages des conditionnements Casier du catalogue. C'est l'unité de comptage
 * de l'inventaire des vides : on compte des casiers, les bouteilles suivent.
 */
class PackagingCapital
{
    /**
     * @return Collection<int, array{key: string, crate: PackagingType, bottle: ?PackagingType, per_crate: int, label: string}>
     */
    public function formats(): Collection
    {
        $formats = [];
        foreach ($this->crateUnits() as $unit) {
            [$crate, $bottle] = $this->crateAndBottle($unit);
            if (! $crate) {
                continue;
            }
            $key = $crate->id.'-'.($bottle?->id ?? 0);
            $formats[$key] ??= [
                'key' => $key,
                'crate' => $crate,
                'bottle' => $bottle,
                'per_crate' => $unit->factor,
                'label' => $crate->name.($bottle ? ' · '.$bottle->name : ''),
            ];
        }

        return collect($formats)->sortBy('label')->values();
    }

    /**
     * Capital emballages par type de casier : vides en stock + casiers pleins (déduits du stock
     * de boissons, un casier entamé compte pour un casier).
     *
     * @return Collection<int, array{type: PackagingType, empty: int, full: int, total: int, unit_value: int, value: int}>
     */
    public function crates(Depot $depot): Collection
    {
        $levels = PackagingLevel::where('depot_id', $depot->id)->pluck('quantity', 'packaging_type_id');
        $stock = StockLevel::where('depot_id', $depot->id)->pluck('quantity', 'product_id');

        $full = [];
        $types = [];
        foreach ($this->crateUnits() as $unit) {
            [$crate] = $this->crateAndBottle($unit);
            if (! $crate) {
                continue;
            }
            $types[$crate->id] = $crate;
            $qty = max(0, (int) ($stock[$unit->product_id] ?? 0));
            $full[$crate->id] = ($full[$crate->id] ?? 0) + (int) ceil($qty / $unit->factor);
        }

        return collect($types)->sortBy('name')->map(function (PackagingType $type) use ($levels, $full) {
            $empty = (int) ($levels[$type->id] ?? 0);
            $inFull = $full[$type->id] ?? 0;

            return [
                'type' => $type,
                'empty' => $empty,
                'full' => $inFull,
                'total' => $empty + $inFull,
                'unit_value' => $type->unit_value,
                'value' => ($empty + $inFull) * $type->unit_value,
            ];
        })->values();
    }

    /** Valeur du stock de boissons au coût moyen pondéré. */
    public function stockValue(Depot $depot): float
    {
        return (float) StockLevel::where('depot_id', $depot->id)->where('quantity', '>', 0)
            ->selectRaw('sum(quantity * avg_cost) as v')->value('v');
    }

    /** Type de casier du conditionnement principal d'un produit (null pour les packs plastique). */
    public function crateOf(Product $product): ?PackagingType
    {
        $unit = $this->crateUnits()->firstWhere('product_id', $product->id);

        return $unit ? $this->crateAndBottle($unit)[0] : null;
    }

    /** @return Collection<int, ProductUnit> le plus grand conditionnement de chaque produit actif */
    private function crateUnits(): Collection
    {
        return once(fn () => ProductUnit::where('is_active', true)->where('factor', '>', 1)
            ->whereHas('product', fn ($q) => $q->where('is_active', true))
            ->with('packagings.packagingType')
            ->orderByDesc('factor')->get()
            ->unique('product_id')->values());
    }

    /** @return array{0: ?PackagingType, 1: ?PackagingType} */
    private function crateAndBottle(ProductUnit $unit): array
    {
        $crate = $unit->packagings->first(fn ($p) => $p->quantity === 1 && $unit->factor > 1)?->packagingType;
        $bottle = $unit->packagings->first(fn ($p) => $p->quantity === $unit->factor)?->packagingType;

        return [$crate, $bottle];
    }
}
