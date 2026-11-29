<?php

namespace App\Services;

use App\Enums\StockMovementType;
use App\Models\Depot;
use App\Models\Inventory;
use App\Models\PackagingType;
use App\Models\StockLevel;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Inventaire physique : on saisit les quantités comptées, puis la validation
 * fige le stock théorique, calcule les écarts et passe les ajustements.
 */
class InventoryService
{
    public function __construct(private StockService $stock, private SequenceService $sequences, private PackagingService $packaging) {}

    public function start(Depot $depot, ?\DateTimeInterface $countedAt = null, ?string $notes = null): Inventory
    {
        $inventory = new Inventory([
            'depot_id' => $depot->id,
            'number' => $this->sequences->next('inventory'),
            'counted_at' => $countedAt ?? now(),
            'notes' => $notes,
        ]);
        $inventory->created_by = auth()->id();
        $inventory->save();

        return $inventory;
    }

    /**
     * @param  array<int, int>  $counts  product_id => quantité comptée (unité de base)
     * @param  array<int, float|null>  $costs  product_id => coût d'achat par unité de base, utilisé
     *                                         seulement pour un produit encore sans stock (stock initial)
     */
    public function setCounts(Inventory $inventory, array $counts, array $costs = []): void
    {
        $this->assertDraft($inventory);

        foreach ($counts as $productId => $qty) {
            if ($qty < 0) {
                throw new LogicException('Une quantité comptée ne peut pas être négative.');
            }
            $cost = $costs[$productId] ?? null;
            if ($cost !== null && $cost < 0) {
                throw new LogicException('Un prix d\'achat ne peut pas être négatif.');
            }
            $inventory->lines()->updateOrCreate(['product_id' => $productId], ['counted_quantity' => $qty, 'purchase_cost' => $cost ?: null]);
        }
    }

    /** Retire des produits de l'inventaire (lignes laissées vides). @param list<int> $productIds */
    public function removeCounts(Inventory $inventory, array $productIds): void
    {
        $this->assertDraft($inventory);
        $inventory->lines()->whereIn('product_id', $productIds)->delete();
    }

    /**
     * Casiers vides comptés, par format. Remplace le comptage précédent.
     *
     * @param  iterable<array{crate_type_id: int, bottle_type_id: ?int, bottles_per_crate: int, empty_crates: int, missing_bottles?: int}>  $rows
     */
    public function setPackagingCounts(Inventory $inventory, iterable $rows): void
    {
        $this->assertDraft($inventory);

        DB::transaction(function () use ($inventory, $rows) {
            $inventory->packagingLines()->delete();
            foreach ($rows as $row) {
                $crates = (int) $row['empty_crates'];
                $missing = (int) ($row['missing_bottles'] ?? 0);
                $perCrate = (int) $row['bottles_per_crate'];
                if ($crates < 0 || $missing < 0) {
                    throw new LogicException('Un comptage d\'emballages ne peut pas être négatif.');
                }
                if ($missing > $crates * $perCrate) {
                    throw new LogicException('Plus de bouteilles manquantes que de bouteilles dans les casiers comptés.');
                }
                $inventory->packagingLines()->create([
                    'crate_type_id' => $row['crate_type_id'],
                    'bottle_type_id' => $row['bottle_type_id'] ?: null,
                    'bottles_per_crate' => $perCrate,
                    'empty_crates' => $crates,
                    'missing_bottles' => $missing,
                ]);
            }
        });
    }

    public function validate(Inventory $inventory): Inventory
    {
        return DB::transaction(function () use ($inventory) {
            $inventory = Inventory::whereKey($inventory->id)->lockForUpdate()->firstOrFail();
            $this->assertDraft($inventory);

            foreach ($inventory->lines()->with('product')->get() as $line) {
                $level = StockLevel::where('depot_id', $inventory->depot_id)->where('product_id', $line->product_id)->first();
                $expected = (int) ($level?->quantity ?? 0);
                $difference = $line->counted_quantity - $expected;

                $initial = $expected === 0 && $difference > 0 && (float) $line->purchase_cost > 0;

                $line->expected_quantity = $expected;
                $line->difference = $difference;
                $line->unit_cost = $initial ? $line->purchase_cost : ($level?->avg_cost ?? 0);
                $line->save();

                if ($initial) {
                    // Stock initial : valorisé au prix d'achat saisi, pour que les marges soient justes.
                    $this->stock->receive($inventory->depot, $line->product, $difference, (float) $line->purchase_cost, StockMovementType::Initial, $inventory, "Stock initial — inventaire {$inventory->number}", $inventory->counted_at);

                    continue;
                }

                $this->stock->adjust(
                    $inventory->depot,
                    $line->product,
                    $difference,
                    "Inventaire {$inventory->number}",
                    $inventory,
                    $inventory->counted_at,
                    fromInventory: true,
                );
            }

            $inventory->packaging_summary = $this->applyPackagingCounts($inventory);

            $inventory->status = Inventory::VALIDATED;
            $inventory->validated_by = auth()->id();
            $inventory->validated_at = now();
            $inventory->save();

            return $inventory;
        });
    }

    public function cancel(Inventory $inventory): void
    {
        $this->assertDraft($inventory);
        $inventory->status = Inventory::CANCELLED;
        $inventory->save();
    }

    /** Ajuste les vides en stock sur le comptage et renvoie le détail des écarts. */
    private function applyPackagingCounts(Inventory $inventory): ?array
    {
        $lines = $inventory->packagingLines()->get();
        if ($lines->isEmpty()) {
            return null;
        }

        $counted = [];
        foreach ($lines as $l) {
            $counted[$l->crate_type_id] = ($counted[$l->crate_type_id] ?? 0) + $l->empty_crates;
            if ($l->bottle_type_id) {
                $counted[$l->bottle_type_id] = ($counted[$l->bottle_type_id] ?? 0) + $l->empty_crates * $l->bottles_per_crate - $l->missing_bottles;
            }
        }
        $crateIds = $lines->pluck('crate_type_id')->unique()->all();

        $summary = [];
        foreach (PackagingType::whereIn('id', array_keys($counted))->orderBy('name')->get() as $type) {
            $expected = $this->packaging->available($inventory->depot, $type);
            $difference = $counted[$type->id] - $expected;
            $this->packaging->adjust($inventory->depot, $type, $difference, "Inventaire {$inventory->number}", $inventory->counted_at);
            $isCrate = in_array($type->id, $crateIds, true);
            $summary[] = [
                'packaging_type_id' => $type->id,
                'name' => $type->name,
                'kind' => $isCrate ? 'crate' : 'bottle',
                'expected' => $expected,
                'counted' => $counted[$type->id],
                'difference' => $difference,
                'unit_value' => $type->unit_value,
                'value' => $isCrate && $type->unit_value > 0 ? $difference * $type->unit_value : null,
            ];
        }

        return $summary;
    }

    private function assertDraft(Inventory $inventory): void
    {
        if (! $inventory->isDraft()) {
            throw new LogicException('Seul un inventaire en brouillon peut être modifié.');
        }
    }
}
