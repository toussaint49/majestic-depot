<?php

namespace Tests\Feature;

use App\Enums\StockMovementType;
use App\Filament\Resources\Inventories\Pages\EditInventory;
use App\Filament\Resources\Inventories\Pages\ViewInventory;
use App\Models\ApiToken;
use App\Models\Depot;
use App\Models\Inventory;
use App\Models\PackagingType;
use App\Models\Product;
use App\Models\StockLevel;
use App\Models\StockMovement;
use App\Models\Tenant;
use App\Services\InventoryService;
use App\Services\PackagingCapital;
use App\Services\PackagingService;
use App\Services\StockService;
use App\Support\CurrentTenant;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class MonthlyInventoryTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Product $beer;

    private PackagingType $crate;

    private PackagingType $bottle;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = $this->makeTenant('Dépôt A');
        app(CurrentTenant::class)->set($this->tenant);

        $this->crate = PackagingType::create(['name' => 'Casier 12 SABC', 'code' => 'CA12-SABC', 'unit_value' => 3600]);
        $this->bottle = PackagingType::create(['name' => 'Bouteille 65cl SABC', 'code' => 'BV65-SABC']);
        $this->beer = Product::create(['name' => '33 Export', 'reference' => 'EXP65C']);
        $this->beer->units()->create(['name' => 'Bouteille', 'factor' => 1, 'price' => 0, 'is_active' => false]);
        $unit = $this->beer->units()->create(['name' => 'Casier', 'factor' => 12, 'price' => 8000]);
        $unit->packagings()->create(['packaging_type_id' => $this->crate->id, 'quantity' => 1]);
        $unit->packagings()->create(['packaging_type_id' => $this->bottle->id, 'quantity' => 12]);
        $half = $this->beer->units()->create(['name' => 'Demi-casier', 'factor' => 6, 'price' => 4000]);
        $half->packagings()->create(['packaging_type_id' => $this->bottle->id, 'quantity' => 6]);
    }

    private function depot(): Depot
    {
        return Depot::first();
    }

    public function test_formats_are_crate_and_bottle_pairs_from_the_catalogue(): void
    {
        $formats = app(PackagingCapital::class)->formats();

        $this->assertCount(1, $formats);
        $this->assertSame('Casier 12 SABC · Bouteille 65cl SABC', $formats[0]['label']);
        $this->assertSame(12, $formats[0]['per_crate']);
    }

    public function test_initial_inventory_sets_stock_at_purchase_cost_and_counts_empties(): void
    {
        $service = app(InventoryService::class);
        $inventory = $service->start($this->depot());
        $service->setCounts($inventory, [$this->beer->id => 10 * 12 + 3], [$this->beer->id => 6000 / 12]);
        $service->setPackagingCounts($inventory, [[
            'crate_type_id' => $this->crate->id, 'bottle_type_id' => $this->bottle->id,
            'bottles_per_crate' => 12, 'empty_crates' => 5, 'missing_bottles' => 4,
        ]]);
        $service->validate($inventory);

        $level = StockLevel::where('product_id', $this->beer->id)->first();
        $this->assertSame(123, (int) $level->quantity);
        $this->assertEquals(500, (float) $level->avg_cost);
        $this->assertSame(StockMovementType::Initial, StockMovement::where('product_id', $this->beer->id)->first()->type);

        $packaging = app(PackagingService::class);
        $this->assertSame(5, $packaging->available($this->depot(), $this->crate));
        $this->assertSame(56, $packaging->available($this->depot(), $this->bottle));

        $summary = collect($inventory->fresh()->packaging_summary)->keyBy('packaging_type_id');
        $this->assertSame(5, $summary[$this->crate->id]['difference']);
        $this->assertSame(18000, $summary[$this->crate->id]['value']);
        $this->assertNull($summary[$this->bottle->id]['value']);

        // Capital : 5 vides + 11 casiers pleins (10 pleins + 1 entamé) à 3 600 F.
        $capital = app(PackagingCapital::class)->crates($this->depot())->first();
        $this->assertSame([5, 11, 16, 57600], [$capital['empty'], $capital['full'], $capital['total'], $capital['value']]);
        $this->assertEquals(61500, app(PackagingCapital::class)->stockValue($this->depot()));
    }

    public function test_next_month_shortfall_is_adjusted_at_average_cost(): void
    {
        app(StockService::class)->receive($this->depot(), $this->beer, 120, 500);
        app(PackagingService::class)->receive($this->depot(), $this->crate, 20);
        app(PackagingService::class)->receive($this->depot(), $this->bottle, 240);

        $service = app(InventoryService::class);
        $inventory = $service->start($this->depot());
        $service->setCounts($inventory, [$this->beer->id => 108], [$this->beer->id => 9999]); // prix ignoré : le produit a déjà un stock
        $service->setPackagingCounts($inventory, [['crate_type_id' => $this->crate->id, 'bottle_type_id' => $this->bottle->id, 'bottles_per_crate' => 12, 'empty_crates' => 18]]);
        $service->validate($inventory);

        $this->assertEquals(500, (float) StockLevel::where('product_id', $this->beer->id)->value('avg_cost'));
        $this->assertSame(18, app(PackagingService::class)->available($this->depot(), $this->crate));
        $summary = collect($inventory->fresh()->packaging_summary)->keyBy('packaging_type_id');
        $this->assertSame(-7200, $summary[$this->crate->id]['value']);
    }

    public function test_missing_bottles_cannot_exceed_bottles_in_counted_crates(): void
    {
        $service = app(InventoryService::class);
        $inventory = $service->start($this->depot());

        $this->expectException(\LogicException::class);
        $service->setPackagingCounts($inventory, [['crate_type_id' => $this->crate->id, 'bottle_type_id' => $this->bottle->id, 'bottles_per_crate' => 12, 'empty_crates' => 1, 'missing_bottles' => 13]]);
    }

    public function test_count_is_entered_in_crates_on_the_edit_page(): void
    {
        $owner = $this->ownerOf($this->tenant);
        $this->actingAs($owner);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($this->tenant);
        $inventory = app(InventoryService::class)->start($this->depot());

        $page = Livewire::test(EditInventory::class, ['record' => $inventory->getRouteKey()]);
        $state = $page->get('data');
        $this->assertCount(1, $state['empties']);
        $this->assertCount(1, $state['counts']);

        $empties = array_map(fn ($r) => ['empty_crates' => 7, 'missing_bottles' => 2] + $r, $state['empties']);
        $counts = array_map(fn ($r) => ['crates' => 4, 'bottles' => 6, 'crate_cost' => 6600] + $r, $state['counts']);
        $page->fillForm(['empties' => $empties, 'counts' => $counts])->call('save')->assertHasNoFormErrors();

        $line = $inventory->lines()->first();
        $this->assertSame(54, $line->counted_quantity);
        $this->assertEquals(550, (float) $line->purchase_cost);
        $this->assertSame(7, $inventory->packagingLines()->first()->empty_crates);

        Livewire::test(ViewInventory::class, ['record' => $inventory->getRouteKey()])->callAction('validate');
        $this->assertSame(Inventory::VALIDATED, $inventory->fresh()->status);
        $this->get("/app/{$this->tenant->slug}/inventories/{$inventory->id}")->assertOk()->assertSee('Casier 12 SABC');
    }

    public function test_inventory_sheet_pdf_is_generated(): void
    {
        $this->actingAs($this->ownerOf($this->tenant))
            ->get(route('inventories.sheet', ['tenant' => $this->tenant->slug]))
            ->assertOk()->assertHeader('content-type', 'application/pdf');
    }

    public function test_claude_records_an_initial_inventory_through_the_api(): void
    {
        [, $token] = ApiToken::issue($this->ownerOf($this->tenant), 'Claude');
        app(CurrentTenant::class)->set(null);
        $api = $this->withHeaders(['Authorization' => "Bearer $token", 'Accept' => 'application/json']);

        $api->withHeader('Idempotency-Key', 'inv-1')->postJson('/api/v1/inventaires', [
            'validate' => true,
            'products' => [['product_id' => $this->beer->id, 'crates' => 30, 'crate_cost' => 6600]],
            'empties' => [['crate_type_id' => $this->crate->id, 'bottle_type_id' => $this->bottle->id, 'empty_crates' => 40]],
        ])->assertCreated()->assertJsonPath('status', Inventory::VALIDATED);

        $api->getJson('/api/v1/capital')->assertOk()
            ->assertJsonPath('crates.0.total', 70)
            ->assertJsonPath('packaging_value', 70 * 3600)
            ->assertJsonPath('stock_value', 30 * 6600)
            ->assertJsonPath('formats.0.bottles_per_crate', 12);

        $api->withHeader('Idempotency-Key', 'inv-2')->postJson('/api/v1/inventaires', [
            'empties' => [['crate_type_id' => $this->bottle->id, 'empty_crates' => 1]],
        ])->assertStatus(422);
    }
}
