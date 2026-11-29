<?php

namespace Tests\Feature;

use App\Exceptions\SaleException;
use App\Filament\Resources\Sales\Pages\CreateSale;
use App\Filament\Resources\Sales\Pages\ViewSale;
use App\Models\Depot;
use App\Models\PaymentAccount;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\Sale;
use App\Models\Tenant;
use App\Services\SaleService;
use App\Services\StockService;
use App\Support\CurrentTenant;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class SurchargeTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private ProductUnit $crate;

    private PaymentAccount $cash;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = $this->makeTenant('Dépôt A');
        $this->actingAs($this->ownerOf($this->tenant));
        app(CurrentTenant::class)->set($this->tenant);
        $beer = Product::create(['name' => '33 Export', 'reference' => 'EXP65C']);
        $beer->units()->create(['name' => 'Bouteille', 'factor' => 1, 'price' => 0, 'is_active' => false]);
        $this->crate = $beer->units()->create(['name' => 'Casier', 'factor' => 12, 'price' => 8000]);
        app(StockService::class)->receive(Depot::first(), $beer, 120, 588);
        $this->cash = PaymentAccount::where('kind', 'cash')->firstOrFail();
        $this->openCash();
    }

    private function sell(array $line, int $paid): Sale
    {
        return app(SaleService::class)->create([
            'depot_id' => Depot::first()->id,
            'lines' => [['product_unit_id' => $this->crate->id, 'quantity' => 2] + $line],
            'payments' => [['payment_account_id' => $this->cash->id, 'amount' => $paid]],
        ]);
    }

    public function test_surcharge_is_added_to_the_price_and_kept_for_reports(): void
    {
        $sale = $this->sell(['surcharge' => 500, 'surcharge_reason' => 'Ravitaillement hors fournisseur'], 17000);

        $line = $sale->lines()->firstOrFail();
        $this->assertSame(17000, $sale->total);
        $this->assertSame([8500, 500, 'Ravitaillement hors fournisseur'], [$line->unit_price, $line->surcharge, $line->surcharge_reason]);
    }

    public function test_surcharge_needs_a_reason_and_cannot_be_a_discount(): void
    {
        foreach ([['surcharge' => 300], ['surcharge' => -500, 'surcharge_reason' => 'remise']] as $line) {
            try {
                $this->sell($line, 16000);
                $this->fail('Majoration invalide acceptée');
            } catch (SaleException) {
            }
        }
        $this->assertSame(0, Sale::count());
    }

    public function test_surcharge_from_the_panel_and_the_view_page(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($this->tenant);

        Livewire::test(CreateSale::class)
            ->fillForm([
                'lines' => [['product_unit_id' => $this->crate->id, 'quantity' => 1, 'surcharge' => 200, 'surcharge_reason' => 'Sans ristourne']],
                'payments' => [['payment_account_id' => $this->cash->id, 'amount' => 8200]],
            ])
            ->call('create')->assertHasNoFormErrors();

        $sale = Sale::firstOrFail();
        $this->assertSame(8200, $sale->total);
        Livewire::test(ViewSale::class, ['record' => $sale->getRouteKey()])->assertOk()->assertSee('dont majoration 200 F');
    }
}
