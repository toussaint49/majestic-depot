<?php

namespace App\Filament\Resources\Inventories\Pages;

use App\Filament\Resources\Inventories\InventoryResource;
use App\Models\Inventory;
use App\Models\Product;
use App\Services\InventoryService;
use App\Services\PackagingCapital;
use Filament\Actions\Action;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class EditInventory extends EditRecord
{
    protected static string $resource = InventoryResource::class;

    /** Toutes les lignes à compter, pré-remplies avec ce qui a déjà été saisi. */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        /** @var Inventory $inventory */
        $inventory = $this->getRecord();
        $capital = app(PackagingCapital::class);

        $saved = $inventory->packagingLines()->get()->keyBy(fn ($l) => $l->crate_type_id.'-'.($l->bottle_type_id ?? 0));
        $data['empties'] = $capital->formats()->map(fn ($f) => [
            'label' => $f['label'],
            'crate_type_id' => $f['crate']->id,
            'bottle_type_id' => $f['bottle']?->id,
            'bottles_per_crate' => $f['per_crate'],
            'empty_crates' => $saved[$f['key']]->empty_crates ?? null,
            'missing_bottles' => isset($saved[$f['key']]) && $saved[$f['key']]->missing_bottles ? $saved[$f['key']]->missing_bottles : null,
        ])->all();

        $lines = $inventory->lines()->get()->keyBy('product_id');
        $data['counts'] = self::countableProducts()->map(function (array $p) use ($lines) {
            $line = $lines[$p['product']->id] ?? null;

            return [
                'label' => $p['label'],
                'product_id' => $p['product']->id,
                'factor' => $p['factor'],
                'crates' => $line ? intdiv($line->counted_quantity, $p['factor']) : null,
                'bottles' => $line && $line->counted_quantity % $p['factor'] ? $line->counted_quantity % $p['factor'] : null,
                'crate_cost' => $line && $line->purchase_cost ? (int) round($line->purchase_cost * $p['factor']) : null,
            ];
        })->all();

        return $data;
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $service = app(InventoryService::class);

        DB::transaction(function () use ($record, $data, $service) {
            $record->update(['counted_at' => $data['counted_at'], 'notes' => $data['notes'] ?? null]);

            $empties = collect($data['empties'] ?? [])->filter(fn ($r) => filled($r['empty_crates'] ?? null) || filled($r['missing_bottles'] ?? null));
            $service->setPackagingCounts($record, $empties->map(fn ($r) => [
                'crate_type_id' => (int) $r['crate_type_id'],
                'bottle_type_id' => $r['bottle_type_id'] ? (int) $r['bottle_type_id'] : null,
                'bottles_per_crate' => (int) $r['bottles_per_crate'],
                'empty_crates' => (int) ($r['empty_crates'] ?? 0),
                'missing_bottles' => (int) ($r['missing_bottles'] ?? 0),
            ])->values()->all());

            $counts = [];
            $costs = [];
            $skipped = [];
            foreach ($data['counts'] ?? [] as $r) {
                $id = (int) $r['product_id'];
                if (! filled($r['crates'] ?? null) && ! filled($r['bottles'] ?? null)) {
                    $skipped[] = $id;

                    continue;
                }
                $factor = max(1, (int) $r['factor']);
                $counts[$id] = (int) ($r['crates'] ?? 0) * $factor + (int) ($r['bottles'] ?? 0);
                $costs[$id] = filled($r['crate_cost'] ?? null) ? (int) $r['crate_cost'] / $factor : null;
            }
            $service->setCounts($record, $counts, $costs);
            $service->removeCounts($record, $skipped);
        });

        return $record;
    }

    /**
     * Produits actifs à compter, groupés par type de casier (Brasseries, Guinness, UCB…) puis packs.
     *
     * @return Collection<int, array{product: Product, factor: int, label: string, group: string}>
     */
    public static function countableProducts(): Collection
    {
        $capital = app(PackagingCapital::class);

        return Product::where('is_active', true)
            ->with(['units' => fn ($q) => $q->where('is_active', true)])
            ->orderBy('name')->get()
            ->map(function (Product $p) use ($capital) {
                $main = $p->units->sortByDesc('factor')->first();
                $factor = max(1, (int) $main?->factor);
                $crate = $capital->crateOf($p);

                return [
                    'product' => $p,
                    'factor' => $factor,
                    'unit' => $factor > 1 ? $main->name.' de '.$factor : ($p->base_unit_name ?: 'Unité'),
                    'group' => $crate?->name ?? 'Packs et sans emballage',
                    'label' => $p->name.' ('.($factor > 1 ? $main->name.' de '.$factor : ($p->base_unit_name ?: 'unité')).')',
                ];
            })
            ->sortBy(fn ($r) => [$r['group'] === 'Packs et sans emballage' ? 1 : 0, $r['group'], $r['product']->name])
            ->values();
    }

    protected function getHeaderActions(): array
    {
        return [
            InventoryResource::validateAction()->after(fn () => $this->redirect($this->getResource()::getUrl('view', ['record' => $this->getRecord()]))),
            Action::make('cancel')->label('Annuler l\'inventaire')->color('gray')->requiresConfirmation()
                ->visible(fn (Inventory $record) => $record->isDraft())
                ->action(function (Inventory $record) {
                    app(InventoryService::class)->cancel($record);
                    $this->redirect($this->getResource()::getUrl('index'));
                }),
        ];
    }
}
